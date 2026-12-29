<?php

use App\Constants;
use App\Enums\KnowiiSpaceType;
use App\Models\CommunityResource;
use App\Models\Resource;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ResourceImages;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function pngBytes(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

beforeEach(function () {
    Storage::fake('public');
});

test('the cover and the icon are re-encoded, scaled down and stored on the uploads disk (#1063)', function () {
    $resource = Resource::factory()->create();

    ResourceImages::store($resource, pngBytes(1600, 900), pngBytes(256, 256));

    $resource->refresh();
    expect($resource->cover_image_path)->toStartWith("resources/{$resource->cuid}/cover-")
        ->and($resource->favicon_path)->toStartWith("resources/{$resource->cuid}/favicon-");
    Storage::disk('public')->assertExists([$resource->cover_image_path, $resource->favicon_path]);

    $cover = getimagesizefromstring(Storage::disk('public')->get($resource->cover_image_path));
    $favicon = getimagesizefromstring(Storage::disk('public')->get($resource->favicon_path));
    expect($cover[0])->toBe(Constants::RESOURCE_COVER_MAX_DIMENSION)
        ->and($favicon[0])->toBe(Constants::RESOURCE_FAVICON_MAX_DIMENSION);
});

test('a new cover and a new icon get a new name, and the files of before go (#1945)', function () {
    $resource = Resource::factory()->create();
    ResourceImages::store($resource, pngBytes(300, 200), pngBytes(32, 32));
    $before = $resource->only(['cover_image_path', 'favicon_path']);

    ResourceImages::store($resource, pngBytes(200, 300), pngBytes(16, 16));

    $now = array_values($resource->refresh()->only(['cover_image_path', 'favicon_path']));
    expect(array_intersect($now, $before))->toBe([])
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing($now);
});

test('two captures of one page leave the files of the last one only (#1945)', function () {
    $resource = Resource::factory()->create();
    [$one, $two] = [Resource::query()->findOrFail($resource->id), Resource::query()->findOrFail($resource->id)];

    ResourceImages::store($one, pngBytes(300, 200), null);
    ResourceImages::store($two, pngBytes(300, 200), null);

    expect(Storage::disk('public')->allFiles())->toBe([$resource->refresh()->cover_image_path])
        ->and($two->cover_image_path)->toBe($resource->cover_image_path);
});

test('the cover stays when the disk does not take the new one (#1945)', function () {
    $resource = Resource::factory()->create();
    ResourceImages::store($resource, pngBytes(300, 200), null);
    $path = $resource->cover_image_path;
    $real = Storage::disk('public');
    Storage::set('public', new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
    {
        public function put($path, $contents, $options = [])
        {
            return false;
        }
    });

    ResourceImages::store($resource, pngBytes(200, 300), pngBytes(16, 16));

    expect($resource->refresh())->cover_image_path->toBe($path)->favicon_path->toBeNull()
        ->and($real->allFiles())->toBe([$path]);
});

test('new images that no row takes go, and the ones of before stay (#1945)', function () {
    $resource = Resource::factory()->create();
    ResourceImages::store($resource, pngBytes(300, 200), null);
    $path = $resource->cover_image_path;
    DB::beforeExecuting(static function (string $query): void {
        throw_if(str_starts_with($query, 'update "resources"'), new RuntimeException('The database stopped'));
    });

    expect(fn () => ResourceImages::store($resource, pngBytes(200, 300), pngBytes(16, 16)))->toThrow(RuntimeException::class, 'The database stopped')
        ->and(Storage::disk('public')->allFiles())->toBe([$path])
        ->and(Resource::query()->findOrFail($resource->id)->cover_image_path)->toBe($path);
});

test('an image that cannot be read is skipped (#1063)', function () {
    $resource = Resource::factory()->create(['cover_image_path' => null, 'favicon_path' => null]);

    ResourceImages::store($resource, '<svg onload="alert(1)"></svg>', null);

    expect($resource->refresh()->cover_image_path)->toBeNull();
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('a captured page gets its cover and icon, and lists show their URLs (#1063)', function () {
    $owner = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $space = Space::factory()
        ->inGroup(SpaceGroup::factory()->create(['community_id' => $owner->ownedCommunities()->first()->id]))
        ->create(['type' => KnowiiSpaceType::Resources]);

    $html = '<!DOCTYPE html><html lang="en"><head><title>Covered</title>'
        .'<meta property="og:image" content="https://cdn.example.com/cover.png">'
        .'<link rel="icon" type="image/png" href="/icon.png"></head><body><p>Text</p></body></html>';

    $created = CommunityResource::factory()->create([
        'space_id' => $space->id,
        'resource_id' => Resource::factory()->create(['url' => 'https://example.com/covered', 'cover_image_path' => null, 'favicon_path' => null])->id,
    ]);
    fakeCapturer($html, more: [
        new Response(200, ['Content-Type' => 'image/png'], pngBytes(1200, 630)), // cover
        new Response(200, ['Content-Type' => 'image/png'], pngBytes(48, 48)),    // icon
    ])->capture($created);

    $resource = $created->resource->refresh();
    expect($resource->cover_image_path)->not->toBeNull()
        ->and($resource->favicon_path)->not->toBeNull();

    $item = $this->actingAs($owner)
        ->getJson('api/v1/communities/'.$space->community->cuid.'/spaces/'.$space->cuid.'/resources')
        ->assertOk()
        ->json('data.0.resource');
    expect($item['cover_image_thumbnail_url'])->toBe(Storage::disk('public')->url($resource->cover_image_path))
        ->and($item['favicon_url'])->toBe(Storage::disk('public')->url($resource->favicon_path))
        ->and($item)->not->toHaveKey('cover_image_base64');
});

test('a page whose images are not images still gets saved (#1063)', function () {
    $owner = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $space = Space::factory()
        ->inGroup(SpaceGroup::factory()->create(['community_id' => $owner->ownedCommunities()->first()->id]))
        ->create(['type' => KnowiiSpaceType::Resources]);

    $html = '<!DOCTYPE html><html><head><title>Broken images</title><meta property="og:image" content="https://cdn.example.com/c.png"></head><body></body></html>';

    $created = CommunityResource::factory()->create([
        'space_id' => $space->id,
        'resource_id' => Resource::factory()->create(['url' => 'https://example.com/broken', 'cover_image_path' => null, 'favicon_path' => null])->id,
    ]);
    fakeCapturer($html, more: [
        new Response(200, ['Content-Type' => 'text/html'], '<html></html>'), // cover is a page
        new Response(404, ['Content-Type' => 'image/png'], ''),               // no icon
    ])->capture($created);

    expect($created->resource->refresh()->cover_image_path)->toBeNull()
        ->and($created->resource->favicon_path)->toBeNull();
});
