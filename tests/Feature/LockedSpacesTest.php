<?php

use App\ApiRoutes;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;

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

test('row 30: the save stores the HTML of the preview, and content:render-again renders the lock screens with the same rule', function () {
    $community = $this->c['community'];
    $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    $space->accessGroups()->attach($group);
    $markdown = "Join us:\n\nhttps://youtu.be/dQw4w9WgXcQ";

    $preview = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown, 'videos' => false])
        ->json('data.html');
    $lockScreen = app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh(), ['show_locked' => true, 'body' => $markdown]);
    expect($lockScreen->body_html)->toBe($preview);

    // A stored HTML of before: the command renders it again, and the video link stays a link
    DB::table('space_lock_screens')->where('id', $lockScreen->id)->update(['body_html' => '<p>old</p>']);
    $this->artisan('content:render-again')->assertSuccessful();

    $html = (string) DB::table('space_lock_screens')->where('id', $lockScreen->id)->value('body_html');
    expect($html)->toBe($preview)
        ->not->toContain('video-embed')
        ->and(app(RendersContentAgain::class)->renderAgain(true)['lock_screens'])->toBe(['checked' => 1, 'changed' => 0]);
});

test('row 30: the preview without video players gives the HTML of the save with the community too: no mention link', function () {
    $community = $this->c['community'];
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create();
    $markdown = "Ask @{$this->c['admin']->username} for help.";

    $preview = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown, 'videos' => false, 'community_cuid' => $community->cuid])
        ->assertOk()
        ->json('data.html');
    $saved = app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh(), ['show_locked' => false, 'body' => $markdown])->body_html;

    expect($preview)->toBe($saved)
        ->not->toContain('class="mention"');
});

test('row 30: the preview refuses an option that is not a boolean', function () {
    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => 'Hello', 'videos' => 'no'])
        ->assertStatus(400)
        ->assertJsonValidationErrors(['videos'], 'errors');
});
