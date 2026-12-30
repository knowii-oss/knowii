<?php

use App\Enums\KnowiiReplaySource;
use App\Exceptions\BusinessException;
use App\Models\Replay;
use App\Support\ByteSizes;
use App\Support\Films\MediaDisk;
use App\Support\SchedulerActivity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * How much stays free on the disk of the films (#1937, ADR 0096): the writers of a film and the health check have one number
 */

function mediaDiskWith(?int $free): void
{
    test()->partialMock(MediaDisk::class, fn ($disk) => $disk->shouldReceive('freeBytes')->andReturn($free));
}

test('a film is refused when less than 15 GB would stay free', function (?int $free, int $needs, bool $isAccepted) {
    mediaDiskWith($free);
    $ask = static fn () => app(MediaDisk::class)->assertRoom($needs);

    $isAccepted ? expect($ask)->not->toThrow(BusinessException::class) : expect($ask)->toThrow(BusinessException::class, 'The server has not enough space for this film. Ask the person who runs the instance.');
})->with([
    'exactly 15 GB stay' => [16 * ByteSizes::GB, ByteSizes::GB, true],
    'one byte less' => [16 * ByteSizes::GB - 1, ByteSizes::GB, false],
    'the disk is under it already' => [14 * ByteSizes::GB, 0, false],
    'a storage service has no end' => [null, 500 * ByteSizes::GB, true],
]);

test('the health check warns at the same number, and leaves the exit code alone', function () {
    Replay::factory()->film()->create();
    SchedulerActivity::record();

    mediaDiskWith(15 * ByteSizes::GB);
    $this->artisan('app:health')->expectsOutputToContain('OK   media')->assertSuccessful();

    mediaDiskWith(15 * ByteSizes::GB - 1);
    $words = 'media: the disk of the films has 15.0 GB free, and no new film is made or accepted under 15 GB';
    $this->artisan('app:health')->expectsOutputToContain('WARN '.$words)->assertSuccessful();
    // Asked by its name, it fails as the others
    $this->artisan('app:health', ['--only' => 'media'])->expectsOutputToContain('FAIL '.$words)->assertFailed();
});

test('in production, the health check asks for the web server that sends the films, once a film is stored', function () {
    mediaDiskWith(null);
    SchedulerActivity::record();
    $words = 'media: set REPLAYS_SENT_BY=web-server, with the locations /_films/ and /_places/ in the web server (SELF_HOSTING.md, "Films of replays")';
    $says = function (): string {
        Artisan::call('app:health');

        return Artisan::output();
    };
    $film = Replay::factory()->film()->create();
    expect($says())->toContain('OK   media');

    app()->detectEnvironment(static fn (): string => 'production');
    expect($says())->toContain('WARN '.$words);
    mediaDiskWith(1);
    expect($says())->toContain('no new film is made or accepted under 15 GB. Also: set REPLAYS_SENT_BY');
    mediaDiskWith(null);
    config()->set('replays.sent_by', 'web-server');
    expect($says())->toContain('OK   media');

    config()->set('replays.sent_by', null);
    $film->delete();
    expect($says())->not->toContain('media');
});

test('an instance without a film and without recordings has no line about them', function () {
    Replay::factory()->create();
    mediaDiskWith(0);

    Artisan::call('app:health', ['--json' => true]);
    expect(Artisan::output())->not->toContain('media');
    $this->artisan('app:health', ['--only' => 'media'])->expectsOutput('This instance stores no film and has no recordings. Nothing was checked.')->assertSuccessful();
});

test('the free space is the one of the disk of the films, also before the first film', function () {
    Storage::fake('local');
    Storage::fake('replays');
    $made = app(MediaDisk::class)->freeBytes();
    // The folder comes with the first film
    $folder = Storage::disk('local')->path('not-there/replays');
    config()->set('filesystems.disks.replays', ['driver' => 'local', 'root' => $folder]);
    Storage::forgetDisk('replays');

    expect($made)->toBeGreaterThan(0)->and(app(MediaDisk::class)->freeBytes())->toBeGreaterThan(0);

    config()->set('filesystems.disks.replays.driver', 's3');
    expect(app(MediaDisk::class)->freeBytes())->toBeNull();
});

test('the films have a private disk of their own', function () {
    expect(config('filesystems.disks.replays'))->toBe(['driver' => 'local', 'root' => storage_path('app/replays'), 'throw' => false])
        ->and(Replay::factory()->film(KnowiiReplaySource::File)->create()->path)->toMatch('#^films/[a-z0-9]+/[A-Za-z0-9]{40}\.mp4$#');
});
