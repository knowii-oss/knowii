<?php

use App\Exceptions\StorageUnavailableException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
 * The answer while the place of a file does not answer (#1943, ADR 0100): 503, with words for the person and a reason for a program. The
 * problem is for the operator, and nobody else reads it
 */

beforeEach(function () {
    Route::post('/api/v1/storage-test', static fn () => throw StorageUnavailableException::toStore('disk2', 'its folder /srv/places/disk2 is not there'));
    foreach (['/api/v1/storage-test', '/storage-test'] as $path) {
        Route::get($path, static fn () => throw StorageUnavailableException::toOpen('disk2', 'its folder /srv/places/disk2 is not there'));
    }
});

test('an upload and a file that does not open answer 503 with their words and the reason', function (string $method, string $words) {
    Log::spy();

    $this->json($method, '/api/v1/storage-test')->assertStatus(503);
    $answer = $this->json($method, '/api/v1/storage-test')->assertStatus(503)
        ->assertJsonPath('category', 'business')->assertJsonPath('message', $words)->assertJsonPath('metadata', ['reason' => 'storage_unavailable'])
        ->assertHeader('Retry-After', '300');

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')->and($answer->getContent())->not->toContain('disk2');
    // One line in the log for the operator, and not one for each request
    Log::shouldHaveReceived('error')->once()->with('A place did not take or give a file', ['place' => 'disk2', 'problem' => 'its folder /srv/places/disk2 is not there', 'from' => gethostname()]);
})->with([
    ['POST', 'We cannot store files at the moment. Your text is safe. Try again in a few minutes.'],
    ['GET', 'We cannot open this file at the moment. Try again in a few minutes.'],
]);

test('a link to a file gets one line, and no page', function () {
    $answer = $this->get('/storage-test')->assertStatus(503)->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertHeader('Retry-After', '300');

    expect($answer->getContent())->toBe("We cannot open this file at the moment. Try again in a few minutes.\n")
        ->and(StorageUnavailableException::toStore('disk2', 'its folder is not there')->line())->toBe(StorageUnavailableException::CANNOT_STORE."\n");
});

test('the reason is the one of the client', function () {
    expect(File::get(base_path('libs/common/src/lib/constants.ts')))->toContain("export const STORAGE_UNAVAILABLE_REASON = '".StorageUnavailableException::REASON."';");
});
