<?php

use App\ApiRoutes;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

/*
 * The table of section 5 of the design of locked spaces (#1421, ADR 0082): what a member without access gets, place by
 * place. Each test names its row.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
});

/**
 * A space of the access group "Paid members" in its own space group, shown locked. No user of the fixture is in the group
 *
 * @param  array<string, mixed>  $attributes
 */
function lockedSpaceIn(Community $community, array $attributes = []): Space
{
    $group = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->first()
        ?? AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))
        ->create(['type' => KnowiiSpaceType::Discussion, 'name' => 'Advanced course', ...$attributes, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    $space->accessGroups()->attach($group);

    return $space;
}

function lockedScreenPath(Community $community, string $spaceCuid): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_LOCKED_SPACE => $spaceCuid]);
}

/**
 * The account again from the database, in a new browser: no relation of an earlier request stays
 */
function lockedReader(?User $user): ?User
{
    newBrowser();

    return $user === null ? null : User::query()->findOrFail($user->id);
}

const LOCKED_SPACE_KEYS = ['cuid', 'name', 'slug', 'emoji', 'type', 'space_group_cuid', 'locked'];

test('row 7: a member who sees the space locked reads its lock screen, without the source, the switch or a date, and does not write it', function () {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community, ['emoji' => '🎓']);
    app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh() ?? $space, [
        'show_locked' => true,
        'title' => 'Join the advanced course',
        'body' => 'Six **weeks** of practice.',
        'ways_in' => [['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course']],
    ]);
    $path = lockedScreenPath($community, $space->cuid);

    $data = $this->actingAs(lockedReader($this->c['member']))->getJson($path)->assertOk()->json('data');

    expect(array_keys($data))->toBe(['space', 'title', 'body_html', 'image', 'ways_in'])
        ->and($data['space'])->toBe([
            'cuid' => $space->cuid,
            'name' => 'Advanced course',
            'slug' => $space->slug,
            'emoji' => '🎓',
            'type' => 'discussion',
            'space_group_cuid' => $space->spaceGroup->cuid,
            'locked' => true,
        ])
        ->and($data['title'])->toBe('Join the advanced course')
        ->and($data['body_html'])->toBe('<p>Six <strong>weeks</strong> of practice.</p>')
        ->and($data['image'])->toBeNull()
        ->and($data['ways_in'])->toBe([['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course']]);

    // The writers keep their answer, with the same locked shape
    $writer = $this->actingAs(lockedReader($this->c['owner']))->getJson($path)->assertOk()->json('data');
    expect($writer['space'])->toBe($data['space'])
        ->and($writer['body'])->toBe('Six **weeks** of practice.');

    // The member does not write it
    $this->actingAs(lockedReader($this->c['member']))->putJson($path, ['show_locked' => false])->assertForbidden();
    expect($space->fresh()?->show_locked)->toBeTrue();
});

test('row 7: an empty lock screen gives the name of the space as its title, and nothing else', function () {
    $space = lockedSpaceIn($this->c['community']);

    $this->actingAs(lockedReader($this->c['member']))->getJson(lockedScreenPath($this->c['community'], $space->cuid))
        ->assertOk()
        ->assertExactJsonStructure(['category', 'type', 'message', 'data' => ['space' => LOCKED_SPACE_KEYS, 'title', 'body_html', 'image', 'ways_in']])
        ->assertJsonPath('data.title', 'Advanced course')
        ->assertJsonPath('data.body_html', '')
        ->assertJsonPath('data.image', null)
        ->assertJsonPath('data.ways_in', []);
});

test('row 7: the other readers of the lock screen get the answer of every route under a space', function (string $reader, int $status) {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community);
    $other = communityWithMembers();
    [$user, $cuid] = match ($reader) {
        'a member, the space hidden' => (function () use ($space) {
            $space->update(['show_locked' => false]);

            return [$this->c['member'], $space->cuid];
        })(),
        'a member, a space that does not exist' => [$this->c['member'], (new Cuid2)->toString()],
        'a person who is not a member' => [$this->c['outsider'], $space->cuid],
        'a member of another community' => [$other['member'], $space->cuid],
        'a visitor' => [null, $space->cuid],
        default => throw new LogicException($reader),
    };

    $client = lockedReader($user);
    ($client === null ? $this : $this->actingAs($client))->getJson(lockedScreenPath($community, $cuid))->assertStatus($status);
})->with([
    'a member, the space hidden' => ['a member, the space hidden', 403],
    'a member, a space that does not exist' => ['a member, a space that does not exist', 404],
    'a person who is not a member' => ['a person who is not a member', 404],
    'a member of another community' => ['a member of another community', 404],
    'a visitor' => ['a visitor', 401],
]);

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
