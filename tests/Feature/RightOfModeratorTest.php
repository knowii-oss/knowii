<?php

use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Contracts\AccessGroups\ChangesAccessEnds;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Pages\SetsFreePreviews;
use App\Contracts\Pages\UpdatesPages;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\ReordersPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\SpaceGroups\CreatesSpaceGroups;
use App\Contracts\SpaceGroups\SetsSpaceGroupAccessGroups;
use App\Contracts\SpaceGroups\UpdatesSpaceGroups;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * What a moderator does in a community has the right of now (App\Support\RightOfNow): a right that the owner takes away at the same moment
 * is gone for the act that comes after it. On two connections to the database, as two requests at the same moment. One act or two for each
 * kind of thing: tests/Unit/RightOfNowTest.php finds an action that does not ask again
 */

/** The statement of an act that waits for the row of the community */
const MODERATOR_LOCK = '/from "communities" .* for (share|(no key )?update)$/';

/**
 * A community whose moderator manages the spaces and the members, and is in the group "Team". It has a course and an events space for this
 * group, where the moderators write. Outside of the transaction of the test
 *
 * @param  Closure(Community, User, User): void  $test  Gets the community, its owner and the moderator
 */
function moderatorRace(Closure $test): void
{
    withoutTestTransaction(function () use ($test): void {
        Mail::fake();
        $c = communityWithMembers();
        $community = $c['community'];
        $community->update(['moderator_permissions' => ['manage_spaces' => true, 'manage_members' => true]]);
        $team = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Team']);
        inGroup($team, $c['moderator']);
        inGroup($team, $c['member']);
        $group = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Learn']);
        foreach ([KnowiiSpaceType::Course, KnowiiSpaceType::Events] as $type) {
            $space = Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Groups, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
            $space->accessGroups()->attach($team);
        }
        Page::factory()->inSpace(Space::query()->where('type', KnowiiSpaceType::Course)->sole())->create(['title' => 'First lesson']);
        Event::factory()->inSpace(Space::query()->where('type', KnowiiSpaceType::Events)->sole())->hostedBy($c['moderator'])->create(['title' => 'First event']);
        Program::factory()->create(['community_id' => $community->id, 'title' => 'First program']);
        $test($community->fresh(), $c['owner'], $c['moderator']);
    });
}

/**
 * Everything that these acts can change
 *
 * @return array<string, mixed>
 */
function moderatorState(): array
{
    return [
        'groups' => DB::table('space_groups')->orderBy('id')->pluck('name')->all(),
        'spaces' => DB::table('spaces')->orderBy('id')->get(['name', 'show_locked'])->all(),
        'readers' => DB::table('access_group_space_group')->count(),
        'pages' => DB::table('pages')->orderBy('id')->get(['title', 'free_preview'])->all(),
        'materials' => DB::table('course_materials')->count(),
        'quizzes' => DB::table('quizzes')->count(),
        'programs' => DB::table('programs')->orderBy('id')->get(['title', 'state'])->all(),
        'events' => DB::table('events')->orderBy('id')->get(['title', 'state'])->all(),
        'members' => DB::table('access_group_grants')->orderBy('id')->get(['user_id', 'ends_at'])->all(),
    ];
}

/**
 * What the act gives: `done`, or that the person may not
 */
function moderatorAnswer(Closure $act, User $person, Community $community): string
{
    try {
        // Each person and each thing is read again: a model stays on its connection, and a request reads its own
        $act(User::query()->findOrFail($person->id), Community::query()->findOrFail($community->id));
    } catch (AuthorizationException) {
        return 'may not';
    } catch (ModelNotFoundException) {
        return 'gone';
    }

    return 'done';
}

$course = static fn (): Space => Space::query()->where('type', KnowiiSpaceType::Course)->sole();
$lesson = static fn (): Page => Page::query()->with('space.community')->sole();
$question = ['kind' => 'single', 'prompt' => 'Ready?', 'choices' => [['label' => 'Yes', 'correct' => true], ['label' => 'No', 'correct' => false]]];
$times = ['starts_at' => now()->addWeek()->toIso8601String(), 'ends_at' => now()->addWeek()->addHour()->toIso8601String(), 'time_zone' => 'UTC'];

$acts = [
    'a new group of spaces' => fn (User $person, Community $community) => app(CreatesSpaceGroups::class)->create($person, $community, ['name' => 'Another one']),
    'the readers of a group of spaces' => fn (User $person) => app(SetsSpaceGroupAccessGroups::class)->set($person, SpaceGroup::query()->sole(), ['access_groups' => [AccessGroup::query()->sole()->cuid]]),
    'a new space' => fn (User $person, Community $community) => app(CreatesSpaces::class)->create($person, $community, ['name' => 'Another one', 'type' => 'discussion', 'visibility' => 'members', 'posting_policy' => 'members']),
    'a change of a space' => fn (User $person) => app(UpdatesSpaces::class)->update($person, $course(), ['name' => 'Another name']),
    'the lock screen of a space' => fn (User $person) => app(UpdatesSpaceLockScreens::class)->update($person, $course(), ['show_locked' => true]),
    'a change of a page' => fn (User $person) => app(UpdatesPages::class)->update($person, $lesson(), ['title' => 'Another title']),
    'a free preview' => fn (User $person) => app(SetsFreePreviews::class)->set($person, $lesson(), true),
    'a new material' => fn (User $person) => app(CreatesCourseMaterials::class)->create($person, $course(), ['kind' => 'link', 'title' => 'The slides', 'url' => 'https://example.com']),
    'a quiz' => fn (User $person) => app(SavesQuizzes::class)->save($person, $lesson(), ['questions' => [$question]]),
    'a new program' => fn (User $person, Community $community) => app(CreatesPrograms::class)->create($person, $community, ['title' => 'Another one']),
    'a change of a program' => fn (User $person) => app(UpdatesPrograms::class)->update($person, Program::query()->sole(), ['title' => 'Another title']),
    'the end of a program' => fn (User $person) => app(DeletesPrograms::class)->delete($person, Program::query()->sole()),
    'a new event' => fn (User $person) => app(CreatesEvents::class)->create($person, Space::query()->where('type', KnowiiSpaceType::Events)->sole(), ['title' => 'Another one', ...$times]),
    'a copy of an event' => fn (User $person) => app(DuplicatesEvents::class)->duplicate($person, Event::query()->sole()),
    'a person in an access group' => fn (User $person, Community $community) => app(AddsAccessGroupMembers::class)->add($person, AccessGroup::query()->sole(), ['member' => $community->users()->where('role', 'admin')->firstOrFail()->cuid]),
    'the end of an access' => fn (User $person) => app(ChangesAccessEnds::class)->change($person, AccessGroupGrant::query()->where('user_id', '!=', $person->id)->sole(), ['ends_at' => now()->addMonth()->toIso8601String()]),
];

test('an act of a moderator who becomes a member at the same moment changes nothing', function (Closure $act) {
    moderatorRace(function (Community $community, User $owner, User $moderator) use ($act): void {
        $before = moderatorState();
        $answer = changesAtTheSameMoment(
            fn () => app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $moderator->cuid, ['role' => 'member']),
            fn (): string => moderatorAnswer($act, $moderator, $community),
            MODERATOR_LOCK,
        );
        expect($answer)->toBe('may not')->and(moderatorState())->toEqual($before);

        // The same act goes through with the role, so it is the role that stopped it
        app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $moderator->cuid, ['role' => 'moderator']);
        expect(moderatorAnswer($act, $moderator, $community))->toBe('done')->and(moderatorState())->not->toEqual($before);
    });
})->with(array_map(static fn (Closure $act): array => [$act], $acts));

test('an act on an event of a host who leaves the community at the same moment changes nothing', function (Closure $act) {
    moderatorRace(function (Community $community, User $owner, User $moderator) use ($act): void {
        $before = moderatorState()['events'];
        $answer = changesAtTheSameMoment(
            fn () => app(RemovesCommunityMembers::class)->remove($owner->fresh(), $community->fresh(), $moderator->cuid),
            fn (): string => moderatorAnswer($act, $moderator, $community),
            MODERATOR_LOCK,
        );
        // A person who does not see the event any more learns nothing of it
        expect($answer)->toBeIn(['may not', 'gone'])->and(moderatorState()['events'])->toEqual($before);

        expect(moderatorAnswer($act, $owner, $community))->toBe('done')->and(moderatorState()['events'])->not->toEqual($before);
    });
})->with([
    'its title' => [fn (User $person) => app(UpdatesEvents::class)->update($person, Event::query()->sole(), ['title' => 'Another title'])],
    'its state' => [fn (User $person) => app(SetsEventStates::class)->setState($person, Event::query()->sole(), ['state' => KnowiiEventState::Cancelled->value])],
]);

test('a right of the moderators that the owner takes away at the same moment is gone for all of them', function (Closure $act, string $right) {
    moderatorRace(function (Community $community, User $owner, User $moderator) use ($act, $right): void {
        $before = moderatorState();
        $answer = changesAtTheSameMoment(
            fn () => app(UpdatesModeratorPermissions::class)->update($owner->fresh(), $community->fresh(), [$right => false]),
            fn (): string => moderatorAnswer($act, $moderator, $community),
            MODERATOR_LOCK,
        );
        expect($answer)->toBe('may not')->and(moderatorState())->toEqual($before);
    });
})->with([
    'a new space' => [$acts['a new space'], 'manage_spaces'],
    'the order of the programs' => [fn (User $person, Community $community) => app(ReordersPrograms::class)->reorder($person, $community, ['programs' => [Program::query()->sole()->cuid]]), 'manage_spaces'],
    'a person in an access group' => [$acts['a person in an access group'], 'manage_members'],
]);

test('an act in a space that the moderator cannot read any more changes nothing', function (Closure $act, string $answer) {
    moderatorRace(function (Community $community, User $owner, User $moderator) use ($act, $answer): void {
        $change = fn () => app(RemovesAccessGroupMembers::class)->remove($owner->fresh(), AccessGroup::query()->sole(), $moderator->cuid);
        $given = changesAtTheSameMoment($change, fn (): string => moderatorAnswer($act, $moderator, $community), MODERATOR_LOCK);
        $state = moderatorState();
        expect($given)->toBe($answer)->and($state['spaces'][0]->name)->not->toBe('Another name')
            ->and($state['pages'][0])->toEqual((object) ['title' => 'First lesson', 'free_preview' => false])
            ->and($state['groups'])->toBe(['Learn'])->and($state['readers'])->toBe(0);
    });
})->with([
    'a change of the space' => [$acts['a change of a space'], 'may not'],
    'a change of a page' => [$acts['a change of a page'], 'may not'],
    // As a page that is deleted
    'a free preview' => [$acts['a free preview'], 'gone'],
    'the readers of its group' => [$acts['the readers of a group of spaces'], 'may not'],
    'the name of its group' => [fn (User $person) => app(UpdatesSpaceGroups::class)->update($person, SpaceGroup::query()->sole(), ['name' => 'Another name']), 'may not'],
]);

test('an email address is for the owner and the admins of now', function () {
    moderatorRace(function (Community $community, User $owner): void {
        $admin = $community->users()->where('role', 'admin')->firstOrFail();
        $before = moderatorState();
        $answer = changesAtTheSameMoment(
            fn () => app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $admin->cuid, ['role' => 'moderator']),
            fn (): string => moderatorAnswer(fn (User $person) => app(AddsAccessGroupMembers::class)->add($person, AccessGroup::query()->sole(), ['email' => $person->email]), $admin, $community),
            MODERATOR_LOCK,
        );
        expect($answer)->toBe('may not')->and(moderatorState())->toEqual($before);
    });
});
