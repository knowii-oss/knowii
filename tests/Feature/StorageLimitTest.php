<?php

use App\ApiRoutes;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Enums\KnowiiCaptureStatus;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiCourseMaterialKind;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\StorageFullException;
use App\Exceptions\TechnicalException;
use App\Jobs\CaptureCommunityResource;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Space;
use App\Models\StorageAlert;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\StorageMessages;
use App\Support\StorageUse;
use App\Support\UploadFiles;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\StorageFiles;

/*
 * The limit of the storage of a community (#1909, ADR 0089): a new file without room is refused, and everything else goes on
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->owner = $this->c['owner'];
});

/**
 * The limit of the shared communities is so many bytes above (or below) what the community of the test uses now
 */
function storageLimitAt(int $room): int
{
    $limit = StorageUse::of(test()->community) + $room;
    config()->set('communities.storage_bytes', $limit);

    return $limit;
}

function storageUploadBy(User $user, ?Community $community = null): TestResponse
{
    return test()->actingAs($user)->post(ApiRoutes::path(ApiRoutes::COMMUNITY_UPLOADS, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]), [
        'file' => UploadedFile::fake()->image('photo.jpg', 1500, 900),
        'alt' => 'A photo',
    ], ['Accept' => 'application/json']);
}

function storageMaterialBy(User $user, Space $course, int $kilobytes = 20): TestResponse
{
    return test()->actingAs($user)->post(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MATERIALS, [ApiRoutes::PARAM_COMMUNITY => $course->community->cuid, ApiRoutes::PARAM_SPACE => $course->cuid]), [
        'kind' => 'file', 'title' => 'Cheat sheet', 'file' => StorageFiles::pdf($kilobytes),
    ], ['Accept' => 'application/json']);
}

/**
 * What one image of the tests takes, with its versions
 */
function storageOneImage(): int
{
    $other = Community::factory()->create(['owner_id' => test()->owner->id]);
    $upload = StorageFiles::image(test()->owner, $other);
    Storage::disk('public')->delete(UploadFiles::paths($upload->path, $upload->sizes));
    $upload->delete();

    return (int) $upload->stored_bytes;
}

/**
 * The disk writes nothing for these paths
 */
function storageDiskThatFails(string|Closure $fails, string $disk = 'public'): void
{
    $real = Storage::disk($disk);
    Storage::set($disk, new class($real->getDriver(), $real->getAdapter(), $real->getConfig(), $fails) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, array $config, private readonly string|Closure $fails)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function put($path, $contents, $options = [])
        {
            $isRefused = $this->fails instanceof Closure ? ($this->fails)($path) : preg_match($this->fails, $path) === 1;

            return $isRefused ? false : parent::put($path, $contents, $options);
        }
    });
}

test('an image goes through up to the last byte, and the next one is refused with no row and no file', function () {
    $image = storageOneImage();
    storageLimitAt($image);

    storageUploadBy($this->c['member'])->assertCreated();
    $paths = StorageFiles::paths();
    expect($paths)->toHaveCount(3);

    storageUploadBy($this->c['member'])->assertStatus(409);
    expect(Upload::query()->count())->toBe(1)->and(StorageFiles::paths())->toBe($paths);
});

test('an image that is larger than the room that is left leaves no file', function () {
    // There is room for something, so the quick check lets it go on: the files are written, then the row finds no room
    storageLimitAt(storageOneImage() - 1);

    storageUploadBy($this->c['member'])->assertStatus(409);

    expect(Upload::query()->count())->toBe(0)->and(StorageFiles::paths())->toBe([]);
});

test('a member reads what they can do, and no number', function () {
    storageLimitAt(0);

    $answer = storageUploadBy($this->c['member'])->assertStatus(409);

    expect($answer->json('message'))->toBe('This community has no room for this image.')
        ->and($answer->json('metadata'))->toBe(['reason' => 'storage_full']);
    storageUploadBy($this->c['moderator'])->assertStatus(409)->assertJsonPath('metadata', ['reason' => 'storage_full']);
});

test('the owner and the admins read how much is used', function (string $who) {
    StorageFiles::image($this->owner, $this->community);
    DB::table('uploads')->update(['size_bytes' => 1, 'stored_bytes' => 10 * ByteSizes::GB]);
    storageLimitAt(0);

    storageUploadBy($this->c[$who])->assertStatus(409)
        ->assertJsonPath('message', 'This community has no room for this image: it uses 10.0 of 10 GB.')
        ->assertJsonPath('metadata', [
            'reason' => 'storage_full', 'used_bytes' => 10 * ByteSizes::GB, 'limit_bytes' => 10 * ByteSizes::GB,
            'storage_url' => route('communities.storage', ['communitySlug' => $this->community->slug]),
        ]);
})->with(['owner', 'admin']);

test('somebody who cannot upload gets the refusal of the right, and nothing about the storage', function () {
    storageLimitAt(0);

    storageUploadBy($this->c['outsider'])->assertForbidden()->assertJsonMissingPath('metadata.reason');
});

test('a course file is refused before it is stored, and the text says how much is left', function () {
    $course = StorageFiles::space($this->community, KnowiiSpaceType::Course);
    storageLimitAt(12 * 1024);

    storageMaterialBy($this->owner, $course, 48)->assertStatus(409)
        ->assertJsonPath('message', 'This file needs 48 KB, and this community has 12 KB left.')
        ->assertJsonPath('metadata.reason', 'storage_full');
    storageMaterialBy($this->c['moderator'], $course, 48)->assertStatus(409)
        ->assertJsonPath('message', 'This community has no room for this file.')
        ->assertJsonPath('metadata', ['reason' => 'storage_full']);
    expect(CourseMaterial::query()->count())->toBe(0)->and(StorageFiles::paths())->toBe([]);

    storageMaterialBy($this->owner, $course, 11)->assertCreated();
});

test('a link of a course asks for no room', function () {
    storageLimitAt(0);

    app(CreatesCourseMaterials::class)->create($this->owner, StorageFiles::space($this->community, KnowiiSpaceType::Course), ['kind' => KnowiiCourseMaterialKind::Link->value, 'title' => 'A link', 'url' => 'https://example.com']);

    expect(CourseMaterial::query()->count())->toBe(1);
});

test('no file stays when its row cannot be written', function (string $kind, ?int $room) {
    if ($room !== null) {
        storageLimitAt($room);
    }
    $course = StorageFiles::space($this->community, KnowiiSpaceType::Course);
    $table = $kind === 'image' ? 'uploads' : 'course_materials';
    // The database refuses the row, after the files are on the disk
    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT test_no_row CHECK (false) NOT VALID");

    expect(fn () => $kind === 'image' ? StorageFiles::image($this->owner, $this->community) : StorageFiles::material($this->owner, $course))
        ->toThrow(QueryException::class, 'test_no_row');

    expect(StorageFiles::paths())->toBe([]);
})->with(['image', 'course file'], ['no limit' => [null], 'a limit' => [ByteSizes::GB]]);

test('an image that the disk does not take has no row, and leaves no version', function () {
    storageDiskThatFails('/^uploads\/.*[a-z0-9]{10}\.webp$/');

    expect(fn () => StorageFiles::image($this->owner, $this->community))->toThrow(TechnicalException::class);

    expect(Upload::query()->count())->toBe(0)->and(StorageFiles::paths())->toBe([]);
});

test('a version that the disk does not take is not in the list, and does not count', function () {
    storageDiskThatFails('/-1280\.webp$/');

    $upload = StorageFiles::image($this->owner, $this->community);

    expect($upload->sizes)->toBe([640])->and(StorageUse::of($this->community))->toBe(StorageFiles::bytesOnDisk());
});

test('an article keeps its text in a full community, and its images become their alternative text', function () {
    $library = StorageFiles::space($this->community, KnowiiSpaceType::Resources);
    $article = StorageFiles::article($library, 1);
    $oneImage = (int) $article->fresh()->captured_images_bytes;
    storageLimitAt($oneImage);

    $second = CommunityResource::factory()->create(['space_id' => $library->id]);
    $text = StorageFiles::capture($second, 3);

    expect($text)->toContain('Text 1 ![Chart 1](')->toContain("\n\nText 2 Chart 2\n\nText 3 Chart 3")
        ->and($second->fresh()->captured_images_bytes)->toBe($oneImage)
        ->and(StorageUse::of($this->community))->toBe(StorageFiles::bytesOnDisk());
});

test('the capture of a page succeeds in a full community', function () {
    storageLimitAt(0);
    $article = CommunityResource::factory()->create(['space_id' => StorageFiles::space($this->community, KnowiiSpaceType::Resources)->id, 'capture_status' => KnowiiCaptureStatus::Pending, 'type_chosen' => true]);
    $paragraph = str_repeat('Smart notes help you think and write better every single day. ', 20);

    (new CaptureCommunityResource($article))->handle(fakeCapturer("<!DOCTYPE html><html><head><title>Notes</title></head><body><article><h1>Notes</h1><p>{$paragraph}</p><p><img src=\"/chart.png\" alt=\"A chart\"></p><p>{$paragraph}</p></article></body></html>", more: [
        new Response(404),
        new Response(200, ['Content-Type' => 'image/png'], StorageFiles::png()),
    ]));

    expect($article->fresh())->capture_status->toBe(KnowiiCaptureStatus::Captured)->captured_images_bytes->toBe(0)
        ->and($article->fresh()->capture->markdown)->toContain('Smart notes')->toContain('A chart')->not->toContain('![')
        ->and(Storage::disk('public')->allFiles('community-resources'))->toBe([]);
});

test('an article that is captured again keeps its images when the community is over its limit', function () {
    $article = StorageFiles::article(StorageFiles::space($this->community, KnowiiSpaceType::Resources), 3);
    $bytes = (int) $article->fresh()->captured_images_bytes;
    storageLimitAt(-intdiv($bytes, 2));

    $text = StorageFiles::capture($article, 5);

    // As much room as before, and not one image more
    expect(substr_count($text, '!['))->toBe(3)->and($article->fresh()->captured_images_bytes)->toBe($bytes)
        ->and(StorageUse::of($this->community))->toBe(StorageFiles::bytesOnDisk());
});

test('an image of an article that the disk does not take gives its room back', function () {
    $article = CommunityResource::factory()->create(['space_id' => StorageFiles::space($this->community, KnowiiSpaceType::Resources)->id]);
    $images = 0;
    storageDiskThatFails(static function () use (&$images): bool {
        return ++$images === 2;
    });

    $text = StorageFiles::capture($article, 3);

    expect($text)->toContain('Text 2 Chart 2')->and(substr_count($text, '!['))->toBe(2)
        ->and(StorageUse::of($this->community))->toBe(StorageFiles::bytesOnDisk())->toBeGreaterThan(0);
});

test('everything except a new file goes on in a full community', function () {
    $space = fn (KnowiiSpaceType $type): Space => StorageFiles::space($this->community, $type);
    $path = fn (string $route, Space $in, array $more = []): string => ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_SPACE => $in->cuid, ...$more]);
    [$discussion, $chat, $course] = [$space(KnowiiSpaceType::Discussion), $space(KnowiiSpaceType::Chat), $space(KnowiiSpaceType::Course)];
    $image = StorageFiles::image($this->c['member'], $this->community);
    $material = StorageFiles::material($this->owner, $course);
    storageLimitAt(-1);

    $this->actingAs($this->c['member']);
    // The text can show an image that is here already
    $post = $this->postJson($path(ApiRoutes::COMMUNITY_SPACE_POSTS, $discussion), ['title' => 'Hello', 'body' => "Hello ![A photo]({$image->url()})"])->assertCreated()->json('data.cuid');
    $this->postJson($path(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $discussion, [ApiRoutes::PARAM_POST => $post]), ['body' => 'A comment'])->assertCreated();
    $this->postJson($path(ApiRoutes::COMMUNITY_SPACE_MESSAGES, $chat), ['body' => 'A message'])->assertCreated();
    $this->actingAs($this->owner)->postJson($path(ApiRoutes::COMMUNITY_SPACE_PAGES, $course), ['title' => 'A lesson', 'body' => 'A text'])->assertCreated();
    $this->get($path(ApiRoutes::COMMUNITY_SPACE_MATERIAL, $course, [ApiRoutes::PARAM_MATERIAL => $material->cuid]).'/download')->assertOk();

    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Open]);
    app(JoinsCommunities::class)->join($this->c['outsider'], $this->community->refresh());
    expect($this->c['outsider']->fresh()->belongsToCommunity($this->community))->toBeTrue();

    expect(app(ExportsCommunities::class)->export($this->community))->toBeString();

    $this->deleteJson($path(ApiRoutes::COMMUNITY_SPACE_MATERIAL, $course, [ApiRoutes::PARAM_MATERIAL => $material->cuid]))->assertNoContent();
    // The delete made room: nothing else has to happen
    storageUploadBy($this->c['member'])->assertCreated();
});

test('the personal communities of one account share the limit of the accounts', function () {
    $personal = fn (User $user): Community => Community::factory()->create(['owner_id' => $user->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    [$first, $second, $other] = [$personal($this->owner), $personal($this->owner), $personal($this->c['member'])];
    $image = storageOneImage();
    config()->set(['communities.storage_bytes' => 1, 'communities.personal_storage_bytes' => 2 * $image + 1]);

    storageUploadBy($this->owner, $first)->assertCreated();
    storageUploadBy($this->owner, $second)->assertCreated();
    foreach ([$first, $second] as $full) {
        storageUploadBy($this->owner, $full)->assertStatus(409)
            ->assertJsonPath('message', 'Your personal communities have no room for this image: together they use '.StorageMessages::useOfLimit(2 * $image, 2 * $image + 1).'.');
    }
    storageUploadBy($this->c['member'], $other)->assertCreated();
});

test('without a setting there is no lock and no sum', function (bool $isSwitchedOff) {
    if ($isSwitchedOff) {
        plansConfigured();
        config()->set('features.off', ['plans']);
    }
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    StorageFiles::image($this->owner, $this->community);
    StorageFiles::article(StorageFiles::space($this->community, KnowiiSpaceType::Resources));

    // The row of the community is the one that everybody shares. A new text of an article holds its own row only
    expect(array_filter($queries, static fn (string $sql): bool => str_ends_with($sql, 'for no key update') && ! str_contains($sql, 'from "community_resources"')))->toBe([])
        ->and(implode("\n", $queries))->not->toContain('stored_bytes, size_bytes');
})->with(['no plans' => false, 'the plans switched off' => true]);

test('with plans, a file of a shared community takes the lock also without a number, and counts nothing then', function (KnowiiCommunityVisibility $visibility, bool $waits) {
    plansConfigured();
    config()->set('plans.plans.3.limits.storage', null);
    DB::table('communities')->update(['plan_key' => 'forest', 'visibility' => $visibility]);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    StorageFiles::image($this->owner, $this->community->fresh());

    expect(array_filter($queries, static fn (string $sql): bool => str_ends_with($sql, 'for no key update')))->toHaveCount($waits ? 1 : 0)
        ->and(implode("\n", $queries))->not->toContain('stored_bytes, size_bytes');
})->with([
    // The plan can become smaller while the file waits
    'a shared community' => [KnowiiCommunityVisibility::Private, true],
    // No plan limits it
    'a personal community' => [KnowiiCommunityVisibility::Personal, false],
]);

test('the plan of now says how much room there is, and not the one that the request read before', function () {
    $image = storageOneImage();
    plansConfigured();
    config()->set(['plans.plans.0.limits.storage' => $image - 1, 'plans.plans.1.limits.storage' => 10 * $image]);
    $plan = fn (string $key) => DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => $key]);
    $plan('birch');
    $before = $this->community->fresh();
    $plan('acorn');

    // The request read the larger plan: the file is refused, with the numbers of now
    try {
        StorageFiles::image($this->owner, $before);
        $this->fail('The image was stored');
    } catch (StorageFullException $e) {
        expect($e->getMetadata()['limit_bytes'])->toBe($image - 1)->and(StorageFiles::paths())->toBe([]);
    }
    // The same for the message after a film that nobody refuses
    $event = StorageFiles::event($this->community);
    $event->setRelation('community', $before);
    StorageFiles::film($event, (int) ceil($image / 1024));
    expect(StorageAlert::query()->where('percent', StorageAlert::FULL)->sole()->limit_bytes)->toBe($image - 1);

    // The request read the smaller plan, and the larger one is there now
    $before = $this->community->fresh();
    $plan('birch');
    expect(StorageFiles::image($this->owner, $before)->exists)->toBeTrue();
});

test('a file that waits for the end of a plan has the room of the plan after it', function () {
    withoutTestTransaction(function (): void {
        $owner = User::factory()->withUserProfile()->create();
        $community = Community::factory()->create(['owner_id' => $owner->id]);
        plansConfigured();
        // The larger plan has no number at all
        config()->set(['plans.plans.0.limits.storage' => 1, 'plans.plans.3.limits.storage' => null]);
        DB::table('communities')->update(['plan_key' => 'forest']);

        $answer = changesAtTheSameMoment(
            fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']),
            function () use ($owner, $community): string {
                try {
                    StorageFiles::image($owner->fresh(), Community::query()->findOrFail($community->id));
                } catch (StorageFullException $e) {
                    return (string) $e->getMetadata()['reason'];
                }

                return 'stored';
            },
            '/from "communities" .* for no key update$/',
        );

        expect($answer)->toBe('storage_full')->and(Upload::query()->count())->toBe(0)->and(StorageFiles::paths())->toBe([]);
    });
});

/*
 * Two files at the same moment
 */

test('the second of two files at once waits for the first one, and counts it', function (bool $isPersonal) {
    withoutTestTransaction(function () use ($isPersonal): void {
        $owner = User::factory()->withUserProfile()->create();
        $visibility = $isPersonal ? KnowiiCommunityVisibility::Personal : KnowiiCommunityVisibility::Private;
        // Two personal communities: their limit is one, so their files wait for each other too
        [$one, $two] = [Community::factory()->create(['owner_id' => $owner->id, 'visibility' => $visibility]), Community::factory()->create(['owner_id' => $owner->id, 'visibility' => $visibility])];
        $two = $isPersonal ? $two : $one;
        $size = (int) StorageFiles::image($owner, $one)->stored_bytes;
        $paths = StorageFiles::paths();
        config()->set($isPersonal ? 'communities.personal_storage_bytes' : 'communities.storage_bytes', 2 * $size);

        $default = (string) config('database.default');
        config()->set('database.connections.storage_second', config('database.connections.'.$default));
        $other = DB::connection('storage_second');
        $second = static function () use ($default, $owner, $two): void {
            DB::setDefaultConnection('storage_second');
            try {
                StorageFiles::image($owner->fresh(), $two->fresh());
            } finally {
                DB::setDefaultConnection($default);
            }
        };

        try {
            DB::beginTransaction();
            StorageFiles::image($owner, $one);

            // It stops at the lock, before every other statement of the transaction: the first one is not over
            $other->statement("SET lock_timeout = '300ms'");
            $stopped = null;
            try {
                $second();
            } catch (QueryException $e) {
                $stopped = [$e->getCode(), str_ends_with($e->getSql(), 'for no key update')];
            }
            expect($stopped)->toBe(['55P03', true])->and(count(StorageFiles::paths()))->toBe(2 * count($paths));
            $other->statement("SET lock_timeout = '5s'");

            // The first one ends when the second one asks for the lock: the sum of the second one reads its row
            $isOver = false;
            $other->beforeExecuting(static function (string $query) use ($default, &$isOver): void {
                if (! $isOver && str_ends_with($query, 'for no key update')) {
                    $isOver = true;
                    DB::connection($default)->commit();
                }
            });
            expect($second)->toThrow(StorageFullException::class);
            expect($isOver)->toBeTrue()
                ->and(Upload::query()->count())->toBe(2)
                ->and(count(StorageFiles::paths()))->toBe(2 * count($paths))
                ->and(StorageUse::of($one))->toBe(2 * $size);
        } finally {
            DB::setDefaultConnection($default);
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge('storage_second');
        }
    });
})->with(['one community' => [false], 'two personal communities of one account' => [true]]);

test('eight people upload at the same moment, and only the files that have room are there', function () {
    withoutTestTransaction(function (): void {
        $owner = User::factory()->withUserProfile()->create();
        $community = Community::factory()->create(['owner_id' => $owner->id]);
        $size = (int) StorageFiles::image($owner, $community)->stored_bytes;
        // Room for three more
        $limit = 4 * $size + intdiv($size, 2);
        $root = Storage::disk('public')->path('');
        $moment = microtime(true) + 6;

        $people = array_map(function () use ($root, $limit, $owner, $community, $moment): Process {
            $process = new Process([PHP_BINARY, base_path('tests/Fixtures/storage/upload-at.php'), DB::connection()->getDatabaseName(), $root, (string) $limit, (string) $owner->id, (string) $community->id, (string) $moment], base_path());
            $process->start();

            return $process;
        }, range(1, 8));
        $answers = array_map(static function (Process $process): string {
            $process->wait();

            return $process->isSuccessful() ? $process->getOutput() : $process->getOutput().$process->getErrorOutput();
        }, $people);

        expect(array_count_values($answers))->toEqual(['stored' => 3, 'refused storage_full' => 5])
            ->and(microtime(true))->toBeGreaterThan($moment);
        $uploads = Upload::query()->get();
        expect($uploads)->toHaveCount(4)
            ->and(StorageUse::of($community))->toBe(4 * $size)->toBe(StorageFiles::bytesOnDisk(['public']))
            // The rows name every file that is on the disk
            ->and(collect(Storage::disk('public')->allFiles())->sort()->values()->all())
            ->toBe($uploads->flatMap(fn (Upload $upload) => [$upload->path, $upload->sizePath(640), $upload->sizePath(1280)])->sort()->values()->all());
    });
});

test('a file that finds no room is refused before any work on it', function () {
    $course = StorageFiles::space($this->community, KnowiiSpaceType::Course);
    storageLimitAt(0);
    // A file that is written gives another answer
    storageDiskThatFails('/./');
    storageDiskThatFails('/./', 'local');

    storageUploadBy($this->c['member'])->assertStatus(409)->assertJsonPath('metadata.reason', 'storage_full');
    storageMaterialBy($this->owner, $course)->assertStatus(409)->assertJsonPath('metadata.reason', 'storage_full');
});
