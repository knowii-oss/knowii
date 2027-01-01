<?php

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Replay;
use App\Models\Resource;
use App\Models\Space;
use App\Models\Upload;
use App\Models\User;
use App\Support\ArticleImages;
use App\Support\Films\MediaDisk;
use App\Support\ResourceImages;
use App\Support\StorageUse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\StorageFiles;

/*
 * A deletion takes all the files of what it deletes, also the file that another person adds at the same moment: each person has
 * a real connection to the database
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('replays');
});

/**
 * The first person acts and keeps the transaction open. The second one starts, and waits at the lock of this table: the first
 * one ends exactly then.
 *
 * @param  Closure(): void  $first
 * @param  Closure(): void  $second
 * @param  string  $table  The table whose lock the second one waits for
 * @param  string  $lock  The end of the statement of that lock
 * @return class-string<Throwable>|null What stopped the second one
 */
function filesAtTheSameMoment(Closure $first, Closure $second, string $table, string $lock): ?string
{
    $default = (string) config('database.default');
    config()->set('database.connections.files_second', config('database.connections.'.$default));
    $other = DB::connection('files_second');
    expect($other->selectOne('SELECT pg_backend_pid() AS pid')->pid)->not->toBe(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
    $isTheLock = static fn (string $query): bool => str_contains($query, "\"{$table}\"") && str_ends_with($query, $lock);

    try {
        DB::beginTransaction();
        $first();

        // It waits there while the first one is not over, and leaves no trace
        $other->statement("SET lock_timeout = '300ms'");
        $stopped = null;
        try {
            DB::usingConnection('files_second', $second);
        } catch (Throwable $e) {
            $cause = $e instanceof QueryException ? $e : $e->getPrevious();
            $stopped = $cause instanceof QueryException ? [$cause->getCode(), $isTheLock($cause->getSql())] : $e::class;
        }
        expect($stopped)->toBe(['55P03', true]);
        $other->statement("SET lock_timeout = '5s'");

        $isOver = false;
        $other->beforeExecuting(static function (string $query) use ($default, $isTheLock, &$isOver): void {
            if (! $isOver && $isTheLock($query)) {
                $isOver = true;
                DB::usingConnection($default, static fn () => DB::commit());
            }
        });
        $result = null;
        try {
            DB::usingConnection('files_second', $second);
        } catch (ModelNotFoundException|QueryException $e) {
            $result = $e::class;
        }
        expect($isOver)->toBeTrue();

        return $result;
    } finally {
        DB::setDefaultConnection($default);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('files_second');
    }
}

/**
 * A community with a course, a lesson and a library, and a file in each: really stored
 *
 * @return array{owner: User, member: User, community: Community, course: Space, lesson: Page, library: Space}
 */
function filesCommunity(): array
{
    $owner = User::factory()->withUserProfile()->create();
    $member = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $owner->id]);
    $community->users()->attach([$member->id => ['role' => KnowiiCommunityMemberRole::Member]]);
    $course = StorageFiles::space($community, KnowiiSpaceType::Course);

    return ['owner' => $owner, 'member' => $member, 'community' => $community, 'course' => $course, 'lesson' => StorageFiles::lesson($course), 'library' => StorageFiles::space($community, KnowiiSpaceType::Resources)];
}

test('the deletion of a community takes all its files', function (string $what) {
    withoutTestTransaction(function () use ($what): void {
        ['owner' => $owner, 'member' => $member, 'community' => $community, 'course' => $course, 'library' => $library] = filesCommunity();

        $result = filesAtTheSameMoment(
            static function () use ($owner, $member, $community, $course, $library): void {
                StorageFiles::image($member, $community);
                StorageFiles::material($owner, $course);
                StorageFiles::article($library);
                expect(StorageFiles::paths())->not->toBeEmpty();
            },
            static fn () => $what === 'the account of the owner'
                ? app(DeletesUsers::class)->delete(User::query()->findOrFail($owner->id))
                : app(DeletesCommunities::class)->delete(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id)),
            'communities', 'for update',
        );

        expect($result)->toBeNull()
            ->and(Community::query()->whereKey($community->id)->exists())->toBeFalse()
            ->and(Upload::query()->count())->toBe(0)
            ->and(StorageFiles::paths())->toBe([]);
    });
})->with(['the community', 'the account of the owner']);

test('the deletion of a lesson takes all its files', function () {
    withoutTestTransaction(function (): void {
        ['owner' => $owner, 'course' => $course, 'lesson' => $lesson] = filesCommunity();
        $kept = StorageFiles::material($owner, $course);

        $result = filesAtTheSameMoment(
            static fn () => StorageFiles::material($owner, $course, $lesson),
            static fn () => app(DeletesPages::class)->delete(User::query()->findOrFail($owner->id), Page::query()->findOrFail($lesson->id)),
            'pages', 'for update',
        );

        expect($result)->toBeNull()
            ->and(Page::query()->whereKey($lesson->id)->exists())->toBeFalse()
            ->and(StorageFiles::paths())->toBe([$kept->path]);
    });
});

/**
 * Deletes the space, with models that this connection reads
 */
function filesDeleteSpace(User $owner, Space $space): void
{
    app(DeletesSpaces::class)->delete(User::query()->findOrFail($owner->id), Space::query()->findOrFail($space->id));
}

test('the deletion of a space takes all its files', function (string $in) {
    withoutTestTransaction(function () use ($in): void {
        ['owner' => $owner, 'course' => $course, 'lesson' => $lesson, 'library' => $library] = filesCommunity();

        $result = filesAtTheSameMoment(
            static fn () => $in === 'course' ? StorageFiles::material($owner, $course, $lesson) : StorageFiles::article($library),
            static fn () => filesDeleteSpace($owner, $in === 'course' ? $course : $library),
            // A material asks for a right in the course, so the deletion waits one step before the space
            ...($in === 'course' ? ['communities', 'for no key update'] : ['spaces', 'for update']),
        );

        expect($result)->toBeNull()
            ->and(Space::query()->whereKey($in === 'course' ? $course->id : $library->id)->exists())->toBeFalse()
            ->and(StorageFiles::paths())->toBe([]);
    });
})->with(['course', 'library']);

test('a file for a space waits for the deletion of that space, and then leaves nothing', function () {
    withoutTestTransaction(function (): void {
        ['owner' => $owner, 'course' => $course, 'lesson' => $lesson] = filesCommunity();
        StorageFiles::material($owner, $course);

        $result = filesAtTheSameMoment(
            static fn () => filesDeleteSpace($owner, $course),
            static fn () => StorageFiles::material(User::query()->findOrFail($owner->id), Space::query()->findOrFail($course->id), Page::query()->findOrFail($lesson->id)),
            'communities', 'for share',
        );

        expect($result)->toBe(ModelNotFoundException::class)
            ->and(CourseMaterial::query()->count())->toBe(0)
            ->and(StorageFiles::paths())->toBe([]);
    });
});

test('the deletion of a space and of its community wait for each other at the community, and no file stays', function (bool $isSpaceFirst) {
    withoutTestTransaction(function () use ($isSpaceFirst): void {
        ['owner' => $owner, 'member' => $member, 'community' => $community, 'course' => $course, 'lesson' => $lesson] = filesCommunity();
        StorageFiles::material($owner, $course, $lesson);
        StorageFiles::image($member, $community);
        $space = static fn () => filesDeleteSpace($owner, $course);
        $all = static fn () => app(DeletesCommunities::class)->delete(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id));

        $result = $isSpaceFirst
            ? filesAtTheSameMoment($space, $all, 'communities', 'for update')
            : filesAtTheSameMoment($all, $space, 'communities', 'for no key update');

        // Nothing is left to delete for the second one: 404
        expect($result)->toBe($isSpaceFirst ? null : ModelNotFoundException::class)
            ->and(Community::query()->whereKey($community->id)->exists())->toBeFalse()
            ->and(StorageFiles::paths())->toBe([]);
    });
})->with(['the space first' => [true], 'the community first' => [false]]);

test('the deletion of the first space of a community waits at the community for a file that comes with a limit', function () {
    withoutTestTransaction(function (): void {
        ['owner' => $owner, 'community' => $community, 'course' => $course, 'lesson' => $lesson] = filesCommunity();
        $community->forceFill(['landing_space_id' => $course->id])->saveQuietly();
        config()->set('communities.storage_bytes', 10_000_000);

        // The file takes the community, then the space: the deletion asks for them in the same order, and holds nothing before
        $result = filesAtTheSameMoment(
            static fn () => StorageFiles::material($owner, $course->fresh(), $lesson),
            static fn () => filesDeleteSpace($owner, $course),
            'communities', 'for no key update',
        );

        expect($result)->toBeNull()
            ->and($community->fresh()->landing_space_id)->toBeNull()
            ->and(StorageFiles::paths())->toBe([]);
    });
});

test('the deletion of a space runs again after a deadlock, and its files go once', function () {
    withoutTestTransaction(function (): void {
        ['owner' => $owner, 'course' => $course, 'lesson' => $lesson] = filesCommunity();
        StorageFiles::material($owner, $course, $lesson);
        $ended = deadlockOnce('delete from "spaces"');

        filesDeleteSpace($owner, $course);

        expect($ended)->toHaveCount(1)
            ->and(Space::query()->whereKey($course->id)->exists())->toBeFalse()
            ->and(StorageFiles::paths())->toBe([]);
    });
});

test('a capture that runs while its space is deleted leaves no image', function () {
    ['owner' => $owner, 'library' => $library] = filesCommunity();
    $resource = StorageFiles::article($library);
    $shared = $resource->resource;
    expect(StorageFiles::paths())->toHaveCount(2);

    $text = ArticleImages::store($resource, '![One](https://cdn.example.com/1.png) ![Two](https://cdn.example.com/2.png)', static function (string $url) use ($owner, $library): string {
        if (str_ends_with($url, '2.png')) {
            filesDeleteSpace($owner, $library);
        }

        return StorageFiles::png();
    });
    ResourceImages::store($shared, StorageFiles::png(), StorageFiles::png());

    expect($text)->toEndWith(' Two')
        ->and(Resource::query()->whereKey($shared->id)->exists())->toBeFalse()
        ->and(StorageFiles::paths())->toBe([]);
});

test('a page that another community shares at the moment of the deletion stays with its images', function () {
    withoutTestTransaction(function (): void {
        ['owner' => $owner, 'library' => $library] = filesCommunity();
        $other = filesCommunity()['library'];
        $shared = CommunityResource::factory()->create(['space_id' => $library->id, 'curator_id' => null])->resource;
        ResourceImages::store($shared, StorageFiles::png(), null);
        $paths = StorageFiles::paths();
        expect($paths)->toHaveCount(1);

        $default = (string) config('database.default');
        config()->set('database.connections.files_second', config('database.connections.'.$default));
        $isOver = false;
        try {
            DB::beginTransaction();
            CommunityResource::factory()->create(['space_id' => $other->id, 'resource_id' => $shared->id, 'slug' => $shared->slug, 'curator_id' => null]);

            DB::connection('files_second')->statement("SET lock_timeout = '5s'");
            DB::connection('files_second')->beforeExecuting(static function (string $query) use ($default, &$isOver): void {
                if (! $isOver && str_contains($query, 'from "resources"') && str_ends_with($query, 'for update')) {
                    $isOver = true;
                    DB::usingConnection($default, static fn () => DB::commit());
                }
            });
            DB::usingConnection('files_second', static fn () => filesDeleteSpace($owner, $library));
        } finally {
            DB::setDefaultConnection($default);
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge('files_second');
        }

        expect($isOver)->toBeTrue()
            ->and(CommunityResource::query()->where('space_id', $other->id)->value('resource_id'))->toBe($shared->id)
            ->and(StorageFiles::paths())->toBe($paths);
    });
});

test('the files of a space go, and the open pages hear it, only after the commit', function () {
    Event::fake([SpaceTreeChanged::class]);
    ['owner' => $owner, 'course' => $course, 'lesson' => $lesson] = filesCommunity();
    $path = StorageFiles::material($owner, $course, $lesson)->path;

    DB::beginTransaction();
    filesDeleteSpace($owner, $course);
    expect(StorageFiles::paths())->toBe([$path]);
    DB::rollBack();

    expect(Space::query()->whereKey($course->id)->exists())->toBeTrue()
        ->and(StorageFiles::paths())->toBe([$path]);
    Event::assertNotDispatched(SpaceTreeChanged::class);

    filesDeleteSpace($owner, $course);

    expect(StorageFiles::paths())->toBe([]);
    Event::assertDispatchedTimes(SpaceTreeChanged::class, 1);
});

test('a new avatar needs its account', function () {
    withoutTestTransaction(function (): void {
        $user = User::factory()->withUserProfile()->create();
        $upload = static fn (string $name) => app(UpdatesAvatars::class)->update(User::query()->findOrFail($user->id), ['file' => UploadedFile::fake()->image($name, 300, 300)]);
        $upload('first.png');

        $result = filesAtTheSameMoment(
            static fn () => app(DeletesUsers::class)->delete(User::query()->findOrFail($user->id)),
            static fn () => $upload('second.png'),
            'users', 'for no key update',
        );

        // The account ends first: 404
        expect($result)->toBe(ModelNotFoundException::class)
            ->and(User::query()->whereKey($user->id)->exists())->toBeFalse()
            ->and(StorageFiles::paths())->toBe([]);
    });
});

test('two captures of one page at the same moment leave the images that its row names', function () {
    withoutTestTransaction(function (): void {
        $resource = Resource::factory()->create();
        $capture = static fn () => ResourceImages::store(Resource::query()->findOrFail($resource->id), StorageFiles::png(), StorageFiles::png());

        $result = filesAtTheSameMoment($capture, $capture, 'resources', 'for no key update');

        expect($result)->toBeNull()
            ->and(StorageFiles::paths())->toEqualCanonicalizing(array_values($resource->fresh()->only(['cover_image_path', 'favicon_path'])));
    });
});

test('the avatar of before goes only after the commit', function () {
    $user = User::factory()->withUserProfile()->create();
    $upload = static fn (string $name) => app(UpdatesAvatars::class)->update($user, ['file' => UploadedFile::fake()->image($name, 300, 300)]);
    $upload('first.png');
    $first = (string) $user->fresh()->avatar_path;

    // The last statement of the transaction
    $isAsked = false;
    DB::listen(static function (QueryExecuted $query) use ($first, &$isAsked): void {
        if (str_starts_with($query->sql, 'DELETE FROM loose_files')) {
            $isAsked = Storage::disk('public')->exists($first);
        }
    });
    $upload('second.png');

    expect($isAsked)->toBeTrue()->and(StorageFiles::paths())->toBe([$user->fresh()->avatar_path])->not->toBe([$first]);
});

/**
 * What the writers of a film do (#1937): the row under the lock of the storage and of the event, and no file without its row
 */
function filesWriteFilm(int $event): void
{
    $path = MediaDisk::FILMS.'/written/'.Str::random(40).'.mp4';
    Storage::disk(MediaDisk::DISK)->put($path, 'film');
    $community = Community::query()->findOrFail(EventModel::query()->findOrFail($event)->community_id);
    $film = null;
    try {
        $film = StorageUse::record($community, static function () use ($event, $path): ?Replay {
            $locked = EventModel::query()->whereKey($event)->lockForUpdate()->first();

            return $locked === null ? null : Replay::factory()->of($locked)->film()->create(['path' => $path]);
        });
    } finally {
        if ($film === null) {
            Storage::disk(MediaDisk::DISK)->delete($path);
        }
    }
}

test('the deletion of an event takes the film that comes at the same moment (#1937)', function (bool $isFilmFirst) {
    withoutTestTransaction(function () use ($isFilmFirst): void {
        ['community' => $community, 'owner' => $owner] = filesCommunity();
        $event = StorageFiles::event($community);
        $film = static fn () => filesWriteFilm($event->id);
        $delete = static fn () => app(DeletesEvents::class)->delete(User::query()->findOrFail($owner->id), EventModel::query()->findOrFail($event->id), ['ground' => KnowiiModerationGround::PolicySpam->value]);

        // Both take the community before the event, so the second one waits there
        $result = $isFilmFirst
            ? filesAtTheSameMoment($film, $delete, 'communities', 'for share')
            : filesAtTheSameMoment($delete, $film, 'communities', 'for no key update');

        expect($result)->toBeNull()
            ->and(EventModel::query()->whereKey($event->id)->exists())->toBeFalse()
            ->and(Replay::query()->count())->toBe(0)
            ->and(StorageFiles::paths())->toBe([]);
    });
})->with(['the film first' => [true], 'the deletion first' => [false]]);

test('the deletion of a space takes the film that comes at the same moment (#1937)', function (KnowiiCommunityVisibility $visibility) {
    withoutTestTransaction(function () use ($visibility): void {
        ['community' => $community, 'owner' => $owner] = filesCommunity();
        $community->update(['visibility' => $visibility]);
        $event = StorageFiles::event($community);

        // The film is written, and its transaction is still open when the space goes. The deletion waits for the community, before it
        // lists the files
        $result = filesAtTheSameMoment(
            static fn () => filesWriteFilm($event->id),
            static fn () => app(DeletesSpaces::class)->delete(User::query()->findOrFail($owner->id), Space::query()->findOrFail($event->space_id)),
            'communities', 'for no key update',
        );

        expect($result)->toBeNull()
            ->and(Replay::query()->count())->toBe(0)
            ->and(StorageFiles::paths())->toBe([]);
    });
})->with(['a shared community' => [KnowiiCommunityVisibility::Public], 'a personal community' => [KnowiiCommunityVisibility::Personal]]);
