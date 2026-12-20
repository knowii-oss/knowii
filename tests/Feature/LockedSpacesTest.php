<?php

use App\ApiRoutes;
use App\Support\Markdown;

/*
 * The table of section 5 of the design of locked spaces (#1421, ADR 0082): what a member without access gets, place by
 * place. Each test names its row.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
});

test('row 30: the preview without video players gives the HTML of a lock screen, a video link stays a link', function () {
    $markdown = "Join us:\n\nhttps://youtu.be/dQw4w9WgXcQ";

    $html = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown, 'videos' => false])
        ->assertOk()
        ->json('data.html');

    expect($html)->toBe(Markdown::render($markdown, videos: false))
        ->not->toContain('video-embed')
        ->toContain('href="https://youtu.be/dQw4w9WgXcQ"');

    // Without the option, the preview keeps the players of every other text
    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown])
        ->assertOk()
        ->assertJsonPath('data.html', Markdown::render($markdown));
    expect(Markdown::render($markdown))->toContain('video-embed');
});

test('row 30: the preview refuses an option that is not a boolean', function () {
    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => 'Hello', 'videos' => 'no'])
        ->assertStatus(400)
        ->assertJsonValidationErrors(['videos'], 'errors');
});
