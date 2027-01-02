<?php

use App\ApiRoutes;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Cohort;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\MemberTag;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\CohortHosts;
use App\Support\NewMemberGrants;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;

/*
 * The access group of a cohort (#2062, ADR 0108): it opens what it is attached to, no answer names it, and nobody but the cohort changes it.
 * The two walks read the routes of the application, so a new route is in them: one with a parameter that the walk does not know, or one that
 * takes a group, fails here until somebody writes it down.
 */

/** A route with one of these reads one piece of content, or a secret of an address. None of them has to do with the groups */
const COHORT_GROUPS_OTHER_PARAMETERS = [
    'comment', 'conversation', 'conversationCuid', 'course', 'event', 'eventSlug', 'inviteLinkToken', 'material', 'message', 'moderationCase', 'page', 'pageSlug', 'post', 'postSlug', 'previewPage', 'resource', 'resourceSlug',
];

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => array_fill_keys(array_column(KnowiiModeratorPermission::cases(), 'value'), true)]);
    $this->club = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxclub']);
    $this->spaceGroup = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($this->spaceGroup)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $this->program = Program::factory()->published()->forGroups($this->club)->create(['community_id' => $this->community->id]);
    $this->cohort = Cohort::factory()->of($this->program)->open()->byTheDoor()->hostedBy($this->c['member'])->create();
    $this->group = $this->cohort->accessGroup;
    inGroup($this->club, $this->c['member']);
    foreach ([$this->club, $this->group] as $group) {
        $this->space->accessGroups()->attach($group);
        $this->spaceGroup->accessGroups()->attach($group);
    }
    $this->link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $this->link->accessGroups()->attach($this->club);
    $this->tag = MemberTag::factory()->create(['community_id' => $this->community->id]);
    $this->grant = AccessGroupGrant::query()->where('cohort_id', $this->cohort->id)->sole();
});

function cohortGroupsImport(): InvitationImport
{
    $file = UploadedFile::fake()->createWithContent('people.csv', "email,access_groups\nnew@example.com,Qxclub\n");
    test()->actingAs(test()->c['owner'])->post('/api/v1/communities/'.test()->community->cuid.'/invitation-imports', ['file' => $file, 'access_groups' => [test()->club->cuid]], ['Accept' => 'application/json'])->assertCreated();

    return InvitationImport::query()->sole();
}

test('no page and no answer of the API names the group of a cohort', function (string $role) {
    $import = cohortGroupsImport();
    $values = [
        'community' => $this->community->cuid, 'communitySlug' => $this->community->slug, 'accessGroup' => $this->club->cuid, 'spaceGroup' => $this->spaceGroup->cuid, 'space' => $this->space->cuid,
        'lockedSpace' => $this->space->cuid, 'spaceSlug' => $this->space->slug, 'program' => $this->program->cuid, 'programSlug' => $this->program->slug, 'cohort' => $this->cohort->cuid, 'cohortSlug' => $this->cohort->slug, 'inviteLink' => $this->link->cuid,
        'invitationImport' => $import->cuid, 'importCuid' => $import->cuid, 'memberTag' => $this->tag->cuid, 'username' => $this->c['member']->username,
    ];
    $read = $names = $unknown = $odd = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();
        $isOfTheApp = str_contains($uri, '{community') || str_starts_with($uri, 'api/v1/user') || in_array($uri, ['dashboard', 'events', 'programs'], true);
        if (! $isOfTheApp || ! in_array('GET', $route->methods(), true) || array_intersect($route->parameterNames(), COHORT_GROUPS_OTHER_PARAMETERS) !== []) {
            continue;
        }
        if (array_diff($route->parameterNames(), array_keys($values)) !== []) {
            $unknown[] = $uri;

            continue;
        }
        $address = '/'.preg_replace_callback('/\{(\w+)\??\}/', static fn (array $match): string => $values[$match[1]], $uri).'?since='.now()->subDay()->toDateString().'&query=Cohort';
        app('auth')->forgetGuards();
        // A page has the same data in its JSON answer
        $answer = $this->actingAs(User::query()->findOrFail($this->c[$role]->id))->get($address, str_starts_with($uri, 'api/') ? ['Accept' => 'application/json'] : ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
        $text = (string) $answer->getContent();
        // A space of another kind refuses what it does not have
        in_array($answer->status(), [200, 302, 303, 403, 404, ...(str_contains($uri, '/spaces/{space}/') ? [422] : [])], true) || $odd[] = $answer->status().' '.$uri.' '.substr($text, 0, 200);
        $read[] = $uri;
        expect(str_contains($text, $this->group->cuid) || str_contains($text, $this->group->name) || str_contains($text, $this->grant->cuid))->toBeFalse("{$role}: {$address}");
        if (str_contains($text, 'Qxclub')) {
            $names[] = $uri;
        }
    }

    // A parameter that is new: give it a value, or write that it has nothing to do with the groups
    expect($unknown)->toBe([])->and($odd)->toBe([])
        ->and(count($read))->toBeGreaterThan(50)
        // The walk sees a group where a group is
        ->and(count($names))->toBeGreaterThan($role === 'member' ? 0 : 7, implode(', ', $names))
        ->and($role === 'owner' ? $names : ['community/{communitySlug}/settings'])->toContain('community/{communitySlug}/settings');
})->with(['owner', 'moderator', 'member']);

/**
 * Each request that gives a group, or that changes one: the method, the address after the one of the community, and the body
 *
 * @return array<string, array{string, string, array<string, mixed>}>
 */
function cohortGroupWrites(): array
{
    $t = test();
    $group = 'access-groups/'.$t->group->cuid;
    $groups = ['access_groups' => [$t->club->cuid, $t->group->cuid]];
    $space = ['name' => 'Another', 'type' => 'discussion', 'visibility' => 'groups', 'posting_policy' => 'members', 'space_group_cuid' => $t->spaceGroup->cuid, ...$groups];

    return [
        'PATCH access-groups/{accessGroup}' => ['PATCH', $group, ['name' => 'Mine now']],
        'DELETE access-groups/{accessGroup}' => ['DELETE', $group, []],
        'POST access-groups/{accessGroup}/members' => ['POST', $group.'/members', ['user_cuid' => $t->c['admin']->cuid, 'member' => $t->c['admin']->cuid]],
        'DELETE access-groups/{accessGroup}/members/{member}' => ['DELETE', $group.'/members/'.$t->c['member']->cuid, []],
        'PUT access-groups/{accessGroup}/rules' => ['PUT', $group.'/rules', ['entitlement_keys' => ['gold']]],
        'PUT access-groups/{accessGroup}/space-groups' => ['PUT', $group.'/space-groups', ['space_groups' => []]],
        'PATCH access-grants/{accessGrant}' => ['PATCH', 'access-grants/'.$t->grant->cuid, ['ends_at' => now()->addWeek()->toIso8601String()]],
        'DELETE access-grants/{accessGrant}' => ['DELETE', 'access-grants/'.$t->grant->cuid, []],
        'PUT space-groups/{spaceGroup}/access-groups' => ['PUT', 'space-groups/'.$t->spaceGroup->cuid.'/access-groups', $groups],
        'POST spaces' => ['POST', 'spaces', $space],
        'PATCH spaces/{space}' => ['PATCH', 'spaces/'.$t->space->cuid, $groups],
        'POST invitations' => ['POST', 'invitations', ['email' => 'new@example.com', 'role' => 'member', ...$groups]],
        'POST invite-links' => ['POST', 'invite-links', ['name' => 'Spring', ...$groups]],
        'PATCH invite-links/{inviteLink}' => ['PATCH', 'invite-links/'.$t->link->cuid, $groups],
        'PUT onboarding' => ['PUT', 'onboarding', ['landing_space' => null, ...$groups]],
        'POST programs' => ['POST', 'programs', ['title' => 'Another path', 'door' => 'groups', ...$groups]],
        'PATCH programs/{program}' => ['PATCH', 'programs/'.$t->program->cuid, ['door' => 'groups', ...$groups]],
        'POST invitation-imports' => ['POST', 'invitation-imports', [...$groups]],
    ];
}

test('the list of the writes holds every route that takes a group', function () {
    $takes = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        if (! str_starts_with($route->uri(), ApiRoutes::BASE_PATH.'/') || in_array('GET', $route->methods(), true) || ! str_contains($route->getActionName(), '@')) {
            continue;
        }
        $fields = array_map(static fn (ReflectionAttribute $field): string => (string) $field->getArguments()[0], (new ReflectionMethod(...explode('@', $route->getActionName())))->getAttributes(BodyParameter::class));
        if (preg_match('/\{(accessGroup|accessGrant)\}/', $route->uri()) === 1 || preg_grep('/access_group/', $fields) !== []) {
            $takes[] = $route->methods()[0].' '.str_replace(ApiRoutes::BASE_PATH.'/'.ApiRoutes::COMMUNITY.'/', '', $route->uri());
        }
    }

    expect(array_keys(cohortGroupWrites()))->toEqualCanonicalizing($takes);
});

/**
 * What the database holds of the groups
 *
 * @return array<string, mixed>
 */
function cohortGroupRows(): array
{
    $tables = ['access_groups', 'access_group_members', 'access_group_grants', 'access_group_space', 'access_group_space_group', 'access_group_rules', 'invite_link_access_groups', 'community_invitation_access_groups', 'access_group_program', 'community_invitations', 'invite_links', 'programs', 'spaces', 'invitation_imports'];

    return array_combine($tables, array_map(static fn (string $table): array => array_map(static fn (object $row): array => (array) $row, DB::table($table)->get()->all()), $tables));
}

test('every request that gives the group of a cohort or changes it is refused, and nothing changes', function (string $name) {
    [$method, $path, $body] = cohortGroupWrites()[$name];
    $ask = function (string $role) use ($method, $path, $body): TestResponse {
        app('auth')->forgetGuards();
        $this->actingAs(User::query()->findOrFail($this->c[$role]->id));
        $address = '/api/v1/communities/'.$this->community->cuid.'/'.$path;

        return $path === 'invitation-imports'
            ? $this->post($address, [...$body, 'file' => UploadedFile::fake()->createWithContent('people.csv', "email\nnew@example.com\n")], ['Accept' => 'application/json'])
            : $this->json($method, $address, $body);
    };
    $before = cohortGroupRows();

    $answer = $ask('owner');
    // A reason of a cohort has no address of its own
    str_contains($name, 'accessGrant') ? $answer->assertNotFound() : $answer->assertConflict()->assertJsonPath('metadata.reason', 'cohort_group')->assertJsonPath('message', 'This access group belongs to a cohort. Only the cohort changes it.');
    // A member gets the answer of every other group
    expect($ask('member')->status())->toBeIn([403, 404])->and(cohortGroupRows())->toEqual($before);
})->with([
    'PATCH access-groups/{accessGroup}', 'DELETE access-groups/{accessGroup}', 'POST access-groups/{accessGroup}/members', 'DELETE access-groups/{accessGroup}/members/{member}', 'PUT access-groups/{accessGroup}/rules', 'PUT access-groups/{accessGroup}/space-groups',
    'PATCH access-grants/{accessGrant}', 'DELETE access-grants/{accessGrant}', 'PUT space-groups/{spaceGroup}/access-groups', 'POST spaces', 'PATCH spaces/{space}', 'POST invitations', 'POST invite-links', 'PATCH invite-links/{inviteLink}', 'PUT onboarding',
    'POST programs', 'PATCH programs/{program}', 'POST invitation-imports',
]);

test('the address of the group is one of nothing for a reader, and no file of invitations finds its name', function () {
    foreach (['members', 'rules', 'space-groups'] as $part) {
        $this->actingAs($this->c['owner'])->getJson('/api/v1/communities/'.$this->community->cuid.'/access-groups/'.$this->group->cuid.'/'.$part)->assertNotFound();
    }

    $file = UploadedFile::fake()->createWithContent('people.csv', "email,access_groups\nnew@example.com,{$this->group->name}\n");
    $this->post('/api/v1/communities/'.$this->community->cuid.'/invitation-imports', ['file' => $file], ['Accept' => 'application/json'])->assertCreated();
    // The answer of a name that nobody has
    expect(DB::table('invitation_import_rows')->sole()->reason)->toBe('unknown_access_group');
});

test('a save of the groups of a space or of a space group leaves the group of a cohort where it is', function () {
    $other = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxother']);
    $groups = ['access_groups' => [$other->cuid]];
    $this->actingAs($this->c['owner'])->patchJson('/api/v1/communities/'.$this->community->cuid.'/spaces/'.$this->space->cuid, $groups)->assertOk()->assertJsonPath('data.access_groups', [['cuid' => $other->cuid, 'name' => 'Qxother']]);
    $this->putJson('/api/v1/communities/'.$this->community->cuid.'/space-groups/'.$this->spaceGroup->cuid.'/access-groups', $groups)->assertOk()->assertJsonCount(1, 'data');

    foreach ([$this->space, $this->spaceGroup] as $place) {
        expect($place->accessGroups()->pluck('access_groups.id')->all())->toEqualCanonicalizing([$other->id, $this->group->id]);
    }
    // The member is not in the club's place any more, and reads the space as a host
    expect($this->c['member']->fresh()->can('view', $this->space->fresh()))->toBeTrue();

    // A space of a cohort alone: the list of its groups is empty, and a save sends it back
    $this->spaceGroup->accessGroups()->detach();
    $this->space->accessGroups()->sync([$this->group->id]);
    $this->patchJson('/api/v1/communities/'.$this->community->cuid.'/spaces/'.$this->space->cuid, ['name' => 'Qxspace', 'access_groups' => []])->assertOk()->assertJsonPath('data.access_groups', []);
    expect($this->space->accessGroups()->pluck('access_groups.id')->all())->toBe([$this->group->id]);
});

test('the group of a cohort does not count for the limit, and a new member never gets it', function () {
    expect($this->community->accessGroups()->count())->toBe(1);
    // The database refuses the mark too, so the join has nothing to read
    expect(fn () => DB::transaction(fn () => DB::table('access_groups')->where('id', $this->group->id)->update(['for_new_members' => true])))->toThrow('access_groups_cohort_check')
        ->and(NewMemberGrants::lockDefaults($this->community, [$this->group->id, $this->club->id])->modelKeys())->toBe([$this->club->id]);
});

test('the exports have the cohort and its hosts, and never its group', function () {
    $zip = new ZipArchive;
    expect($zip->open(app(ExportsCommunities::class)->export($this->community)))->toBeTrue();
    $files = array_map(static fn (int $index): string => (string) $zip->getFromIndex($index), range(0, $zip->numFiles - 1));
    $programs = json_decode((string) $zip->getFromName('programs.json'), true);
    $zip->close();

    expect(implode('', $files))->not->toContain($this->group->cuid)->not->toContain($this->group->name)
        ->and($programs['programs'][0]['cohorts'])->toHaveCount(1)
        ->and($programs['programs'][0]['cohorts'][0])->toMatchArray(['cuid' => $this->cohort->cuid, 'state' => 'open', 'hosts' => [$this->c['member']->cuid]]);
});

test('the export of a host has the cohort that they lead, and never its group', function () {
    $zip = new ZipArchive;
    expect($zip->open(app(ExportsUsers::class)->export($this->c['member'])))->toBeTrue();
    $files = array_map(static fn (int $index): string => (string) $zip->getFromIndex($index), range(0, $zip->numFiles - 1));
    $activity = json_decode((string) $zip->getFromName('activity.json'), true);
    $zip->close();

    expect(implode('', $files))->toContain('Qxclub')->not->toContain($this->group->cuid)->not->toContain($this->group->name)
        ->and($activity['cohorts_led'])->toHaveCount(1)
        ->and($activity['cohorts_led'][0])->toMatchArray(['cohort' => $this->cohort->cuid, 'program' => $this->program->cuid, 'title' => $this->cohort->title]);
});

// ---------------------------------------------------------------------------------------------------------------------
// The reason `cohort`
// ---------------------------------------------------------------------------------------------------------------------

test('the group of a cohort takes the reason of its cohort only, and no other group takes that one', function () {
    $other = Cohort::factory()->of($this->program)->create();
    $admin = $this->c['admin'];

    foreach ([[$this->group, AccessReason::manual($this->c['owner']->id)], [$this->group, AccessReason::newMember()], [$this->group, AccessReason::cohort($other->id)], [$this->club, AccessReason::cohort($this->cohort->id)]] as [$group, $reason]) {
        expect(AccessGroupMemberships::give($group, $admin, $reason))->toBeNull()->and(reasonsFor($group, $admin))->toBe([]);
    }
    expect(AccessGroupMemberships::give($this->group, $admin, AccessReason::cohort($this->cohort->id)))->toBe(AccessGroupMemberships::ADDED)
        ->and(AccessGroupMemberships::give($this->group, $admin, AccessReason::cohort($this->cohort->id)))->toBe(AccessGroupMemberships::KEPT)
        ->and(reasonsFor($this->group, $admin))->toBe(['cohort']);
});

test('the end of one reason of a person leaves the other one, in both orders', function () {
    $member = $this->c['member'];
    expect(AccessGroupMemberships::releaseCohort($this->group->id, $member->id))->toBe(AccessGroupMemberships::REMOVED)
        ->and(reasonsFor($this->group, $member))->toBe([])->and(reasonsFor($this->club, $member))->toBe(['manual'])
        ->and($member->fresh()->can('view', $this->space->fresh()))->toBeTrue('the club opens the space')
        // A second end has nothing to end
        ->and(AccessGroupMemberships::releaseCohort($this->group->id, $member->id))->toBeNull();

    AccessGroupMemberships::give($this->group, $member, AccessReason::cohort($this->cohort->id));
    AccessGroupMemberships::takeAway($this->club, $member, $this->c['owner']);
    expect(reasonsFor($this->group, $member))->toBe(['cohort'])->and($member->fresh()->can('view', $this->space->fresh()))->toBeTrue('the cohort opens the space')
        // Two periods in the cohort are two lines
        ->and(AccessGroupGrant::query()->where('cohort_id', $this->cohort->id)->count())->toBe(2);

    CohortHosts::set($this->cohort, $this->community, [$this->c['admin']->id]);
    expect($member->fresh()->can('view', $this->space->fresh()))->toBeFalse();
});
