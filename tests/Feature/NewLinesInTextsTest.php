<?php

use App\ApiRoutes;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Enums\KnowiiCaptureSource;
use App\Enums\KnowiiResourceType;
use App\Enums\KnowiiSpaceType;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Post;
use App\Models\Resource;
use App\Models\ResourceCapture;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Support\ContentPreview;
use App\Support\MailMemberText;

/*
 * What the field shows on two lines, people read on two lines (#1581). MarkdownTest.php has the table of the cases: a list, a quote,
 * code, a table, a link.
 */

const TWO_LINES = "Sow the seeds\nWater them";
const TWO_LINES_HTML = "<p>Sow the seeds<br />\nWater them</p>";

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->post = Post::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion]))->create();
});

test('the preview, the saved text and the email of a comment have the same two lines (#1581)', function () {
    $preview = $this->actingAs($this->c['member'])
        ->postJson('api/v1/'.ApiRoutes::MARKDOWN_PREVIEW, ['markdown' => TWO_LINES, 'community_cuid' => $this->c['community']->cuid])
        ->assertOk()->json('data.html');
    $comment = app(CreatesComments::class)->create($this->c['member'], $this->post, ['body' => TWO_LINES]);

    expect($preview)->toBe(TWO_LINES_HTML)
        ->and($comment->body_html)->toBe($preview)
        // One paragraph with two lines, and one line where there is room for one only
        ->and(MailMemberText::ofHtml($comment->body_html, 1500)->paragraphs)->toBe([TWO_LINES])
        ->and(ContentPreview::ofHtml($comment->body_html, 200)->summary)->toBe('Sow the seeds Water them');
});

test('a text of before keeps its look until somebody changes it (#1581)', function () {
    $before = "<p>Sow the seeds\nWater them</p>";
    $comment = Comment::factory()->onPost($this->post)->create(['author_id' => $this->c['member']->id, 'body' => TWO_LINES, 'body_html' => $before]);

    $this->actingAs($this->c['member'])->get(route('posts.show', [
        'communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->post->space->slug, 'postSlug' => $this->post->slug,
    ]))->assertInertia(fn ($page) => $page->where('comments.0.body_html', $before));

    app(UpdatesComments::class)->update($this->c['member'], $comment, ['body' => TWO_LINES.' well']);
    expect($comment->fresh()?->body_html)->toBe("<p>Sow the seeds<br />\nWater them well</p>");
});

test('a captured article joins the lines that its source cut (#1581)', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Resources]);
    $resource = CommunityResource::factory()->create([
        'space_id' => $space->id,
        'type' => KnowiiResourceType::Article,
        'resource_id' => Resource::factory()->create(['url' => 'https://example.com/post'])->id,
    ]);
    ResourceCapture::factory()->create(['community_resource_id' => $resource->id, 'markdown' => TWO_LINES, 'source' => KnowiiCaptureSource::Server]);

    $this->actingAs($this->c['member'])->get(route('resources.show', [
        'communitySlug' => $this->c['community']->slug, 'spaceSlug' => $space->slug, 'resourceSlug' => $resource->slug,
    ]))->assertInertia(fn ($page) => $page->where('article.html', "<p>Sow the seeds\nWater them</p>"));
});

test('a legal page joins the lines of its file (#1581)', function () {
    $this->useLegalFolder(['policy.md' => "---\ntitle: Our privacy\nupdated: 2027-01-01\n---\n\n".TWO_LINES]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page->where('html', "<p>Sow the seeds\nWater them</p>"));
});
