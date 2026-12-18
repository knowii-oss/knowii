<?php

use App\ApiRoutes;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use Illuminate\Testing\TestResponse;

/*
 * The Markdown source of a post, a page and an event goes to the people who may edit it (ADR 0044, "What a visitor gets
 * of members"): on the pages to the reader who may edit the item, in the API to the members of the community (the editor
 * of a member reads it there). Every reader gets the rendered HTML.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $make = fn (KnowiiSpaceType $type) => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Public]);

    $this->discussion = $make(KnowiiSpaceType::Discussion);
    // The author is a plain member: the post is theirs to edit, and nobody else's
    $this->post = Post::factory()->inSpace($this->discussion)->create([
        'author_id' => $this->c['member']->id, 'body' => 'SOURCE-OF-THE-POST', 'body_html' => '<p>The post</p>',
    ]);

    // The pages of a page space are edited by its moderators (the owner, the admins, the moderators)
    $this->pagesSpace = $make(KnowiiSpaceType::Pages);
    $this->page = Page::factory()->inSpace($this->pagesSpace)->create([
        'author_id' => $this->c['owner']->id, 'title' => 'Start here', 'position' => 1, 'body' => 'SOURCE-OF-THE-PAGE', 'body_html' => '<p>The page</p>',
    ]);

    // An event is edited by its host, the owner and the admins
    $this->eventsSpace = $make(KnowiiSpaceType::Events);
    $this->event = EventModel::factory()->inSpace($this->eventsSpace)->hostedBy($this->c['member'])->past()->create([
        'body' => 'SOURCE-OF-THE-EVENT', 'body_html' => '<p>The event</p>', 'notes' => 'SOURCE-OF-THE-NOTES', 'notes_html' => '<p>The notes</p>',
    ]);
});

function sourceReadAs(string $reader, string $url, bool $json = false): TestResponse
{
    $test = test();
    app('auth')->forgetGuards();
    if ($reader !== 'visitor') {
        $test->actingAs($test->c[$reader]);
    }

    return $json ? $test->getJson($url) : $test->get($url);
}

/**
 * @return array<string, mixed>
 */
function sourceProp(TestResponse $response, string $name): array
{
    /** @var array{props: array<string, array<string, mixed>>} $page */
    $page = $response->assertOk()->viewData('page');

    return $page['props'][$name];
}

function sourcePostUrl(): string
{
    $t = test();

    return route('posts.show', ['communitySlug' => $t->c['community']->slug, 'spaceSlug' => $t->discussion->slug, 'postSlug' => $t->post->slug]);
}

function sourcePageUrl(): string
{
    $t = test();

    return route('pages.show', ['communitySlug' => $t->c['community']->slug, 'spaceSlug' => $t->pagesSpace->slug, 'pageSlug' => $t->page->slug]);
}

function sourceEventUrl(): string
{
    $t = test();

    return route('events.show', ['communitySlug' => $t->c['community']->slug, 'spaceSlug' => $t->eventsSpace->slug, 'eventSlug' => $t->event->slug]);
}

/**
 * @return array<string, string>
 */
function sourceApiUrls(): array
{
    $t = test();
    $community = $t->c['community']->cuid;

    return [
        'post' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST, [ApiRoutes::PARAM_COMMUNITY => $community, ApiRoutes::PARAM_SPACE => $t->discussion->cuid, ApiRoutes::PARAM_POST => $t->post->cuid]),
        'page' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_PAGE, [ApiRoutes::PARAM_COMMUNITY => $community, ApiRoutes::PARAM_SPACE => $t->pagesSpace->cuid, ApiRoutes::PARAM_PAGE => $t->page->cuid]),
        'event' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [ApiRoutes::PARAM_COMMUNITY => $community, ApiRoutes::PARAM_SPACE => $t->eventsSpace->cuid, ApiRoutes::PARAM_EVENT => $t->event->cuid]),
    ];
}

test('the page of a post gives its source to its author only, and its HTML to every reader', function (string $reader) {
    $post = sourceProp(sourceReadAs($reader, sourcePostUrl()), 'post');

    expect($post)->not->toHaveKey('body')
        ->and($post['body_html'])->toBe('<p>The post</p>')
        ->and((string) json_encode($post))->not->toContain('SOURCE-OF-THE-POST');
})->with(['visitor', 'outsider', 'admin', 'moderator']);

test('the author of a post gets its source on its page, to edit it', function () {
    expect(sourceProp(sourceReadAs('member', sourcePostUrl()), 'post')['body'])->toBe('SOURCE-OF-THE-POST');
});

test('the page of a page gives its source to the people who manage the pages only, and its HTML to every reader', function (string $reader) {
    $page = sourceProp(sourceReadAs($reader, sourcePageUrl()), 'page');

    expect($page['body'])->toBeNull()
        ->and($page['body_html'])->toBe('<p>The page</p>')
        ->and((string) json_encode($page))->not->toContain('SOURCE-OF-THE-PAGE');
})->with(['visitor', 'outsider', 'member']);

test('the people who manage the pages get the source of a page on its page, to edit it', function (string $reader) {
    expect(sourceProp(sourceReadAs($reader, sourcePageUrl()), 'page')['body'])->toBe('SOURCE-OF-THE-PAGE');
})->with(['owner', 'admin', 'moderator']);

test('the page of an event gives its sources to the people who change it only, and its HTML to every reader', function (string $reader) {
    $event = sourceProp(sourceReadAs($reader, sourceEventUrl()), 'event');

    expect($event['body'])->toBeNull()
        ->and($event['notes'])->toBeNull()
        ->and($event['body_html'])->toBe('<p>The event</p>')
        ->and($event['notes_html'])->toBe('<p>The notes</p>')
        ->and((string) json_encode($event))->not->toContain('SOURCE-OF-THE-EVENT')->not->toContain('SOURCE-OF-THE-NOTES');
})->with(['visitor', 'outsider', 'moderator']);

test('the host, the owner and the admins get the sources of an event on its page and in its form', function (string $reader) {
    $event = sourceProp(sourceReadAs($reader, sourceEventUrl()), 'event');
    expect($event['body'])->toBe('SOURCE-OF-THE-EVENT')
        ->and($event['notes'])->toBe('SOURCE-OF-THE-NOTES');

    $form = route('events.edit', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->eventsSpace->slug, 'eventSlug' => $this->event->slug]);
    expect(sourceProp(sourceReadAs($reader, $form), 'event')['body'])->toBe('SOURCE-OF-THE-EVENT');
})->with(['member', 'owner', 'admin']);

test('the API gives the sources to the members of the community only', function (string $item) {
    $url = sourceApiUrls()[$item];
    $source = ['post' => 'SOURCE-OF-THE-POST', 'page' => 'SOURCE-OF-THE-PAGE', 'event' => 'SOURCE-OF-THE-EVENT'][$item];

    foreach (['visitor', 'outsider'] as $reader) {
        $data = sourceReadAs($reader, $url, true)->assertOk()->json('data');
        expect($data['body'] ?? null)->toBeNull("{$item} for a {$reader}")
            ->and($data['notes'] ?? null)->toBeNull()
            ->and($data['body_html'])->not->toBeNull()
            ->and((string) json_encode($data))->not->toContain('SOURCE-OF-THE-');
    }

    // A member who may not edit the item still gets it: the editor of the API needs it, and a member reads the space anyway
    foreach (['moderator', 'member', 'owner'] as $reader) {
        expect(sourceReadAs($reader, $url, true)->assertOk()->json('data.body'))->toBe($source, "{$item} for a {$reader}");
    }
})->with(['post', 'page', 'event']);
