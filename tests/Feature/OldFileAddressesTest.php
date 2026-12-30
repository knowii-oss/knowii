<?php

use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiSpaceType;
use App\Http\Controllers\StoredFileController;
use App\Support\ResourceImages;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * GET /storage/{path}: the address of an image before ADR 0098 leads to the one of now, for good (#1943, ADR 0100). It can be in any
 * text that a person wrote.
 */

beforeEach(function () {
    array_map(Storage::fake(...), ['public', 'local', 'replays']);
    $this->c = communityWithMembers();
});

/**
 * The path of an image of each kind, also with the names that older versions gave
 *
 * @return array<string, string>
 */
function pathsOfImages(): array
{
    ['member' => $member, 'community' => $community] = test()->c;
    $image = StorageFiles::image($member, $community);
    $user = app(UpdatesAvatars::class)->update($member, ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    $library = StorageFiles::space($community, KnowiiSpaceType::Resources);
    [$article, $older] = [StorageFiles::article($library, 1), StorageFiles::article($library, 1)];
    foreach ([$article, $older] as $one) {
        ResourceImages::store($one->resource, StorageFiles::png(), StorageFiles::png());
    }
    preg_match('~\]\(/files/(.+?)\)~', (string) $article->capture()->first()?->markdown, $match);
    preg_match('~\]\(/files/(.+?)\)~', (string) $older->capture()->first()?->markdown, $before);

    // The names of before had no part of their own: images/3.webp, cover.webp, favicon.webp
    $rename = static function (string $from, string $name): string {
        $to = dirname($from).'/'.$name.'.webp';
        Storage::disk('public')->move($from, $to);

        return $to;
    };
    $third = $rename($before[1], '3');
    DB::table('resource_captures')->where('community_resource_id', $older->id)->update(['markdown' => "![A chart](/files/{$third})"]);
    $cover = $rename((string) $older->resource->cover_image_path, 'cover');
    $icon = $rename((string) $older->resource->favicon_path, 'favicon');
    DB::table('resources')->where('id', $older->resource_id)->update(['cover_image_path' => $cover, 'favicon_path' => $icon]);

    return [
        'an image' => $image->path, 'a smaller image' => $image->sizePath(640), 'a picture' => (string) $user->avatar_path,
        'an image of an article' => $match[1], 'a cover' => (string) $article->resource->cover_image_path, 'an icon' => (string) $article->resource->favicon_path,
        'an older image of an article' => $third, 'an older cover' => $cover, 'an older icon' => $icon,
    ];
}

test('the address of before leads to the one of now, and the image is the same', function () {
    foreach (pathsOfImages() as $kind => $path) {
        $answer = $this->get('/storage/'.$path)->assertStatus(301);
        expect($answer->headers->get('Location'))->toBe('/files/'.$path, $kind)
            ->and($answer->getContent())->toBe('')
            ->and(explode(', ', (string) $answer->headers->get('Cache-Control')))->toEqualCanonicalizing(explode(', ', StoredFileController::KEEP));

        expect($this->get((string) $answer->headers->get('Location'))->assertOk()->streamedContent())->toBe(Storage::disk('public')->get($path), $kind);
    }
});

test('the answer starts no session, and is the same for everybody', function () {
    $path = StorageFiles::image($this->c['member'], $this->c['community'])->path;

    foreach ([null, 'member', 'outsider'] as $reader) {
        app('auth')->forgetGuards();
        $reader === null ?: $this->actingAs($this->c[$reader]);
        $answer = $this->get('/storage/'.$path)->assertStatus(301);
        expect($answer->headers->getCookies())->toBe([]);
    }
    expect(DB::table('sessions')->count())->toBe(0)
        ->and($this->call('HEAD', '/storage/'.$path)->assertStatus(301)->headers->get('Location'))->toBe('/files/'.$path);
    $this->post('/storage/'.$path)->assertNotFound();
});

test('the answer does not say whether the image exists, and asks no row', function () {
    $path = StorageFiles::image($this->c['member'], $this->c['community'])->path;
    $none = str_replace(basename($path), 'nobody.webp', $path);
    DB::enableQueryLog();
    $answers = array_map(fn (string $path): array => [$this->get('/storage/'.$path)->getStatusCode(), $this->get('/storage/'.$path)->headers->get('Location')], [$path, $none]);

    expect($answers)->toBe([[301, '/files/'.$path], [301, '/files/'.$none]])->and(DB::getQueryLog())->toBe([]);
    $this->get('/files/'.$none)->assertNotFound();
});

test('a path that is not the one of an image leads nowhere', function (string $address) {
    $path = StorageFiles::image($this->c['member'], $this->c['community'])->path;
    $address = strtr($address, ['{path}' => $path, '{folder}' => dirname($path), '{name}' => pathinfo($path, PATHINFO_FILENAME)]);

    $answer = $this->get('/storage/'.$address);

    expect($answer->getStatusCode())->toBe(404)->and($answer->headers->has('Location'))->toBeFalse()->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'another site' => ['/example.org/a.webp'],
    'another site, with its scheme' => ['https://example.org/uploads/a/b/c/d.webp'],
    'another site, encoded' => ['%2f%2fexample.org/a.webp'],
    'another site after a backslash' => ['%5cexample.org/a.webp'],
    'up' => ['../files/{path}'],
    'up, encoded' => ['%2e%2e/%2e%2e/{path}'],
    'up, encoded with its slash' => ['..%2f..%2f{path}'],
    'up, encoded two times' => ['%252e%252e/{path}'],
    'up inside' => ['{folder}/../../{name}.webp'],
    'two slashes at the start' => ['/{path}'],
    'two slashes inside' => ['{folder}//{name}.webp'],
    'only slashes' => ['uploads////a.webp'],
    'a new line' => ['{path}%0aX-Other:%201'],
    'a new line at the end' => ['{path}%0a'],
    'a line of a header' => ['{path}%0d%0aSet-Cookie:%20a=b'],
    'a zero byte' => ['{path}%00'],
    'a program' => ['{folder}/a.php'],
    'an image and a program' => ['{path}.php'],
    'a file of a course' => ['course-materials/a/b/c.pdf'],
    'an image of a course' => ['course-materials/a/b/c.png'],
    'a film' => ['films/a/b.mp4'],
    'the plans' => ['instance/plans.json'],
    'a file at the root' => ['a.webp'],
    'a folder' => ['uploads'],
    'a folder too much' => ['avatars/a/b/c.webp'],
    'a very long one' => ['uploads/'.str_repeat('a', 5000).'/2026/12/a.webp'],
]);

test('nothing of the request besides the path is in the target', function (string $more) {
    $path = StorageFiles::image($this->c['member'], $this->c['community'])->path;

    expect($this->get("/storage/{$path}{$more}", ['X-Forwarded-Host' => 'other.example.org'])->assertStatus(301)->headers->get('Location'))->toBe('/files/'.$path);
})->with(['a query' => ['?next=https://example.org&download=1'], 'a slash at the end' => ['/'], 'nothing' => ['']]);

test('an address of an instance whose APP_URL ends with a slash leads to the image too', function () {
    $path = StorageFiles::image($this->c['member'], $this->c['community'])->path;
    // The client of the tests makes one slash of two
    $ask = static fn (string $address) => app(Kernel::class)->handle(Request::create('http://localhost'.$address));

    $answer = $ask('//storage/'.$path);
    expect($answer->getStatusCode())->toBe(301)->and($answer->headers->get('Location'))->toBe('/files/'.$path);
    foreach (['///storage/'.$path, '//storage//'.$path, '//example.org/storage/'.$path, '//storage/storage/'.$path, '//files/storage/'.$path] as $address) {
        expect($ask($address)->headers->has('Location'))->toBeFalse($address);
    }
});

test('the folder itself is a page that does not exist', function () {
    foreach (['/storage', '/storage/'] as $address) {
        expect($this->get($address)->assertNotFound()->headers->has('Location'))->toBeFalse();
    }
});

test('the pages do not list the address of before', function () {
    expect($this->get('/')->assertOk()->getContent())->not->toContain('storage\/{path}')->not->toContain('storage/{path}')->not->toContain('?storage');
});

test('the image keeps no link of before, and the guide says how to remove one', function () {
    expect(config('filesystems.links'))->not->toHaveKey(public_path('storage'))
        ->and((string) file_get_contents(base_path('SELF_HOSTING.md')))->toContain('`rm public/storage`');
});
