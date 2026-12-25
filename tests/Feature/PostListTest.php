<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Content\LeavesMarkers;
use App\Contracts\Uploads\UploadsImages;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/*
 * A list of posts holds the beginning of each text, the counts of its media and one small picture, never the full text (#1593).
 * An answer for one post holds the full text, and the same preview: the list puts such an answer in its place after a live
 * update and after a new post.
 */

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class]);
    Storage::fake('public');
    $this->c = communityWithMembers();
    $this->c['community']->update(['visibility' => KnowiiCommunityVisibility::Public]);
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public]);
});

function postListPath(?string $post = null, string $route = ApiRoutes::COMMUNITY_SPACE_POSTS): string
{
    return ApiRoutes::path($route, array_filter([
        ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid,
        ApiRoutes::PARAM_SPACE => test()->space->cuid,
        ApiRoutes::PARAM_POST => $post,
    ]));
}

/**
 * The posts of the first page of the space, as the page gives them to a reader (null: a visitor)
 *
 * @return list<array<string, mixed>>
 */
function postListOfPage(?User $reader): array
{
    app('auth')->forgetGuards();
    $test = $reader === null ? test() : test()->actingAs($reader);
    $page = $test->get(route('spaces.show', ['communitySlug' => test()->c['community']->slug, 'spaceSlug' => test()->space->slug]))->assertOk()->viewData('page');

    return $page['props']['posts']['items'];
}

/**
 * @return list<array<string, mixed>>
 */
function postListOfApi(?User $reader, int $limit = 100): array
{
    app('auth')->forgetGuards();
    $test = $reader === null ? test() : test()->actingAs($reader);

    return $test->getJson(postListPath().'?limit='.$limit)->assertOk()->json('data');
}

/**
 * The address of an image that a member uploaded, wide enough to have smaller versions
 */
function postListUpload(): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'img');
    imagepng(imagecreatetruecolor(1500, 750), $file);

    return app(UploadsImages::class)->upload(test()->c['member'], test()->c['community'], [
        'file' => new UploadedFile($file, 'photo.png', 'image/png', null, true),
        'alt' => 'A photo',
    ])->url();
}

test('a list of posts holds the excerpt, the counts of the media and a small picture, never the full text', function (string $list, string $reader) {
    $image = postListUpload();
    $this->actingAs($this->c['member'])->postJson(postListPath(), [
        'title' => 'Our garden',
        'body' => "## The beds\n\nWe **planted** [lettuce](https://example.com/lettuce).\n\n![A photo]({$image})\n![Another](https://example.com/x.png)\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\n".str_repeat('More words. ', 50).'THE-END-OF-THE-TEXT',
    ])->assertCreated();

    $person = $reader === 'visitor' ? null : $this->c[$reader];
    $items = $list === 'page' ? postListOfPage($person) : postListOfApi($person);

    expect($items)->toHaveCount(1)
        ->and($items[0]['excerpt'])->toStartWith('The beds We planted lettuce. More words. More words.')->toEndWith('…')
        ->and(mb_strlen($items[0]['excerpt']))->toBeLessThanOrEqual(Constants::POST_EXCERPT_LENGTH)
        ->and($items[0]['images_count'])->toBe(2)
        ->and($items[0]['videos_count'])->toBe(1)
        ->and($items[0]['thumbnail_url'])->toBe(str_replace('.webp', '-640.webp', $image))
        ->and($items[0]['comments_count'])->toBe(0)
        ->and($items[0]['body_html'])->toBeNull()
        ->and($items[0])->not->toHaveKey('body')
        ->and((string) json_encode($items))->not->toContain('THE-END-OF-THE-TEXT')->not->toContain('youtube');
})->with(['page', 'api'])->with(['member', 'outsider', 'visitor']);

test('a post with a picture of another site only has the count and no small picture', function () {
    Post::factory()->inSpace($this->space)->create(['body' => 'x', 'body_html' => '<p><img src="https://example.com/x.png" alt="A photo" /></p>']);

    expect(postListOfApi($this->c['member'])[0])->toMatchArray(['excerpt' => '', 'images_count' => 1, 'videos_count' => 0, 'thumbnail_url' => null]);
});

test('every answer for one post holds the full text, the preview and the number of comments', function () {
    $this->actingAs($this->c['member']);
    $preview = ['excerpt' => 'Hello all', 'images_count' => 0, 'videos_count' => 0, 'thumbnail_url' => null];

    $created = $this->postJson(postListPath(), ['title' => 'My first post', 'body' => 'Hello **all**'])->assertCreated()->json('data');
    expect($created)->toMatchArray([...$preview, 'body_html' => '<p>Hello <strong>all</strong></p>', 'comments_count' => 0]);

    $post = Post::query()->where('cuid', $created['cuid'])->firstOrFail();
    $comment = Comment::factory()->onPost($post)->create();
    Comment::factory()->replyTo($comment)->create();
    $one = postListPath($post->cuid, ApiRoutes::COMMUNITY_SPACE_POST);

    expect($this->getJson($one)->assertOk()->json('data'))->toMatchArray([...$preview, 'body_html' => '<p>Hello <strong>all</strong></p>', 'comments_count' => 2])
        ->and($this->patchJson($one, ['body' => 'Hello _you_'])->assertOk()->json('data'))->toMatchArray([...$preview, 'excerpt' => 'Hello you', 'body_html' => '<p>Hello <em>you</em></p>', 'comments_count' => 2]);

    $pin = postListPath($post->cuid, ApiRoutes::COMMUNITY_SPACE_POST_PIN);
    expect($this->actingAs($this->c['moderator'])->postJson($pin, ['pinned' => true])->assertOk()->json('data'))
        ->toMatchArray([...$preview, 'excerpt' => 'Hello you', 'body_html' => '<p>Hello <em>you</em></p>', 'comments_count' => 2, 'is_pinned' => true]);
});

test('the marker of a deleted post has no preview, whatever the row holds', function () {
    $post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->c['member']->id]);
    Comment::factory()->onPost($post)->create();
    app(LeavesMarkers::class)->markPosts([$post->id]);
    DB::table('posts')->where('id', $post->id)->update(['body_html' => '<p>OLD-TEXT <img src="/storage/a.webp" width="300" height="200" /></p>']);

    $data = $this->actingAs($this->c['admin'])->getJson(postListPath($post->cuid, ApiRoutes::COMMUNITY_SPACE_POST))->assertOk()->json('data');

    expect($data)->toMatchArray(['excerpt' => '', 'images_count' => 0, 'videos_count' => 0, 'thumbnail_url' => null, 'body_html' => ''])
        ->and((string) json_encode($data))->not->toContain('OLD-TEXT');
});

test('a list of posts asks the same number of queries for 2 and for 20 posts', function (string $list) {
    $image = postListUpload();
    $count = function (int $posts) use ($list, $image): int {
        Post::query()->delete();
        foreach (range(1, $posts) as $number) {
            $post = Post::factory()->inSpace($this->space)->create(['body' => "Text {$number}\n\n![A photo]({$image})", 'body_html' => "<p>Text {$number}</p>\n<p><img src=\"{$image}\" alt=\"A photo\" width=\"1500\" height=\"750\" /></p>"]);
            Comment::factory()->onPost($post)->create();
            $post->reactions()->create(['community_id' => $post->community_id, 'user_id' => User::factory()->create()->id, 'emoji' => '👍']);
        }
        $reader = User::query()->findOrFail($this->c['member']->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $items = $list === 'page' ? postListOfPage($reader) : postListOfApi($reader);
        DB::disableQueryLog();
        expect($items)->toHaveCount($posts);

        return count(DB::getQueryLog());
    };
    // The first request of a test warms the caches
    $count(1);

    expect($count(20))->toBe($count(2));
})->with(['page', 'api']);
