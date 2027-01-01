<?php

use App\Contracts\Cohorts\ClosesCohorts;
use App\Contracts\Cohorts\CreatesCohorts;
use App\Contracts\Cohorts\OpensCohorts;
use App\Contracts\Cohorts\UpdatesCohorts;
use App\Contracts\Communities\CreatesCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\CreatesProgramsFromCourses;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Contracts\Rooms\RecordsRooms;
use App\Contracts\Rooms\RunsRooms;
use App\Contracts\Spaces\CreatesSpaces;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\PlanRefusalException;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\Event;
use App\Models\InvitationImport;
use App\Models\InvitationImportRow;
use App\Models\InviteLink;
use App\Models\OwnershipOffer;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\User;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomPlaces;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * The ways that make something which a plan gives or counts (#1910, ADR 0090): each one takes the gate of the plan inside its own
 * transaction, before its first row, and on a small plan the gate refuses it. This test runs the acts of its list and finds no new one:
 * PlanGateFilesTest reads the code and finds a new write, and the person who adds it writes the act here. Acorn has no feature, and
 * Forest has them all.
 */

// The writes that a gate comes before
const GATED_WRITE = '/^(insert into "?(programs|cohorts|program_steps|community_members|community_invitations|spaces|events|room_sessions|recordings|communities)\b"?|update "programs" set .*"state"|update "cohorts" set .*"(state|ends_on)"|update "community_members" set .*"role"|update "communities" set .*"(visibility|join_policy)"|update "events" set .*"(has_room|state|starts_at)")/';

// PlanGate::lockForPlan() with plans: the whole row, with a lock that waits for the end of a plan
const GATE_OF_THE_PLAN = '/^select \* from "communities" where .* for (update|no key update)$/';

const GATED_ACTS = [
    'a new program', 'a new program with a path', 'a program from a course', 'a publication', 'a publication of a program that was a draft again', 'a publication of an archived program', 'one more step', 'one more step, with the words',
    'a cohort of a program', 'a cohort of a program that opens', 'a cohort of a program that is over and gets a later last day', 'a cohort of a program that is open and gets a later last day', 'a cohort of a program that is open and gets an earlier last day', 'a cohort of a program that closes',
    'a program goes back to draft', 'a program goes to the archive', 'a transfer', 'a transfer to a member', 'a copy of an event',
    'a space', 'a private community', 'a new community by invitation', 'a new community that is open', 'a personal community', 'a community that becomes private', 'a community that becomes by invitation', 'a private community that stays private', 'a community that stays by invitation', 'a private community that becomes public', 'a community that opens', 'a person who joins', 'a person who accepts an invitation', 'a person who joins through a link',
    'a member who becomes a moderator', 'a moderator who becomes an admin', 'a moderator who becomes a member', 'an invitation with a role', 'an invitation for a member', 'a person who accepts an invitation with a role', 'a file of invitations that is sent', 'an event in a live room', 'an event that gets a room', 'a draft event that is published', 'an event that is over and gets a new day', 'an event that gets a new time', 'a cancelled event that comes back', 'a live room that opens', 'a recording that starts',
];

beforeEach(function () {
    Mail::fake();
    roomsSetUp($this);
    $this->community = $this->c['community'];
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->course = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->lesson = Page::factory()->inSpace($this->course)->create();
    $this->program = Program::factory()->create(['community_id' => $this->community->id, 'outcome' => 'Ten notes']);
    $cohorts = fn () => Cohort::factory()->hostedBy($this->c['owner'])->state(['community_id' => $this->community->id]);
    $this->cohorts = ['draft' => $cohorts()->create(), 'open' => $cohorts()->open()->create(), 'over' => $cohorts()->closed()->ended()->create()];
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->step = ProgramStep::factory()->inStage($this->stage)->create();
    $this->invitation = $this->community->communityInvitations()->create(['email' => $this->c['outsider']->email, 'role' => KnowiiCommunityMemberRole::Member]);
    $this->link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $this->import = InvitationImport::factory()->create(['community_id' => $this->community->id, 'user_id' => $this->c['owner']->id]);
    InvitationImportRow::factory()->create(['invitation_import_id' => $this->import->id, 'email' => 'row@example.com']);
    InvitationImportRow::factory()->create(['invitation_import_id' => $this->import->id, 'row_number' => 9, 'email' => 'moderator@example.com', 'role' => 'moderator']);
    $this->withoutRoom = Event::factory()->inSpace($this->space)->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $this->draftWithRoom = Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['state' => KnowiiEventState::Draft, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $this->cancelled = Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['state' => KnowiiEventState::Cancelled, 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour()]);
    $this->over = Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour()]);
    // A session that is open, with its host in it, beside the event of the other acts
    config()->set('rooms.max_sessions', 2);
    recorderConfigured($this->media);
    $this->running = Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now(), 'ends_at' => now()->addHour()]);
    $session = RoomSession::factory()->create(['event_id' => $this->running->id]);
    $this->media->makeRoom($session->room_name, 12);
    $this->media->join($this->media->signPlace(new MediaPlace($session->room_name, $this->c['host']->cuid, RoomPlaces::SOURCES)));
    plansConfigured();
    // The small plan gives less than the community has
    config()->set(['plans.plans.0.limits.spaces' => 1, 'plans.plans.0.limits.members' => 1, 'plans.plans.0.limits.team' => 1]);
});

/**
 * Each act: `asks` the plan, `asks the first plan` (a new community has no row to lock, and starts on the first plan of the file), `goes on`
 * (it asks, and does less on a small plan: a person joins as a member, the owner before becomes one, and a file refuses its rows with a role), or why it never asks
 *
 * @return array<string, array{string, Closure(): mixed}>
 */
function gatedActs(): array
{
    $c = test()->c;
    $owner = fn (): User => User::query()->findOrFail($c['owner']->id);
    // The owner asked before, and agreed to become a member
    $yes = static function (User $member) use ($c): Community {
        OwnershipOffer::query()->create(['community_id' => $c['community']->id, 'owner_id' => $c['owner']->id, 'user_id' => $member->id, 'accept_member_role' => true, 'ends_at' => now()->addDay()]);

        return app(TransfersCommunityOwnership::class)->accept(User::query()->findOrFail($member->id), Community::query()->findOrFail($c['community']->id), questionOf($c['community']));
    };
    $community = fn (): Community => Community::query()->findOrFail($c['community']->id);
    // The community as it was before the act
    $with = function (array $values) use ($community): Community {
        DB::table('communities')->where('id', $community()->id)->update($values);

        return $community();
    };
    $program = fn (): Program => Program::query()->findOrFail(test()->program->id);
    $event = fn (): Event => Event::query()->findOrFail(test()->event->id);
    $oneMore = [['cuid' => test()->stage->cuid, 'steps' => [['cuid' => test()->step->cuid], ['target' => ['type' => 'page', 'cuid' => test()->lesson->cuid]]]]];
    $published = function () use ($program): Program {
        $program()->update(['state' => 'published', 'published_at' => now()]);

        return $program();
    };
    $cohort = fn (string $which): Cohort => Cohort::query()->findOrFail(test()->cohorts[$which]->id);
    // The open cohort ends in 30 days
    [$later, $earlier] = [['ends_on' => now()->addDays(40)->toDateString()], ['ends_on' => now()->addDays(20)->toDateString()]];
    // The number of the members answers first
    $roomForMembers = static fn () => config('plans') === null || config()->set('plans.plans.0.limits.members', 100);
    $meeting = ['title' => 'Office hour', 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(3)->addHour()->toIso8601String(), 'time_zone' => 'UTC', 'state' => 'published'];

    $newTime = ['starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(3)->addHour()->toIso8601String(), 'time_zone' => 'UTC'];

    return [
        'a new program' => ['asks', fn () => app(CreatesPrograms::class)->create($owner(), $community(), ['title' => 'A new one'])],
        'a new program with a path' => ['asks', fn () => app(CreatesPrograms::class)->create($owner(), $community(), ['title' => 'A new one', 'stages' => [['steps' => [$oneMore[0]['steps'][1]]]]])],
        'a program from a course' => ['asks', fn () => app(CreatesProgramsFromCourses::class)->create($owner(), $community(), test()->course->cuid)],
        'a publication' => ['asks', fn () => app(PublishesPrograms::class)->publish($owner(), $program())],
        'a publication of a program that was a draft again' => ['asks', fn () => app(PublishesPrograms::class)->publish($owner(), app(UnpublishesPrograms::class)->unpublish($owner(), $published()))],
        'a publication of an archived program' => ['asks', fn () => app(PublishesPrograms::class)->publish($owner(), app(ArchivesPrograms::class)->archive($owner(), $published()))],
        'one more step' => ['asks', fn () => app(SavesProgramPaths::class)->save($owner(), $program(), ['stages' => $oneMore])],
        'one more step, with the words' => ['asks', fn () => app(UpdatesPrograms::class)->update($owner(), $program(), ['title' => 'Another title', 'stages' => $oneMore])],
        'a cohort of a program' => ['asks', fn () => app(CreatesCohorts::class)->create($owner(), $published(), ['title' => 'Spring', 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-11'])],
        'a cohort of a program that opens' => ['asks', fn () => app(OpensCohorts::class)->open($owner(), $cohort('draft'))],
        'a cohort of a program that is over and gets a later last day' => ['asks', fn () => app(UpdatesCohorts::class)->update($owner(), $cohort('over'), $later)],
        'a cohort of a program that is open and gets a later last day' => ['asks', fn () => app(UpdatesCohorts::class)->update($owner(), $cohort('open'), $later)],
        'a cohort of a program that is open and gets an earlier last day' => ['never: it goes on to its end', fn () => app(UpdatesCohorts::class)->update($owner(), $cohort('open'), $earlier)],
        'a cohort of a program that closes' => ['never: the way out', fn () => app(ClosesCohorts::class)->close($owner(), $cohort('open'))],

        'a program goes back to draft' => ['never: the way out', fn () => app(UnpublishesPrograms::class)->unpublish($owner(), $published())],
        'a program goes to the archive' => ['never: the way out', fn () => app(ArchivesPrograms::class)->archive($owner(), $published())],
        'a transfer' => ['never: the owner and an admin change places', fn () => $yes($c['admin'])],
        'a transfer to a member' => ['goes on', fn () => $yes($c['member'])],
        'a copy of an event' => ['never: the copy is a draft, and its publication asks', fn () => app(DuplicatesEvents::class)->duplicate($owner(), $event())],

        'a space' => ['asks', fn () => app(CreatesSpaces::class)->create($owner(), $community(), ['name' => 'One more', 'type' => 'discussion', 'visibility' => 'members', 'posting_policy' => 'members', 'space_group_cuid' => test()->group->cuid])],
        'a private community' => ['asks the first plan', fn () => app(CreatesCommunities::class)->create($owner(), ['name' => 'Night Readers', 'visibility' => 'private'])],
        'a new community by invitation' => ['asks the first plan', fn () => app(CreatesCommunities::class)->create($owner(), ['name' => 'Night Readers', 'visibility' => 'public'])],
        'a new community that is open' => ['never: every plan has it', fn () => app(CreatesCommunities::class)->create($owner(), ['name' => 'Night Readers', 'visibility' => 'public', 'join_policy' => 'open'])],
        'a personal community' => ['never: it is for one person', fn () => app(CreatesCommunities::class)->create($owner(), ['name' => 'My notes', 'visibility' => 'personal'])],
        'a community that becomes private' => ['asks', fn () => app(UpdatesCommunities::class)->update($owner(), $community(), ['visibility' => 'private'])],
        'a community that becomes by invitation' => ['asks', fn () => app(UpdatesCommunityJoinPolicy::class)->update($owner(), $community(), ['join_policy' => 'invitation'])],
        'a private community that stays private' => ['never: it keeps what it has', fn () => app(UpdatesCommunities::class)->update($owner(), $with(['visibility' => 'private']), ['name' => 'Quiet Readers', 'visibility' => 'private'])],
        'a community that stays by invitation' => ['never: it keeps what it has', fn () => app(UpdatesCommunityJoinPolicy::class)->update($owner(), $with(['join_policy' => 'invitation']), ['join_policy' => 'invitation'])],
        'a private community that becomes public' => ['never: the way out', fn () => app(UpdatesCommunities::class)->update($owner(), $with(['visibility' => 'private']), ['visibility' => 'public'])],
        'a community that opens' => ['never: the way out', fn () => app(UpdatesCommunityJoinPolicy::class)->update($owner(), $with(['join_policy' => 'invitation']), ['join_policy' => 'open'])],
        'a person who joins' => ['asks', fn () => app(JoinsCommunities::class)->join($c['outsider']->fresh(), $community())],
        'a person who accepts an invitation' => ['asks', fn () => app(AcceptsCommunityInvitations::class)->accept($c['outsider']->fresh(), test()->invitation->fresh())],
        'a person who joins through a link' => ['asks', fn () => app(JoinsCommunitiesThroughInviteLinks::class)->join($c['outsider']->fresh(), test()->link->token)],
        'a member who becomes a moderator' => ['asks', fn () => app(UpdatesCommunityMemberRoles::class)->update($owner(), $community(), $c['member']->cuid, ['role' => 'moderator'])],
        'a moderator who becomes an admin' => ['never: one person of the team before and after', fn () => app(UpdatesCommunityMemberRoles::class)->update($owner(), $community(), $c['moderator']->cuid, ['role' => 'admin'])],
        'a moderator who becomes a member' => ['never: the way out', fn () => app(UpdatesCommunityMemberRoles::class)->update($owner(), $community(), $c['moderator']->cuid, ['role' => 'member'])],
        'an invitation with a role' => ['asks', fn () => app(InvitesCommunityMembers::class)->invite($owner(), $community(), ['email' => 'new@example.com', 'role' => 'moderator'])],
        'an invitation for a member' => ['never: the join asks', fn () => app(InvitesCommunityMembers::class)->invite($owner(), $community(), ['email' => 'new@example.com', 'role' => 'member'])],
        'a person who accepts an invitation with a role' => ['goes on', function () use ($c, $roomForMembers): mixed {
            $roomForMembers();
            test()->invitation->update(['role' => 'moderator']);

            return app(AcceptsCommunityInvitations::class)->accept($c['outsider']->fresh(), test()->invitation->fresh());
        }],
        'a file of invitations that is sent' => ['goes on', fn () => app(ConfirmsInvitationImports::class)->confirm($owner(), test()->import->fresh())],
        'an event in a live room' => ['asks', fn () => app(CreatesEvents::class)->create($owner(), test()->space, [...$meeting, 'has_room' => true])],
        'an event that gets a room' => ['asks', fn () => app(UpdatesEvents::class)->update($owner(), test()->withoutRoom->fresh(), ['has_room' => true])],
        'a draft event that is published' => ['asks', fn () => app(SetsEventStates::class)->setState($owner(), test()->draftWithRoom->fresh(), ['state' => 'published'])],
        'an event that is over and gets a new day' => ['asks', fn () => app(UpdatesEvents::class)->update($owner(), test()->over->fresh(), $newTime)],
        'an event that gets a new time' => ['never: it is still to come, and has its place in the calendar of the rooms', fn () => app(UpdatesEvents::class)->update($owner(), $event(), $newTime)],
        'a cancelled event that comes back' => ['asks', fn () => app(SetsEventStates::class)->setState($owner(), test()->cancelled->fresh(), ['state' => 'published'])],
        'a live room that opens' => ['asks', fn () => app(RunsRooms::class)->open($c['host']->fresh(), $event())],
        'a recording that starts' => ['asks', fn () => app(RecordsRooms::class)->start($c['host']->fresh(), test()->running->fresh())],
    ];
}

/**
 * The gate and the writes of an act, in their order. A gate outside of a transaction of the act itself is another word: its lock ends at
 * once, and only the transaction of this test would hold it
 *
 * @param  list<string>  $strengths  Gets the lock of each gate
 * @param  list<string>  $steps  Gets the same, also when the act is refused
 * @return list<string>
 */
function gateAndWrites(Closure $act, array &$strengths = [], array &$steps = []): array
{
    $isOn = true;
    $ofTheTest = DB::transactionLevel() + 1;
    DB::listen(function (QueryExecuted $query) use (&$steps, &$isOn, &$strengths, $ofTheTest): void {
        $sql = strtolower($query->sql);
        if ($isOn && preg_match(GATE_OF_THE_PLAN, $sql, $match) === 1) {
            $steps[] = DB::transactionLevel() > $ofTheTest ? 'gate' : 'gate without a transaction';
            $strengths[] = $match[1];
        } elseif ($isOn && preg_match(GATED_WRITE, $sql, $match) === 1) {
            $steps[] = $match[1];
        }
    });
    // The transaction of the act ends, and its locks with it. A savepoint inside it is not in the list
    app('events')->listen(TransactionCommitted::class, function () use (&$steps, &$isOn, $ofTheTest): void {
        if ($isOn && DB::transactionLevel() <= $ofTheTest) {
            $steps[] = 'end';
        }
    });
    DB::beginTransaction();
    try {
        $act();
    } finally {
        $isOn = false;
        DB::rollBack();
    }

    return $steps;
}

test('each act that a plan gives takes the gate before its first row, and a small plan refuses it', function (string $name) {
    [$what, $act] = gatedActs()[$name];
    $isNew = $what === 'asks the first plan';

    DB::table('communities')->update(['plan_key' => 'forest']);
    config()->set('plans.plans.0.private', $isNew);
    $steps = gateAndWrites($act);
    // The act does what its name says, or this test sees nothing
    expect(array_diff($steps, ['gate', 'end']))->not->toBe([]);
    if ($what === 'asks' || $what === 'goes on') {
        $first = array_search('gate', $steps, true);
        // What an act does before its own gate is another act: the way back to draft in the test
        $before = $first === false ? $steps : array_slice($steps, 0, $first);
        // The lock holds until the write: no transaction ends between the two
        $after = array_values(array_diff(array_slice($steps, (int) $first + 1), ['gate']));
        expect($first)->not->toBeFalse()->and(array_filter($before, static fn (string $write): bool => $write !== 'end' && ! str_starts_with($write, 'update "programs"')))->toBe([])
            ->and($after)->not->toBe([])->and($after[0])->not->toBe('end');
    }

    DB::table('communities')->update(['plan_key' => 'acorn']);
    config()->set('plans.plans.0.private', false);
    $isRefused = false;
    [$strengths, $refused] = [[], []];
    try {
        gateAndWrites($act, $strengths, $refused);
    } catch (PlanRefusalException) {
        $isRefused = true;
        // It asked before it wrote something: the last step is the gate, or there is none for a new community. A join ends its transaction
        // with the refusal, so the message to the managers stays
        $last = in_array($name, ['a person who joins', 'a person who accepts an invitation', 'a person who joins through a link'], true) ? ['gate', 'end'] : ['gate'];
        expect($isNew ? $refused : array_slice($refused, -count($last)))->toBe($isNew ? [] : $last, $name);
    } catch (Throwable) {
        // Another rule stops it
    }
    expect($isRefused)->toBe($isNew || $what === 'asks', "{$name}: {$what}");
})->with(GATED_ACTS);

test('without plans, no act waits for the end of a plan', function (array $setting) {
    config()->set($setting);
    foreach (gatedActs() as $name => [, $act]) {
        $strengths = [];
        gateAndWrites($act, $strengths);
        // A person who joins by themselves must not pass a removal or a change of who can join: the full lock, as before the plans. The act
        // that makes or archives a program has it for another reason
        str_contains($name, 'program') || expect(in_array('update', $strengths, true))->toBe($name === 'a person who joins', $name);
        // These change the row of the community, so they always held it. A new space counts the spaces of the community, and a change of a
        // role has the rights of now. A file held this lock before the plans. An accepted invitation and an invite link wait for a removal of the person
        expect(in_array('no key update', $strengths, true))->toBe(in_array($name, ['a transfer', 'a transfer to a member', 'a space', 'a person who accepts an invitation', 'a person who accepts an invitation with a role', 'a person who joins through a link', 'a member who becomes a moderator', 'a moderator who becomes an admin', 'a moderator who becomes a member', 'a file of invitations that is sent', 'a community that becomes private', 'a community that becomes by invitation',
            'a private community that stays private', 'a community that stays by invitation', 'a private community that becomes public', 'a community that opens'], true), $name);
    }
})->with(['no file' => [['plans' => null]], 'a file, and the plans switched off' => [['features.off' => ['plans']]]]);

test('each act of the walk has a name in the list', function () {
    expect(array_keys(gatedActs()))->toBe(GATED_ACTS);
});
