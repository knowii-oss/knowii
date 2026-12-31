<?php

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Contracts\CourseMaterials\DeletesCourseMaterials;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Uploads\BuildsUploadSizes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiCourseMaterialKind;
use App\Enums\KnowiiSpaceType;
use App\Jobs\TellAboutStorage;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Replay;
use App\Models\StorageAlert;
use App\Models\Upload;
use App\Models\User;
use App\Support\CommunityResourceFiles;
use App\Support\StorageUse;
use App\Support\UploadFiles;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * The storage of a community is a sum over its rows (#1909, ADR 0089): after each change it is what the files take on the disk
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->owner = $this->c['owner'];
    $this->course = StorageFiles::space($this->community, KnowiiSpaceType::Course);
    $this->library = StorageFiles::space($this->community, KnowiiSpaceType::Resources);
});

test('the sum is what the files take, after each upload, delete and cascade', function () {
    $isRight = function (string $after): int {
        $use = StorageUse::of($this->community);
        expect($use)->toBe(StorageFiles::bytesOnDisk(), $after);

        return $use;
    };
    $grows = function (Closure $act, string $after) use ($isRight): mixed {
        $before = $isRight('before '.$after);
        $made = $act();
        expect($isRight($after))->toBeGreaterThan($before, $after);

        return $made;
    };
    $shrinks = function (Closure $act, string $after) use ($isRight): void {
        $before = $isRight('before '.$after);
        $act();
        expect($isRight($after))->toBeLessThan($before, $after);
    };

    expect($isRight('nothing yet'))->toBe(0);
    $image = $grows(fn () => StorageFiles::image($this->c['member'], $this->community), 'an image with its versions');
    expect($image->sizes)->toBe([640, 1280])->and($image->stored_bytes)->toBeGreaterThan($image->size_bytes);

    $material = $grows(fn () => StorageFiles::material($this->owner, $this->course), 'a course file');
    $lesson = StorageFiles::lesson($this->course);
    $grows(fn () => StorageFiles::material($this->owner, $this->course, $lesson), 'a file of a lesson');
    $grows(fn () => StorageFiles::material($this->owner, $this->course), 'one more course file');
    $article = $grows(fn () => StorageFiles::article($this->library), 'an article');
    $again = $grows(fn () => StorageFiles::article($this->library, 3), 'one more article');
    $grows(fn () => StorageFiles::article($this->library), 'a third article');

    // A link and a text take nothing
    $use = StorageUse::of($this->community);
    app(CreatesCourseMaterials::class)->create($this->owner, $this->course, ['kind' => KnowiiCourseMaterialKind::Link->value, 'title' => 'A link', 'url' => 'https://example.com']);
    expect($isRight('a link'))->toBe($use);

    $shrinks(fn () => StorageFiles::capture($again, 1), 'a new capture with fewer images');
    $shrinks(fn () => $again->capture->delete(), 'the delete of a capture');
    $shrinks(fn () => app(DeletesCommunityResources::class)->delete($this->owner, $article->fresh()), 'the delete of an article');
    $shrinks(fn () => app(DeletesCourseMaterials::class)->delete($this->owner, $material), 'the delete of a course file');
    $shrinks(fn () => app(DeletesPages::class)->delete($this->owner, $lesson), 'the delete of a lesson');
    $shrinks(fn () => app(DeletesSpaces::class)->delete($this->owner, $this->library), 'the delete of a space');

    // The image that nothing shows: it counts until its file goes
    $image->forceFill(['created_at' => now()->subDays(8)])->save();
    $shrinks(fn () => $this->artisan('uploads:prune')->assertSuccessful(), 'the prune of an image');
    $shrinks(fn () => app(DeletesSpaces::class)->delete($this->owner, $this->course), 'the delete of the course');
    expect(StorageUse::of($this->community))->toBe(0);
});

test('the kinds together are the sum', function () {
    StorageFiles::image($this->owner, $this->community);
    StorageFiles::material($this->owner, $this->course, kilobytes: 7);
    StorageFiles::article($this->library);
    StorageFiles::film(StorageFiles::event($this->community));

    $kinds = StorageUse::ofKinds($this->community);

    expect($kinds)->toBe([
        'replays' => StorageFiles::bytesOnDisk(['replays']),
        'images' => StorageFiles::bytesOnDisk(['public']) - CommunityResource::query()->sum('captured_images_bytes'),
        'course_files' => 7 * 1024 + 9,
        'article_images' => (int) CommunityResource::query()->sum('captured_images_bytes'),
    ])->and(min($kinds))->toBeGreaterThan(0)->and(array_sum($kinds))->toBe(StorageUse::of($this->community));
});

test('the sums of every community in one question are the ones of each community', function () {
    $other = Community::factory()->create(['owner_id' => $this->owner->id]);
    $empty = Community::factory()->create(['owner_id' => $this->owner->id]);
    StorageFiles::image($this->owner, $this->community);
    StorageFiles::material($this->owner, $this->course, kilobytes: 7);
    StorageFiles::article($this->library);
    StorageFiles::film(StorageFiles::event($this->community));
    StorageFiles::material($this->owner, StorageFiles::space($other, KnowiiSpaceType::Course), kilobytes: 3);

    expect(StorageUse::ofEach())->toEqual([$this->community->id => StorageUse::of($this->community), $other->id => StorageUse::of($other)])
        ->not->toHaveKey($empty->id)->and(min(StorageUse::ofKinds($this->community)))->toBeGreaterThan(0);
});

test('rows and files that are put back count at once, with no action of the application', function () {
    StorageFiles::image($this->owner, $this->community);
    $full = StorageUse::of($this->community);
    $row = (array) DB::table('uploads')->first();
    $files = collect(Storage::disk('public')->allFiles())->mapWithKeys(fn (string $path) => [$path => Storage::disk('public')->get($path)]);

    DB::table('uploads')->delete();
    Storage::disk('public')->delete($files->keys()->all());
    expect(StorageUse::of($this->community))->toBe(0);

    DB::table('uploads')->insert($row);
    $files->each(fn (string $contents, string $path) => Storage::disk('public')->put($path, $contents));
    expect(StorageUse::of($this->community))->toBe($full)->toBe(StorageFiles::bytesOnDisk());
});

test('a community counts its own files only', function () {
    $other = Community::factory()->create(['owner_id' => $this->owner->id]);
    StorageFiles::image($this->owner, $other);
    StorageFiles::material($this->owner, StorageFiles::space($other, KnowiiSpaceType::Course));
    StorageFiles::article(StorageFiles::space($other, KnowiiSpaceType::Resources));

    expect(StorageUse::of($this->community))->toBe(0)->and(StorageUse::of($other))->toBe(StorageFiles::bytesOnDisk());

    app(DeletesCommunities::class)->delete($this->owner, $other);
    expect(StorageFiles::paths())->toBe([])->and(Upload::query()->count())->toBe(0);
});

test('the personal communities of one account share one sum, without the ones of another account', function () {
    $personal = fn (User $user): Community => Community::factory()->create(['owner_id' => $user->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    [$first, $second, $other] = [$personal($this->owner), $personal($this->owner), $personal($this->c['member'])];
    $one = StorageFiles::image($this->owner, $first)->stored_bytes;
    $two = StorageFiles::material($this->owner, StorageFiles::space($second, KnowiiSpaceType::Course))->size_bytes;
    StorageFiles::image($this->owner, $this->community);
    $three = StorageFiles::material($this->c['member'], StorageFiles::space($other, KnowiiSpaceType::Course), kilobytes: 3)->size_bytes;

    expect(StorageUse::of($first))->toBe($one + $two)
        ->and(StorageUse::of($second))->toBe($one + $two)
        ->and(StorageUse::of($other))->toBe($three)
        ->and(StorageUse::of($this->community))->toBe($one);
});

test('the delete of an account takes its files and its use', function () {
    $user = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $user->id]);
    $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    StorageFiles::image($user, $community);
    StorageFiles::image($user, $this->community);

    $this->actingAs($user)->delete('/user', ['password' => 'password']);

    // The image in the community of another person stays, and counts there
    expect(StorageUse::of($this->community))->toBe(StorageFiles::bytesOnDisk())->toBeGreaterThan(0)
        ->and(Community::query()->whereKey($community->id)->exists())->toBeFalse();
});

test('uploads:measure writes the size of the files of before, and a second run finds nothing', function () {
    $image = StorageFiles::image($this->owner, $this->community);
    $article = StorageFiles::article($this->library);
    $use = StorageUse::of($this->community);
    $updatedAt = $article->fresh()->updated_at;
    DB::table('uploads')->update(['stored_bytes' => null]);
    DB::table('community_resources')->update(['captured_images_bytes' => null]);
    // Not measured: the original counts, and the images of the article do not
    expect(StorageUse::of($this->community))->toBe($image->size_bytes);

    $this->travel(1)->hours();
    $this->artisan('uploads:measure --dry-run')->assertSuccessful()->expectsOutputToContain('To do');
    expect(StorageUse::of($this->community))->toBe($image->size_bytes);

    $this->artisan('uploads:measure')->assertSuccessful();
    expect(StorageUse::of($this->community))->toBe($use)->toBe(StorageFiles::bytesOnDisk())
        ->and($article->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();

    $before = [DB::table('uploads')->get()->all(), DB::table('community_resources')->get()->all()];
    $this->artisan('uploads:measure')->assertSuccessful();
    expect([DB::table('uploads')->get()->all(), DB::table('community_resources')->get()->all()])->toEqual($before);
});

test('uploads:measure leaves a size that another code wrote in the meantime', function (string $table, string $column) {
    StorageFiles::image($this->owner, $this->community);
    StorageFiles::article($this->library);
    DB::table($table)->update([$column => null]);
    $isWritten = false;
    DB::beforeExecuting(static function (string $query) use (&$isWritten, $table, $column): void {
        if (! $isWritten && str_starts_with($query, 'update "'.$table.'"')) {
            $isWritten = true;
            DB::table($table)->update([$column => 999_999]);
        }
    });

    $this->artisan('uploads:measure')->assertSuccessful();

    expect($isWritten)->toBeTrue()->and(DB::table($table)->sole()->{$column})->toBe(999_999);
})->with([['uploads', 'stored_bytes'], ['community_resources', 'captured_images_bytes']]);

test('uploads:measure names a missing file, leaves its row, and goes on', function () {
    $missing = StorageFiles::image($this->owner, $this->community);
    $other = StorageFiles::image($this->owner, $this->community);
    DB::table('uploads')->update(['stored_bytes' => null]);
    Storage::disk('public')->delete($missing->path);

    $this->artisan('uploads:measure')->assertSuccessful()->expectsOutputToContain('Skipped '.$missing->path);

    expect($missing->fresh()->stored_bytes)->toBeNull()->and($other->fresh()->stored_bytes)->toBe($other->stored_bytes);
});

test('uploads:measure reads the size of the original from the disk', function () {
    $image = StorageFiles::image($this->owner, $this->community);
    DB::table('uploads')->update(['stored_bytes' => null, 'size_bytes' => 999_999]);

    $this->artisan('uploads:measure')->assertSuccessful();

    expect($image->fresh()->only(['size_bytes', 'stored_bytes']))->toBe($image->only(['size_bytes', 'stored_bytes']));
});

test('uploads:build-sizes counts the versions that it writes', function () {
    $image = StorageFiles::image($this->owner, $this->community);
    Storage::disk('public')->delete(UploadFiles::paths($image->path, $image->sizes));
    Storage::disk('public')->put($image->path, StorageFiles::png());
    DB::table('uploads')->update(['stored_bytes' => null, 'sizes' => null]);

    app(BuildsUploadSizes::class)->build();

    expect(StorageUse::of($this->community))->toBe(StorageFiles::bytesOnDisk())->toBeGreaterThan(0);
});

test('a new article has zero bytes, and a row of before has none', function () {
    $article = CommunityResource::factory()->create(['space_id' => $this->library->id]);

    expect($article->fresh()->captured_images_bytes)->toBe(0)
        ->and(Storage::disk('public')->allFiles(CommunityResourceFiles::folder($article->cuid)))->toBe([]);
});

test('the database refuses an image that takes less than its original, and an article below zero', function (string $table, array $values) {
    StorageFiles::image($this->owner, $this->community);
    StorageFiles::article($this->library);

    expect(fn () => DB::transaction(fn () => DB::table($table)->update($values)))->toThrow(QueryException::class, 'check constraint');
})->with([
    'image' => ['uploads', ['stored_bytes' => 1]],
    'article' => ['community_resources', ['captured_images_bytes' => -1]],
]);

test('the indexes of the sum are whole', function () {
    $indexes = collect(['uploads', 'course_materials', 'community_resources', 'communities', 'notifications'])->flatMap(fn (string $table) => Schema::getIndexes($table))->pluck('name');

    expect($indexes)->toContain('uploads_storage_index', 'course_materials_storage_index', 'community_resources_storage_index', 'communities_personal_owner_index', 'notifications_storage_alert_unique')
        ->and(DB::table('pg_index')->where('indisvalid', false)->count())->toBe(0);
});

test('a film counts from the moment of its row, and goes from the sum with it', function () {
    $event = StorageFiles::event($this->community);
    StorageFiles::film($event);
    expect(StorageUse::of($this->community))->toBe(30 * 1024)->toBe(StorageFiles::bytesOnDisk())
        ->and(StorageUse::countOfKinds($this->community)['replays'])->toBe(1);

    // A link takes nothing, and neither does "there is no replay"
    Replay::factory()->of(StorageFiles::event($this->community))->create();
    Replay::factory()->of(StorageFiles::event($this->community))->none()->create();
    expect(StorageUse::countOfKinds($this->community)['replays'])->toBe(1)->and(StorageUse::of($this->community))->toBe(30 * 1024);
});

test('a film that exists is counted in a full community, and the managers are told once', function () {
    Queue::fake();
    config()->set('communities.storage_bytes', 20 * 1024);

    StorageFiles::film(StorageFiles::event($this->community));

    expect(StorageUse::of($this->community))->toBe(30 * 1024)
        ->and(StorageAlert::query()->pluck('percent')->sort()->values()->all())->toBe([StorageAlert::NEARLY_FULL, StorageAlert::FULL]);
    Queue::assertPushed(TellAboutStorage::class, 1);

    StorageFiles::film(StorageFiles::event($this->community));
    expect(StorageAlert::query()->count())->toBe(2);
    Queue::assertPushed(TellAboutStorage::class, 1);
});

test('a record that writes nothing tells nobody', function () {
    config()->set('communities.storage_bytes', 1);

    expect(StorageUse::record($this->community, static fn (): null => null))->toBeNull()
        ->and(StorageAlert::query()->count())->toBe(0);
});
