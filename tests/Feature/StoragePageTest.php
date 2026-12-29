<?php

use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceLockScreen;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\StorageUse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\StorageFiles;

/*
 * What the owner and the admins read about the storage of their community (#1909, ADR 0089), on the page and through the API
 */

beforeEach(function () {
    // The page is in no build of the tests
    $this->withoutVite();
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->owner = $this->c['owner'];
});

function storageAnswer(User $user, ?Community $community = null): TestResponse
{
    return test()->actingAs($user)->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_STORAGE, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]));
}

/**
 * A row of an image that takes so much, with the given alternative text
 */
function storageRow(string $alt, int $bytes, array $more = []): Upload
{
    return Upload::query()->create([
        'community_id' => test()->community->id, 'user_id' => test()->c['member']->id, 'disk' => 'public', 'path' => 'uploads/'.fake()->uuid().'.webp', 'mime_type' => 'image/webp',
        'width' => 10, 'height' => 10, 'size_bytes' => 1, 'stored_bytes' => $bytes, 'alt' => $alt, 'sizes' => [], ...$more,
    ]);
}

test('only the owner and the admins read the storage', function (string $who, bool $reads) {
    storageAnswer($this->c[$who])->assertStatus($reads ? 200 : 403);
})->with([
    'owner' => ['owner', true], 'admin' => ['admin', true], 'moderator' => ['moderator', false], 'member' => ['member', false], 'outsider' => ['outsider', false],
]);

test('the page gives the owner and the admins what the API gives, and nobody else opens it', function (string $who, bool $reads) {
    storageRow('A photo', 5000);

    $page = $this->actingAs($this->c[$who])->get(route('communities.storage', ['communitySlug' => $this->community->slug]))->assertStatus($reads ? 200 : 403);

    if ($reads) {
        $page->assertInertia(fn (AssertableInertia $inertia) => $inertia->component('Communities/Storage')
            ->where('storage', storageAnswer($this->c[$who])->json('data'))->where('community.cuid', $this->community->cuid));
    }
})->with([
    'owner' => ['owner', true], 'admin' => ['admin', true], 'moderator' => ['moderator', false], 'member' => ['member', false], 'outsider' => ['outsider', false],
]);

test('a visitor reads nothing', function () {
    $this->get(route('communities.storage', ['communitySlug' => $this->community->slug]))->assertRedirect(route('login'));

    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_STORAGE, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertUnauthorized();
});

test('a token needs communities:read', function () {
    Sanctum::actingAs($this->owner, ['posts:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_STORAGE, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertForbidden();
    Sanctum::actingAs($this->owner, ['communities:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_STORAGE, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk();
});

test('the numbers are the sum of now, by kind', function () {
    config()->set('communities.storage_bytes', 10 * ByteSizes::GB);
    StorageFiles::image($this->owner, $this->community);
    StorageFiles::material($this->owner, StorageFiles::space($this->community, KnowiiSpaceType::Course));
    StorageFiles::article(StorageFiles::space($this->community, KnowiiSpaceType::Resources));
    StorageFiles::film(StorageFiles::event($this->community));
    $kinds = StorageUse::ofKinds($this->community);
    $used = array_sum($kinds);

    storageAnswer($this->owner)->assertOk()
        ->assertJsonPath('data.scope', 'community')
        ->assertJsonPath('data.used_bytes', $used)
        ->assertJsonPath('data.limit_bytes', 10 * ByteSizes::GB)
        ->assertJsonPath('data.left_bytes', 10 * ByteSizes::GB - $used)
        ->assertJsonPath('data.state', 'room')
        ->assertJsonPath('data.community_bytes', $used)
        ->assertJsonPath('data.unused_images_days', 7)
        ->assertJsonPath('data.kinds', [
            ['kind' => 'replays', 'bytes' => $kinds['replays'], 'files' => 1],
            ['kind' => 'images', 'bytes' => $kinds['images'], 'files' => 1],
            ['kind' => 'course_files', 'bytes' => $kinds['course_files'], 'files' => 1],
            ['kind' => 'article_images', 'bytes' => $kinds['article_images'], 'files' => 1],
        ])
        ->assertJsonCount(4, 'data.largest_files');
});

test('without a limit the answer has none, and no state', function () {
    storageRow('A photo', 5000);

    storageAnswer($this->owner)->assertOk()
        ->assertJsonPath('data.used_bytes', 5000)->assertJsonPath('data.limit_bytes', null)
        ->assertJsonPath('data.left_bytes', null)->assertJsonPath('data.state', null);
});

test('the state is nearly full from 80 %, and full when the largest image finds no room', function (int $used, string $state, int $left) {
    config()->set('communities.storage_bytes', 1000 * ByteSizes::MB);
    storageRow('A photo', $used);

    storageAnswer($this->owner)->assertJsonPath('data.state', $state)->assertJsonPath('data.left_bytes', $left);
})->with([
    'just under 80 %' => [800 * ByteSizes::MB - 1, 'room', 200 * ByteSizes::MB + 1],
    '80 %' => [800 * ByteSizes::MB, 'nearly_full', 200 * ByteSizes::MB],
    'room for the largest image' => [990 * ByteSizes::MB, 'nearly_full', 10 * ByteSizes::MB],
    'one byte less' => [990 * ByteSizes::MB + 1, 'full', 10 * ByteSizes::MB - 1],
    'over a limit that went down' => [2000 * ByteSizes::MB, 'full', 0],
]);

test('an empty storage with a small limit has room', function () {
    config()->set('communities.storage_bytes', 5 * ByteSizes::MB);

    storageAnswer($this->owner)->assertJsonPath('data.state', 'room');
});

test('the personal communities of an account give the same use, and what each one takes', function () {
    $personal = fn (): Community => Community::factory()->create(['owner_id' => $this->owner->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    [$first, $second] = [$personal(), $personal()];
    config()->set('communities.personal_storage_bytes', ByteSizes::GB);
    $course = StorageFiles::space($first, KnowiiSpaceType::Course);
    $bytes = (int) StorageFiles::material($this->owner, $course)->size_bytes;

    foreach ([[$first, $bytes, null], [$second, 0, $first->name]] as [$community, $own, $name]) {
        storageAnswer($this->owner, $community)->assertOk()
            ->assertJsonPath('data.scope', 'account')->assertJsonPath('data.used_bytes', $bytes)->assertJsonPath('data.limit_bytes', ByteSizes::GB)
            ->assertJsonPath('data.community_bytes', $own)
            // The list names the other community
            ->assertJsonPath('data.largest_files.0.place.community', $name)
            ->assertJsonPath('data.largest_files.0.place.url', route('spaces.show', ['communitySlug' => $first->slug, 'spaceSlug' => $course->slug]));
    }
    storageAnswer($this->c['member'], $first)->assertForbidden();
});

test('the largest files of an account are the ones of its personal communities only', function () {
    storageRow('In a shared community', 9000);
    $personal = Community::factory()->create(['owner_id' => $this->owner->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    storageRow('In the personal one', 10, ['community_id' => $personal->id]);

    storageAnswer($this->owner, $personal)->assertOk()->assertJsonCount(1, 'data.largest_files')->assertJsonPath('data.largest_files.0.bytes', 10);
});

test('the largest files come first, at most 20 over all the kinds', function () {
    foreach (range(1, 25) as $index) {
        storageRow("Image {$index}", $index * 1000);
    }
    $material = StorageFiles::material($this->owner, StorageFiles::space($this->community, KnowiiSpaceType::Course), kilobytes: 24);

    $files = storageAnswer($this->owner)->json('data.largest_files');

    expect($files)->toHaveCount(Constants::MAX_LARGEST_FILES)
        ->and(array_column($files, 'bytes'))->toBe([25000, $material->size_bytes, ...range(24000, 7000, -1000)])
        ->and($files[1])->toMatchArray(['kind' => 'course_files', 'name' => 'Cheat sheet.pdf']);
});

test('each file has the place where a person deletes it', function () {
    $space = fn (KnowiiSpaceType $type, array $more = []) => tap(StorageFiles::space($this->community, $type))->update(['name' => 'Space of '.$type->value, ...$more]);
    $at = fn (string $route, $in, array $more = []): string => route($route, ['communitySlug' => $this->community->slug, 'spaceSlug' => $in->slug, ...$more]);
    [$discussion, $chat, $course, $library] = [$space(KnowiiSpaceType::Discussion), $space(KnowiiSpaceType::Chat), $space(KnowiiSpaceType::Course), $space(KnowiiSpaceType::Resources)];
    $post = Post::factory()->inSpace($discussion)->create(['title' => 'A map of my notes']);
    $comment = Comment::factory()->onPost($post)->create();
    $lesson = Page::factory()->inSpace($course)->create(['title' => 'Week 3']);
    $section = Page::factory()->inSpace($course)->create(['title' => 'Basics', 'kind' => KnowiiPageKind::Section, 'body' => '', 'body_html' => '']);
    $message = ChatMessage::factory()->create(['space_id' => $chat->id, 'community_id' => $this->community->id]);
    $locked = $space(KnowiiSpaceType::Discussion, ['visibility' => KnowiiSpaceVisibility::Groups]);
    $screen = SpaceLockScreen::query()->create(['community_id' => $this->community->id, 'space_id' => $locked->id, 'ways_in' => []]);

    $shown = storageRow('In a post', 9000);
    foreach ([['post_id' => $post->id], ['comment_id' => $comment->id], ['page_id' => $lesson->id]] as $usage) {
        $shown->usages()->create($usage);
    }
    storageRow('In a comment', 8000)->usages()->create(['comment_id' => $comment->id]);
    storageRow('In a chat', 7000)->usages()->create(['chat_message_id' => $message->id]);
    storageRow('In a lock screen', 6000)->usages()->create(['space_lock_screen_id' => $screen->id]);
    storageRow('In a lesson', 5000)->usages()->create(['page_id' => $lesson->id]);
    StorageFiles::material($this->owner, $course, $lesson, 4);
    StorageFiles::material($this->owner, $course, $section, 3);
    StorageFiles::material($this->owner, $course, null, 2);
    $article = StorageFiles::article($library);
    DB::table('community_resources')->update(['captured_images_bytes' => 1000, 'captured_images_disk' => 'public']);

    $files = storageAnswer($this->owner)->assertOk()->json('data.largest_files');

    $postUrl = $at('posts.show', $discussion, ['postSlug' => $post->slug]);
    $lessonUrl = $at('pages.show', $course, ['pageSlug' => $lesson->slug]);
    expect(array_map(fn (array $file) => [$file['name'], ...array_values($file['place'])], $files))->toBe([
        [null, 'post', 'A map of my notes', 'Space of discussion', null, $postUrl, 2],
        [null, 'comment', 'A map of my notes', 'Space of discussion', null, $postUrl.'#comment-'.$comment->cuid, 0],
        [null, 'chat_message', null, 'Space of chat', null, $at('spaces.show', $chat).'?message='.$message->cuid.'#message-'.$message->cuid, 0],
        [null, 'lock_screen', null, 'Space of discussion', null, $at('lock-screens.edit', $locked), 0],
        [null, 'page', 'Week 3', 'Space of course', null, $lessonUrl, 0],
        ['Cheat sheet.pdf', 'page', 'Week 3', 'Space of course', null, $lessonUrl, 0],
        ['Cheat sheet.pdf', 'page', 'Basics', 'Space of course', null, $at('spaces.show', $course), 0],
        ['Cheat sheet.pdf', 'course', null, 'Space of course', null, $at('spaces.show', $course), 0],
        [$article->name, 'article', null, 'Space of resources', null, $at('resources.show', $library, ['resourceSlug' => $article->slug]), 0],
    ])->and(array_unique(array_column($files, 'is_private')))->toBe([false]);
});

/**
 * An image that a private conversation shows, with a text that nobody else may read
 */
function storagePrivateImage(string $marker, int $bytes = 9000): Upload
{
    $message = privateStorageMessage($marker);
    $upload = storageRow($marker, $bytes);
    $upload->usages()->create(['chat_message_id' => $message->id]);

    return $upload;
}

function privateStorageMessage(string $marker): ChatMessage
{
    $conversation = Conversation::query()->create(['community_id' => test()->community->id, 'created_by' => test()->c['member']->id]);
    $conversation->participants()->attach([test()->c['member']->id, test()->c['moderator']->id]);

    return ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => test()->community->id, 'author_id' => test()->c['member']->id, 'body' => $marker]);
}

test('the settings say who has the storage, and a moderator never has it', function () {
    $this->community->update(['moderator_permissions' => array_fill_keys(array_column(KnowiiModeratorPermission::cases(), 'value'), true)]);

    foreach (['owner' => true, 'admin' => true, 'moderator' => false] as $who => $reads) {
        $this->actingAs($this->c[$who])->get(route('communities.settings', ['communitySlug' => $this->community->slug]))
            ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('permissions.canViewStorage', $reads));
    }
});

test('an image of a private conversation gives its size and nothing else, to the owner too', function (string $who) {
    $upload = storagePrivateImage('MARKER-PRIVATE');

    $answer = storageAnswer($this->c[$who])->assertOk();

    expect($answer->json('data.largest_files'))->toBe([
        ['kind' => 'images', 'name' => null, 'bytes' => 9000, 'place' => null, 'is_private' => true, 'goes_on' => null],
    ]);
    $message = ChatMessage::query()->firstOrFail();
    $page = $this->get(route('communities.storage', ['communitySlug' => $this->community->slug]))->assertOk()->getContent();
    foreach ([$answer->getContent(), $page] as $text) {
        expect($text)->not->toContain('MARKER-PRIVATE')->not->toContain($upload->cuid)->not->toContain($message->cuid)
            ->not->toContain((string) $message->conversation?->cuid)->not->toContain($upload->path)->not->toContain($this->c['member']->profile->username);
    }
})->with(['owner', 'admin']);

test('an image is named by its place', function (string $who) {
    $space = StorageFiles::space($this->community, KnowiiSpaceType::Discussion);
    [$first, $second] = [Post::factory()->inSpace($space)->create(['title' => 'First']), Post::factory()->inSpace($space)->create(['title' => 'Second'])];
    // Two images of one size: the order of the list is the same each time
    [$image, $other] = [storageRow('MARKER-TEXT', 9000), storageRow('MARKER-TEXT', 9000)];
    foreach ([$first, $second] as $post) {
        $image->usages()->create(['post_id' => $post->id]);
        $other->usages()->create(['post_id' => $post->id]);
    }
    $answers = fn (): array => [
        storageAnswer($this->c[$who])->assertOk()->json(),
        $this->actingAs($this->c[$who])->get(route('communities.storage', ['communitySlug' => $this->community->slug]))->assertOk()->inertiaProps('storage'),
    ];
    $before = $answers();

    expect($before[0]['data']['largest_files'][0])->toMatchArray(['kind' => 'images', 'name' => null, 'is_private' => false, 'goes_on' => null])
        ->and($before[0]['data']['largest_files'][0]['place'])->toMatchArray(['kind' => 'post', 'title' => 'First', 'others' => 1])
        ->and($before[0]['data']['largest_files'][1])->toBe($before[0]['data']['largest_files'][0])
        ->and(json_encode($before))->not->toContain('MARKER');

    $message = privateStorageMessage('MARKER-PRIVATE');
    $image->usages()->create(['chat_message_id' => $message->id]);
    expect($answers())->toBe($before);

    // The same when the conversation had the image first
    $image->usages()->delete();
    foreach ([['chat_message_id' => $message->id], ['post_id' => $first->id], ['post_id' => $second->id]] as $usage) {
        $image->usages()->create($usage);
    }
    expect($answers())->toBe($before);
})->with(['owner', 'admin']);

test('an image that nothing shows says in which night it goes, and not its text', function (string $created, string $goes) {
    $this->travelTo('2026-12-28 12:00:00');
    storageRow('MARKER-OLD', 5000)->forceFill(['created_at' => $created])->save();

    storageAnswer($this->owner)->assertOk()
        ->assertJsonPath('data.largest_files.0', ['kind' => 'images', 'name' => null, 'bytes' => 5000, 'place' => null, 'is_private' => false, 'goes_on' => $goes]);

    // uploads:prune agrees: the run before leaves it, this one takes it
    $this->travelTo(now()->parse($goes)->subDay());
    $this->artisan('uploads:prune')->assertSuccessful();
    expect(Upload::query()->count())->toBe(1);
    $this->travelTo(now()->parse($goes));
    $this->artisan('uploads:prune')->assertSuccessful();
    expect(Upload::query()->count())->toBe(0);
})->with([
    'old enough: the next night' => ['2026-12-22 03:29:59', '2026-12-29T03:30:00.000000Z'],
    'exactly 7 days at that run: the night after' => ['2026-12-22 03:30:00', '2026-12-30T03:30:00.000000Z'],
    'of today: after its 7 days' => ['2026-12-28 11:00:00', '2027-01-05T03:30:00.000000Z'],
    'before the run of its day' => ['2026-12-28 02:00:00', '2027-01-04T03:30:00.000000Z'],
]);

test('the number of requests to the database does not grow with the files', function (string $who, KnowiiSpaceVisibility $visibility) {
    $space = fn (): Space => tap(StorageFiles::space($this->community, KnowiiSpaceType::Discussion))->update(['visibility' => $visibility]);
    $post = Post::factory()->inSpace($space())->create();
    $count = function () use ($who): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        storageAnswer($this->c[$who])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    storageRow('One', 100)->usages()->create(['post_id' => $post->id]);
    $one = $count();
    foreach (range(1, 15) as $index) {
        storageRow("Image {$index}", $index * 1000)->usages()->create(['post_id' => Post::factory()->inSpace($space())->create()->id]);
    }

    expect($count())->toBeLessThanOrEqual($one + 1);
})->with(['owner', 'admin'], ['members' => [KnowiiSpaceVisibility::Members], 'access groups' => [KnowiiSpaceVisibility::Groups]]);

test('a film is in the list with its event, whether it is published or not', function () {
    $event = StorageFiles::event($this->community);
    StorageFiles::film($event, more: ['published_at' => null]);

    storageAnswer($this->owner)->assertJsonPath('data.largest_files.0', [
        'kind' => 'replays', 'name' => null, 'bytes' => 30 * 1024,
        'place' => [
            'kind' => 'event', 'title' => $event->title, 'space' => $event->space->name, 'community' => null,
            'url' => route('events.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $event->space->slug, 'eventSlug' => $event->slug]), 'others' => 0,
        ],
        'is_private' => false, 'goes_on' => null,
    ]);
});
