<?php

use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiSpaceType;
use App\Models\Upload;
use App\Models\User;
use App\Support\ResourceImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\StorageFiles;

/*
 * GET /files/{path} (#1945, ADR 0098): the application finds the row by the address, and sends the file from the disk of the row.
 * In these tests, the disk `archive` is another folder of the server.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('archive');
    config()->set('filesystems.disks.archive', ['driver' => 'local', 'root' => Storage::disk('archive')->path('')]);
    config()->set('filesystems.places.archive', ['images', 'pictures']);
    $this->c = communityWithMembers();
});

/**
 * An image of the member, at the place `archive`
 */
function storedImage(): Upload
{
    return StorageFiles::elsewhere('archive', static fn (): Upload => StorageFiles::image(test()->c['member'], test()->c['community']));
}

/**
 * An address of each kind, and the path of its file at the place `archive`
 *
 * @return array{address: string, path: string}
 */
function storedFileOf(string $kind): array
{
    return StorageFiles::elsewhere('archive', static fn (): array => storedFileOfToday($kind));
}

/**
 * @return array{address: string, path: string}
 */
function storedFileOfToday(string $kind): array
{
    $c = test()->c;
    if (in_array($kind, ['an upload', 'a smaller version'], true)) {
        $image = StorageFiles::image($c['member'], $c['community']);

        return $kind === 'an upload' ? ['address' => $image->url(), 'path' => $image->path] : ['address' => $image->sizeUrl(640), 'path' => $image->sizePath(640)];
    }
    if ($kind === 'an avatar') {
        $user = app(UpdatesAvatars::class)->update($c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);

        return ['address' => (string) $user->avatar_url, 'path' => (string) $user->avatar_path];
    }
    $article = StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources), 1);
    if ($kind === 'an image of an article') {
        preg_match('~\]\((/files/(.+?))\)~', (string) $article->capture()->first()?->markdown, $match);

        return ['address' => $match[1], 'path' => $match[2]];
    }
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());
    $path = (string) ($kind === 'a cover' ? $article->resource->cover_image_path : $article->resource->favicon_path);

    return ['address' => '/files/'.$path, 'path' => $path];
}

dataset('kinds of files', ['an upload', 'a smaller version', 'an avatar', 'an image of an article', 'a cover', 'an icon']);

/**
 * The one answer for a file that nobody has: one line, no session, no cookie, and no copy anywhere
 */
function expectNoFile(TestResponse $answer): void
{
    $answer->assertNotFound()->assertContent("This file does not exist.\n")->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->getCookies())->toBe([]);
}

test('an address gives the file from the disk of its row', function (string $kind) {
    ['address' => $address, 'path' => $path] = storedFileOf($kind);
    expect($address)->toBe('/files/'.$path);

    $answer = $this->get($address)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($answer->streamedContent())->toBe(Storage::disk('archive')->get($path))
        ->and(explode(', ', (string) $answer->headers->get('Cache-Control')))->toEqualCanonicalizing(['public', 'max-age=2592000', 's-maxage=86400'])
        ->and($answer->headers->getCookies())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
})->with('kinds of files');

test('the type of an image follows its extension', function (string $extension, string $type) {
    $image = storedImage();
    $path = (string) preg_replace('~webp$~', $extension, $image->path);
    Storage::disk('archive')->move($image->path, $path);
    $image->update(['path' => $path]);

    $this->get($image->url())->assertOk()->assertHeader('Content-Type', $type);
})->with([['png', 'image/png'], ['jpg', 'image/jpeg'], ['jpeg', 'image/jpeg'], ['gif', 'image/gif']]);

test('an address that no row has gives nothing, also when a file is there', function (string $kind) {
    ['path' => $path] = storedFileOf($kind);
    $name = basename($path);
    $others = [
        // The file of another folder with the name of this one
        str_replace(explode('/', $path)[1], 'other', $path),
        // The same folder, another name
        str_replace($name, 'secret.webp', $path),
        dirname($path).'/secret/'.$name,
        dirname($path, 2).'/secret/'.$name,
        // Another extension
        str_replace('.webp', '.png', $path),
    ];
    foreach ($others as $other) {
        Storage::disk('archive')->put($other, 'SECRET');
        Storage::disk('public')->put($other, 'SECRET');
        if ($kind === 'an image of an article' && in_array($other, [$others[1], $others[4]], true)) {
            // The folder of an article holds the images of the article and nothing else
            continue;
        }
        expectNoFile($this->get('/files/'.$other));
    }
})->with('kinds of files');

test('a path that is not the one of a stored image gives nothing', function (string $address) {
    $image = storedImage();
    Storage::disk('archive')->put('outside.webp', 'SECRET');

    $address = strtr($address, ['{path}' => $image->path, '{folder}' => dirname($image->path), '{name}' => pathinfo($image->path, PATHINFO_FILENAME)]);
    expectNoFile($this->get('/files/'.$address));
})->with([
    'a file at the root' => ['outside.webp'],
    'up' => ['{folder}/../../../../outside.webp'],
    'up, encoded' => ['{folder}/%2e%2e/%2e%2e/%2e%2e/%2e%2e/outside.webp'],
    'a slash, encoded' => ['{folder}/..%2f..%2f..%2f..%2foutside.webp'],
    'two slashes' => ['/{path}'],
    'two slashes inside' => ['{folder}//{name}.webp'],
    'a zero byte' => ['{path}%00'],
    'a line' => ['{path}%0a'],
    'a backslash' => ['{folder}%5c{name}.webp'],
    'another case' => ['U{path}'],
    'a width that nobody made' => ['{folder}/{name}-999.webp'],
    'two widths' => ['{folder}/{name}-640-640.webp'],
    'a sign of a search' => ['avatars/%25/%25.webp'],
    'a very long one' => ['uploads/'.str_repeat('a', 5000).'/2026/12/a.webp'],
]);

test('a smaller version is there only when the row has it', function () {
    $image = storedImage();
    $address = $image->sizeUrl(1280);
    $this->get($address)->assertOk();

    DB::table('uploads')->update(['sizes' => null]);

    expectNoFile($this->get($address));
    $this->get($image->url())->assertOk();
});

test('a file that is gone gives nothing, and the log names it for the operator once an hour', function (string $kind) {
    ['address' => $address, 'path' => $path] = storedFileOf($kind);
    Storage::disk('archive')->delete($path);
    Log::spy();

    expectNoFile($this->get($address));
    expectNoFile($this->get($address));
    Log::shouldHaveReceived('error')->with('A stored image is not on the disk that its row names', ['disk' => 'archive', 'path' => $path])->once();

    $this->travel(61)->minutes();
    expectNoFile($this->get($address));
    Log::shouldHaveReceived('error')->twice();
})->with('kinds of files');

test('an address that nothing names is no error for the operator', function (Closure $address) {
    ['path' => $path] = storedFileOf('an image of an article');
    Log::spy();

    expectNoFile($this->get($address($path)));

    Log::shouldNotHaveReceived('error');
})->with([
    'an image that is not in the text of the article' => [fn (string $path): string => '/files/'.str_replace(basename($path), 'other.webp', $path)],
    'no row' => [fn (): string => '/files/avatars/nobody/a.webp'],
]);

test('nobody says that a file at a place that is not in the settings is missing, and the page goes on', function (string $disk) {
    config()->set('filesystems.disks.service', ['driver' => 's3', 'bucket' => 'b', 'region' => 'eu']);
    ['address' => $address, 'path' => $path] = storedFileOf('an avatar');
    DB::table('users')->where('id', $this->c['member']->id)->update(['avatar_disk' => $disk]);
    Log::spy();

    $answer = $this->get($address)->assertStatus(503)->assertHeader('Retry-After');
    expect($answer->headers->get('Cache-Control'))->toContain('no-store');

    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'A place of files is closed' && $context['place'] === $disk)->once();
    $members = $this->actingAs($this->c['owner'])->getJson('api/v1/communities/'.$this->c['community']->cuid.'/members')->assertOk()->json('data');
    expect(array_column($members, 'avatar_url'))->toContain($address);
})->with(['gone', 'service']);

test('a browser that has the file already gets a 304 without a body', function () {
    ['address' => $address, 'path' => $path] = storedFileOf('an upload');
    $first = $this->get($address)->assertOk();

    foreach (['If-None-Match' => $first->headers->get('ETag'), 'If-Modified-Since' => $first->headers->get('Last-Modified')] as $header => $value) {
        expect($value)->not->toBeEmpty();
        $answer = $this->get($address, [$header => $value])->assertStatus(304);
        expect($answer->baseResponse->headers->get('Cache-Control'))->toContain('max-age=2592000')
            ->and($answer->baseResponse->headers->get('ETag'))->toBe($first->headers->get('ETag'));
    }

    // Another content is another answer
    Storage::disk('archive')->append($path, 'more');
    $this->get($address, ['If-None-Match' => $first->headers->get('ETag')])->assertOk();
});

test('a HEAD request gives the headers, and a part gives the bytes that were asked', function () {
    ['address' => $address, 'path' => $path] = storedFileOf('an upload');
    $bytes = (string) Storage::disk('archive')->get($path);

    $head = $this->call('HEAD', $address)->assertOk()->assertHeader('Content-Length', (string) strlen($bytes));
    expect($head->headers->get('Content-Type'))->toBe('image/webp');

    $part = $this->get($address, ['Range' => 'bytes=10-19'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 10-19/'.strlen($bytes));
    expect($part->streamedContent())->toBe(substr($bytes, 10, 10));
    $this->get($address, ['Range' => 'bytes='.strlen($bytes).'-'])->assertStatus(416);
});

test('who has the address gets the image, signed in or not, and the answer starts no session', function () {
    ['address' => $address] = storedFileOf('an upload');

    $this->get($address)->assertOk();
    $answer = $this->actingAs($this->c['member'])->get($address)->assertOk();

    expect($answer->headers->getCookies())->toBe([]);
});

test('the address of a file never says where it is', function () {
    $image = storedImage();
    $user = app(UpdatesAvatars::class)->update($this->c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    $addresses = static fn (): array => [Upload::query()->sole()->url(), Upload::query()->sole()->sizeUrl(640), User::query()->findOrFail($user->id)->avatar_url];
    $before = $addresses();

    DB::table('uploads')->update(['disk' => 'gone']);
    DB::table('users')->where('id', $user->id)->update(['avatar_disk' => 'gone']);

    expect($addresses())->toBe($before)->and($before)->toBe(['/files/'.$image->path, '/files/'.$image->sizePath(640), '/files/'.$user->avatar_path])
        // A query that reads no path gives no avatar
        ->and(User::query()->whereKey($user->id)->first(['id'])?->avatar_url)->toBeNull();
});

test('the link public/files leads to the folder of the public disk', function () {
    expect(config('filesystems.links'))->toBe([public_path('files') => storage_path('app/public')])
        ->and(file_get_contents(base_path('.gitignore')))->toContain("\n/public/files\n");
});
