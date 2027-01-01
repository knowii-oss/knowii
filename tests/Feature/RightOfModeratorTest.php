<?php

use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Contracts\AccessGroups\ChangesAccessEnds;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Pages\SetsFreePreviews;
use App\Contracts\Pages\UpdatesPages;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\ReordersPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\SpaceGroups\CreatesSpaceGroups;
use App\Contracts\SpaceGroups\SetsSpaceGroupAccessGroups;
use App\Contracts\SpaceGroups\UpdatesSpaceGroups;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\BusinessException;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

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
    'the end of the space' => [fn (User $person) => app(DeletesSpaces::class)->delete($person, $course()), 'may not'],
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

test('what only the owner and the admins may send with an event is asked again under the lock', function (array $input, string $field) use ($times) {
    moderatorRace(function (Community $community, User $owner) use ($input, $field, $times): void {
        $space = Space::query()->where('type', KnowiiSpaceType::Events)->sole();
        $space->update(['visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
        $admin = $community->users()->where('role', 'admin')->firstOrFail();
        $member = $community->users()->where('role', 'member')->firstOrFail();
        $input = array_map(static fn (mixed $value): mixed => $value === 'the member' ? $member->cuid : $value, ['title' => 'Another one', ...$times, ...$input]);
        $create = function () use ($admin, $space, $input): array {
            try {
                app(CreatesEvents::class)->create(User::query()->findOrFail($admin->id), Space::query()->findOrFail($space->id), $input);
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            } catch (AuthorizationException) {
                return ['may not'];
            }

            return [];
        };
        $role = static fn (string $role) => app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $admin->cuid, ['role' => $role]);

        expect(changesAtTheSameMoment(static fn () => $role('member'), $create, MODERATOR_LOCK))->toBe([$field])->and(Event::query()->count())->toBe(1);
        // A plain event is for each member, so the field was refused and not the event
        $role('admin');
        expect($create())->toBe([])->and(Event::query()->count())->toBe(2);
    });
})->with([
    'another host' => [['host_cuid' => 'the member'], 'host_cuid'],
    'a start in the past' => [['starts_at' => '2026-01-05T10:00:00Z', 'ends_at' => '2026-01-05T11:00:00Z'], 'starts_at'],
    'the message to the members at once' => [['state' => 'published', 'notify_now' => true], 'may not'],
]);

test('a moderator who loses the right to delete at the same moment deletes nothing of another person', function (string $what, string $change) {
    moderatorRace(function (Community $community, User $owner, User $moderator) use ($what, $change): void {
        $community->update(['moderator_permissions' => ['manage_spaces' => true, 'manage_members' => true, 'delete_content' => true]]);
        $member = $community->users()->where('role', 'member')->firstOrFail();
        $talk = Space::factory()->create(['community_id' => $community->id, 'type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
        Post::factory()->inSpace($talk)->create(['author_id' => $member->id]);
        Event::query()->update(['host_id' => $what === 'an event without a host' ? null : $member->id, 'state' => KnowiiEventState::Cancelled]);
        $reason = ['ground' => KnowiiModerationGround::PolicySpam->value];
        $delete = function () use ($moderator, $what, $reason): string {
            $person = User::query()->findOrFail($moderator->id);
            try {
                match ($what) {
                    'an event' => app(DeletesEvents::class)->delete($person, Event::query()->sole(), $reason),
                    'an event without a host' => app(DeletesEvents::class)->delete($person, Event::query()->sole()),
                    'a post' => app(DeletesPosts::class)->delete($person, Post::query()->sole(), $reason),
                };
            } catch (AuthorizationException|BusinessException) {
                return 'may not';
            }

            return 'done';
        };
        $lose = fn () => $change === 'the role'
            ? app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $moderator->cuid, ['role' => 'member'])
            : app(UpdatesModeratorPermissions::class)->update($owner->fresh(), $community->fresh(), ['delete_content' => false]);

        expect(changesAtTheSameMoment($lose, $delete, MODERATOR_LOCK))->toBe('may not')
            ->and(Event::query()->count())->toBe(1)->and(Post::query()->count())->toBe(1);
    });
})->with(['an event', 'an event without a host', 'a post'])->with(['the role', 'the right of the moderators']);

test('a copy of an event runs again after a deadlock, and there is one copy', function () {
    moderatorRace(function (Community $community, User $owner): void {
        $ended = deadlockOnce('insert into "events"');
        app(DuplicatesEvents::class)->duplicate($owner, Event::query()->sole());
        expect(count($ended))->toBe(1)->and(Event::query()->count())->toBe(2);
    });
});

test('a start in the past and a message at once are asked again when an event changes or is copied', function (string $what) {
    moderatorRace(function (Community $community, User $owner) use ($what): void {
        $admin = $community->users()->where('role', 'admin')->firstOrFail();
        $space = Space::query()->where('type', KnowiiSpaceType::Events)->sole();
        $space->update(['visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
        // The host may change the event with each role
        $event = Event::query()->sole();
        $event->update(['host_id' => $admin->id, 'state' => $what === 'the start' ? KnowiiEventState::Published : KnowiiEventState::Draft]);
        if ($what === 'the copy') {
            // A copy is a week later, and that is still over
            $event->update(['starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addHour()]);
        }
        $before = $event->fresh()->getAttributes();
        $change = static function () use ($admin, $what): array {
            $person = User::query()->findOrFail($admin->id);
            try {
                match ($what) {
                    'the start' => app(UpdatesEvents::class)->update($person, Event::query()->sole(), ['starts_at' => '2026-01-05T10:00:00Z', 'ends_at' => '2026-01-05T11:00:00Z', 'time_zone' => 'UTC']),
                    'the copy' => app(DuplicatesEvents::class)->duplicate($person, Event::query()->sole()),
                    'the message' => app(SetsEventStates::class)->setState($person, Event::query()->sole(), ['state' => 'published', 'notify_now' => true]),
                };
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            } catch (AuthorizationException) {
                return ['may not'];
            }

            return [];
        };
        $lose = static fn () => app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $admin->cuid, ['role' => 'member']);

        expect(changesAtTheSameMoment($lose, $change, MODERATOR_LOCK))->toBe($what === 'the message' ? ['may not'] : ['starts_at'])
            ->and(Event::query()->sole()->getAttributes())->toBe($before);
    });
})->with(['the start', 'the message', 'the copy']);

test('an invitation waits for a change of the role, also without plans', function () {
    moderatorRace(function (Community $community, User $owner, User $moderator): void {
        $invite = static function () use ($moderator, $community): string {
            try {
                app(InvitesCommunityMembers::class)->invite(User::query()->findOrFail($moderator->id), Community::query()->findOrFail($community->id), ['email' => 'new@example.org', 'role' => 'member']);
            } catch (AuthorizationException) {
                return 'may not';
            }

            return 'done';
        };
        $lose = static fn () => app(UpdatesCommunityMemberRoles::class)->update($owner->fresh(), $community->fresh(), $moderator->cuid, ['role' => 'member']);

        expect(changesAtTheSameMoment($lose, $invite, MODERATOR_LOCK))->toBe('may not')->and($community->communityInvitations()->count())->toBe(0);
    });
});

test('an event is for the people who write in its space of now', function () use ($times) {
    moderatorRace(function (Community $community, User $owner) use ($times): void {
        $space = Space::query()->where('type', KnowiiSpaceType::Events)->sole();
        $space->update(['visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
        $member = $community->users()->where('role', 'member')->firstOrFail();
        $create = static fn (User $person) => app(CreatesEvents::class)->create($person, Space::query()->findOrFail($space->id), ['title' => 'Another one', ...$times]);
        $answer = changesAtTheSameMoment(
            static fn () => app(UpdatesSpaces::class)->update($owner->fresh(), $space->fresh(), ['posting_policy' => 'moderators']),
            static fn (): string => moderatorAnswer($create, $member, $community),
            MODERATOR_LOCK,
        );

        expect($answer)->toBe('may not')->and(Event::query()->count())->toBe(1);
    });
});

test('an event is for its host of now', function () {
    moderatorRace(function (Community $community, User $owner, User $moderator): void {
        $admin = $community->users()->where('role', 'admin')->firstOrFail();
        $change = static fn (User $person) => app(UpdatesEvents::class)->update($person, Event::query()->sole(), ['title' => 'Another title']);
        $answer = changesAtTheSameMoment(
            static fn () => app(UpdatesEvents::class)->update($owner->fresh(), Event::query()->sole(), ['host_cuid' => $admin->cuid]),
            static fn (): string => moderatorAnswer($change, $moderator, $community),
            '/from "events" .* for update$/',
        );

        expect($answer)->toBe('may not')->and(Event::query()->sole()->only(['title', 'host_id']))->toBe(['title' => 'First event', 'host_id' => $admin->id]);
    });
});
