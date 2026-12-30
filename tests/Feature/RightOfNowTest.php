<?php

use App\Contracts\AccessGroups\CreatesAccessGroups;
use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Contracts\AccessGroups\SetsAccessGroupRules;
use App\Contracts\AccessGroups\UpdatesAccessGroups;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunityIndexing;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\Communities\UpdatesOnboarding;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\InviteLinks\CreatesInviteLinks;
use App\Contracts\InviteLinks\DeletesInviteLinks;
use App\Contracts\InviteLinks\UpdatesInviteLinks;
use App\Contracts\MemberTags\CreatesMemberTags;
use App\Contracts\MemberTags\DeletesMemberTags;
use App\Contracts\MemberTags\UpdatesMemberTags;
use App\Exceptions\TechnicalException;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\InviteLink;
use App\Models\MemberTag;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * An act on a whole community has the right of now (App\Support\RightOfNow): the owner, or the owner and the admins, are read again under
 * the lock of the community. On two connections to the database, as two requests at the same moment.
 */

/** The statement of an act that waits for the row of the community */
const RIGHT_LOCK = '/from "communities" .* for (no key )?update$/';

/**
 * A community with an owner, an admin, a group, a tag and a link, outside of the transaction of the test
 *
 * @param  Closure(Community, User, User): void  $test
 */
function rightRace(Closure $test): void
{
    withoutTestTransaction(function () use ($test): void {
        Mail::fake();
        $c = communityWithMembers();
        $community = $c['community'];
        entConfigure([$community->slug]);
        AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Course 2026']);
        MemberTag::factory()->create(['community_id' => $community->id, 'name' => 'Speaker']);
        InviteLink::factory()->create(['community_id' => $community->id, 'name' => 'Newsletter']);
        $test($community->fresh(), $c['owner'], $c['admin']);
    });
}

/**
 * What the act gives: `done`, or that the person may not
 */
function rightAnswer(Closure $act): string
{
    try {
        $act();
    } catch (AuthorizationException) {
        return 'may not';
    } catch (ModelNotFoundException) {
        return 'gone';
    } catch (TechnicalException $e) {
        // The end of the wait of `changesAtTheSameMoment`, which the deletion of a community puts in an error of its own
        throw $e->getPrevious() ?? $e;
    }

    return 'done';
}

/**
 * Everything that these acts can change
 *
 * @return array<string, mixed>
 */
function rightState(): array
{
    return [
        'community' => (array) DB::table('communities')->first(['indexing_enabled', 'moderator_permissions', 'landing_space_id']),
        'groups' => DB::table('access_groups')->orderBy('id')->get(['name', 'for_new_members'])->all(),
        'rules' => DB::table('access_group_rules')->count(),
        'tags' => DB::table('member_tags')->orderBy('id')->pluck('name')->all(),
        'links' => DB::table('invite_links')->orderBy('id')->pluck('name')->all(),
    ];
}

$acts = [
    'the search engines' => fn (User $person, Community $community) => app(UpdatesCommunityIndexing::class)->update($person, $community, ['indexing_enabled' => true]),
    'the rights of the moderators' => fn (User $person, Community $community) => app(UpdatesModeratorPermissions::class)->update($person, $community, ['manage_spaces' => true]),
    'the setting "New members"' => fn (User $person, Community $community) => app(UpdatesOnboarding::class)->update($person, $community, ['access_groups' => [AccessGroup::query()->sole()->cuid], 'landing_space' => null]),
    'a new invite link' => fn (User $person, Community $community) => app(CreatesInviteLinks::class)->create($person, $community, ['name' => 'Another one']),
    'a change of an invite link' => fn (User $person) => app(UpdatesInviteLinks::class)->update($person, InviteLink::query()->sole(), ['name' => 'Another name']),
    'the end of an invite link' => fn (User $person) => app(DeletesInviteLinks::class)->delete($person, InviteLink::query()->sole()),
    'a new member tag' => fn (User $person, Community $community) => app(CreatesMemberTags::class)->create($person, $community, ['name' => 'Another one']),
    'a change of a member tag' => fn (User $person) => app(UpdatesMemberTags::class)->update($person, MemberTag::query()->sole(), ['name' => 'Another name']),
    'the end of a member tag' => fn (User $person) => app(DeletesMemberTags::class)->delete($person, MemberTag::query()->sole()),
    'a new access group' => fn (User $person, Community $community) => app(CreatesAccessGroups::class)->create($person, $community, ['name' => 'Another one']),
    'a change of an access group' => fn (User $person) => app(UpdatesAccessGroups::class)->update($person, AccessGroup::query()->sole(), ['name' => 'Another name']),
    'the end of an access group' => fn (User $person) => app(DeletesAccessGroups::class)->delete($person, AccessGroup::query()->sole()),
    'the rules of an access group' => fn (User $person) => app(SetsAccessGroupRules::class)->set($person, AccessGroup::query()->sole(), ['entitlement_keys' => ['course-2026']]),
];

test('an act of an admin that waits for the change of their role has the right of the new role', function (Closure $act) {
    rightRace(function (Community $community, User $owner, User $admin) use ($act): void {
        $before = rightState();
        $answer = changesAtTheSameMoment(
            fn () => app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $admin->cuid, ['role' => 'member']),
            fn (): string => rightAnswer(fn () => $act(User::query()->findOrFail($admin->id), Community::query()->findOrFail($community->id))),
            RIGHT_LOCK,
        );
        expect($answer)->toBe('may not')->and(rightState())->toEqual($before);

        // The same act of the owner goes through, so it is the role that stopped it
        expect(rightAnswer(fn () => $act($owner->fresh(), Community::query()->findOrFail($community->id))))->toBe('done')->and(rightState())->not->toEqual($before);
    });
})->with(array_map(static fn (Closure $act): array => [$act], $acts));

test('an act of an admin who is removed at the same moment changes nothing', function (Closure $act) {
    rightRace(function (Community $community, User $owner, User $admin) use ($act): void {
        $before = rightState();
        $answer = changesAtTheSameMoment(
            fn () => app(RemovesCommunityMembers::class)->remove($owner->fresh(), $community->fresh(), $admin->cuid),
            fn (): string => rightAnswer(fn () => $act(User::query()->findOrFail($admin->id), Community::query()->findOrFail($community->id))),
            RIGHT_LOCK,
        );
        expect($answer)->toBe('may not')->and(rightState())->toEqual($before);
    });
})->with([
    'the rights of the moderators' => [$acts['the rights of the moderators']],
    'a new invite link' => [$acts['a new invite link']],
    'the end of an access group' => [$acts['the end of an access group']],
]);

test('two changes of the rights of the moderators at the same moment both stay', function () {
    rightRace(function (Community $community, User $owner, User $admin): void {
        $update = fn (User $person, array $rights) => app(UpdatesModeratorPermissions::class)->update(User::query()->findOrFail($person->id), Community::query()->findOrFail($community->id), $rights);
        changesAtTheSameMoment(fn () => $update($owner, ['manage_spaces' => true]), fn () => $update($admin, ['delete_content' => false]), RIGHT_LOCK);

        expect($community->fresh()->moderatorPermissions())->toMatchArray(['manage_spaces' => true, 'delete_content' => false]);
    });
});

/**
 * The owner gives the community to the admin
 */
function rightTransfer(User $owner, Community $community, User $admin): void
{
    app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']);
}

test('a community is deleted for its owner of now', function () {
    rightRace(function (Community $community, User $owner, User $admin): void {
        $answer = changesAtTheSameMoment(
            fn () => rightTransfer($owner, $community, $admin),
            fn (): string => rightAnswer(fn () => app(DeletesCommunities::class)->deleteWithName(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['name' => $community->name])),
            RIGHT_LOCK,
        );
        expect($answer)->toBe('may not')
            ->and($community->fresh()?->owner_id)->toBe($admin->id)
            ->and($community->users()->pluck('role', 'users.id')->all())->toHaveKey($owner->id)
            ->and(AccessGroup::query()->count())->toBe(1);

        // The new owner can
        expect(rightAnswer(fn () => app(DeletesCommunities::class)->deleteWithName($admin->fresh(), Community::query()->findOrFail($community->id), ['name' => $community->name])))->toBe('done')
            ->and(Community::query()->count())->toBe(0);
    });
});

test('a community that is deleted two times at the same moment is gone for the second one', function () {
    rightRace(function (Community $community, User $owner): void {
        $delete = fn (): string => rightAnswer(fn () => app(DeletesCommunities::class)->delete(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id)));

        // The second one read the community before the first one ended
        $old = [User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id)];
        expect(changesAtTheSameMoment($delete, fn (): string => rightAnswer(fn () => app(DeletesCommunities::class)->delete(...$old)), RIGHT_LOCK))->toBe('gone')
            ->and(Community::query()->count())->toBe(0);
    });
});

test('an account that is deleted while its community gets another owner leaves this community as it is', function () {
    rightRace(function (Community $community, User $owner, User $admin): void {
        $own = Community::factory()->create(['owner_id' => $owner->id, 'name' => 'The other one']);
        // The change of the owner alone: a whole transfer also writes the account that goes, and one of the two starts again then
        $change = function () use ($community, $owner, $admin): void {
            DB::table('community_members')->where('community_id', $community->id)->where('user_id', $admin->id)->delete();
            DB::table('communities')->where('id', $community->id)->where('owner_id', $owner->id)->update(['owner_id' => $admin->id]);
        };
        changesAtTheSameMoment($change, fn () => app(DeletesUsers::class)->delete(User::query()->findOrFail($owner->id)), RIGHT_LOCK);

        expect(User::query()->whereKey($owner->id)->exists())->toBeFalse()
            ->and($community->fresh()?->owner_id)->toBe($admin->id)
            ->and(Community::query()->whereKey($own->id)->exists())->toBeFalse();
    });
});

test('a person without the right gets their answer before anything else is read', function (Closure $act) {
    $c = communityWithMembers();
    entConfigure([$c['community']->slug]);
    AccessGroup::query()->create(['community_id' => $c['community']->id, 'name' => 'Course 2026']);
    MemberTag::factory()->create(['community_id' => $c['community']->id]);
    InviteLink::factory()->create(['community_id' => $c['community']->id]);
    $locks = 0;
    DB::listen(function ($query) use (&$locks): void {
        $locks += preg_match('/ for (no key )?update$/', strtolower($query->sql));
    });

    expect(rightAnswer(fn () => $act($c['moderator'], $c['community'])))->toBe('may not')->and($locks)->toBe(0);
})->with(array_map(static fn (Closure $act): array => [$act], [...$acts, 'the deletion' => fn (User $person, Community $community) => app(DeletesCommunities::class)->deleteWithName($person, $community, [])]));
