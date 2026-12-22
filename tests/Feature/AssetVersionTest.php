<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\SpaceVisit;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/*
 * An Inertia visit names the version of the files of the browser. After a deployment the version is an earlier one: the
 * answer is 409 with the address to load again, and the page does not run for it (#1398, HandleInertiaRequests::handle()).
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))
        ->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->url = route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug]);
});

/**
 * The headers of an Inertia visit: of a browser with the files of now, or of an earlier version
 *
 * @return array<string, string>
 */
function versionHeaders(bool $current): array
{
    return [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'X-Inertia-Version' => $current ? (string) app(HandleInertiaRequests::class)->version(request()) : 'an-earlier-version',
    ];
}

test('a visit with an earlier version gets the address to load again, and stores nothing', function () {
    $member = $this->c['member'];

    $this->actingAs($member)->get($this->url, versionHeaders(false))
        ->assertConflict()
        ->assertHeader('X-Inertia-Location', $this->url)
        ->assertContent('');

    expect(SpaceVisit::query()->where('user_id', $member->id)->exists())->toBeFalse()
        ->and(User::query()->findOrFail($member->id)->last_visit_on)->toBeNull();
});

test('a visit with the current version gets the page, and stores the visit', function () {
    $member = $this->c['member'];

    $this->actingAs($member)->get($this->url, versionHeaders(true))
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'Spaces/Show')
        ->assertJsonPath('props.space.cuid', $this->space->cuid);

    expect(SpaceVisit::query()->where('user_id', $member->id)->where('space_id', $this->space->id)->exists())->toBeTrue()
        ->and(User::query()->findOrFail($member->id)->last_visit_on)->not->toBeNull();
});

test('a full load has no version, and gets the page', function () {
    $this->actingAs($this->c['member'])->get($this->url)->assertOk()->assertInertia(fn ($page) => $page->component('Spaces/Show'));
});

test('a request that is not a GET is not stopped by its version', function () {
    $this->actingAs($this->c['member'])->post(route('logout'), [], versionHeaders(false));

    $this->assertGuest();
});

test('the message of a redirect waits for the page that the browser loads again', function () {
    $this->actingAs($this->c['member'])->withSession(['message' => 'Kept', '_flash' => ['new' => [], 'old' => ['message']]])
        ->get($this->url, versionHeaders(false))->assertConflict()->assertSessionHas('message', 'Kept');
});

test('the link of an invitation is accepted by the load that shows its answer', function () {
    $person = User::factory()->withUserProfile()->create();
    $invitation = $this->c['community']->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Member]);
    $link = URL::temporarySignedRoute('community-invitations.accept', now()->addDay(), ['invitation' => $invitation]);

    $this->actingAs($person)->get($link, versionHeaders(false))->assertConflict();
    expect($invitation->fresh())->not->toBeNull()
        ->and($this->c['community']->users()->whereKey($person->id)->exists())->toBeFalse();

    $this->flushHeaders();
    $this->actingAs($person)->get($link)->assertRedirect(route('communities.show', ['communitySlug' => $this->c['community']->slug]));
    expect($this->c['community']->users()->whereKey($person->id)->exists())->toBeTrue();
});
