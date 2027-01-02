<?php

use App\Actions\Cohorts\KeepCohortPlaces;
use App\Contracts\Cohorts\EntersCohorts;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Retention\PrunesExpiredData;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCohortEnd;
use App\Enums\KnowiiCohortRefusal;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Cohorts\CohortChanged;
use App\Events\Programs\ProgramsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\ConflictException;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\OwnershipOffer;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\Space;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\CohortAccess;
use App\Support\CohortNotice;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * The entry into a cohort (#2063, ADR 0108): who can enter and when, the text that the person says yes to, the kept places, the ends, and who
 * reads what.
 */

beforeEach(function () {
    $this->travelTo('2027-02-10 10:00:00');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    foreach (['host', 'kept', 'in'] as $name) {
        $this->c[$name] = User::factory()->withUserProfile()->create(['name' => "Qx{$name}"]);
        $this->community->users()->attach($this->c[$name], ['role' => 'member']);
    }
    $this->c['outsider'] = User::factory()->withUserProfile()->create();
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
});

/**
 * An open cohort of 2027-02-03 to 2027-03-12 with its host, one person in it and one kept place
 */
function runningCohort(bool $byTheDoor = true, array $fields = []): Cohort
{
    $t = test();
    $of = Cohort::factory()->of($t->program)->hostedBy($t->c['host'])->havingIn($t->c['in'])->keepingPlacesFor($t->c['kept'])->open();

    return $t->cohort = ($byTheDoor ? $of->byTheDoor() : $of)->create($fields);
}

function entryCall(string $who, string $method, string $path = '', array $body = []): TestResponse
{
    $t = test();
    app('auth')->forgetGuards();

    return $t->actingAs(User::query()->findOrFail($t->c[$who]->id))->json($method, "/api/v1/communities/{$t->community->cuid}/programs/{$t->program->cuid}/cohorts/{$t->cohort->cuid}{$path}", $body);
}

/**
 * The person reads the cohort, then says yes to what they read
 */
function saysYes(string $who): TestResponse
{
    return entryCall($who, 'POST', '/entry', ['notice_key' => entryCall($who, 'GET')->json('data.notice.key') ?? 'nothing to read']);
}

function cohortQueries(Closure $act, string $of = '/./'): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $act();

        return count(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match($of, $query) === 1));
    } finally {
        DB::disableQueryLog();
    }
}

/**
 * The people who have the access of the cohort are its hosts and the people with an open row: nobody else, and each one of them
 */
function expectAccessOfThePeople(): void
{
    $cohort = Cohort::query()->findOrFail(test()->cohort->id);
    $people = [...$cohort->hosts->modelKeys(), ...$cohort->people()->whereNull('ended_at')->pluck('user_id')->all()];
    expect($cohort->accessGroup->members()->pluck('users.id')->all())->toEqualCanonicalizing($people)
        ->and(AccessGroupGrant::query()->where('cohort_id', $cohort->id)->whereNull('ended_at')->pluck('user_id')->all())->toEqualCanonicalizing($people);
}

// ---------------------------------------------------------------------------------------------------------------------
// The yes
// ---------------------------------------------------------------------------------------------------------------------

test('a yes writes its date and the number of the text, gives the access, starts the program, and a second one changes nothing', function (string $who) {
    runningCohort();
    $group = $this->cohort->accessGroup;
    $space = Space::factory()->create(['community_id' => $this->community->id, 'visibility' => 'groups']);
    $space->accessGroups()->sync([$group->id]);
    $closed = Space::factory()->create(['community_id' => $this->community->id, 'visibility' => 'groups']);
    $closed->accessGroups()->sync([AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Club'])->id]);
    expect($this->c[$who]->fresh()->can('view', $space->fresh()))->toBeFalse();

    saysYes($who)->assertOk()->assertJsonPath('data.mine.state', 'in')->assertJsonPath('data.mine.notice_version', CohortNotice::VERSION)
        ->assertJsonPath('data.mine.notice_at', now()->toJSON())->assertJsonPath('data.mine.can_enter', false)->assertJsonPath('data.mine.refusal', null)
        ->assertJsonPath('data.notice.lines', CohortNotice::lines(1))->assertJsonPath('data.notice.key', null)->assertJsonPath('data.people_count', 2);
    $row = CohortMember::query()->where('user_id', $this->c[$who]->id)->sole();
    expect($row->notice_at->toJSON())->toBe(now()->toJSON())->and($row->notice_version)->toBe(CohortNotice::VERSION)
        ->and(CohortPlace::query()->where('user_id', $this->c[$who]->id)->exists())->toBeFalse()
        ->and(ProgramEnrolment::query()->where('user_id', $this->c[$who]->id)->where('program_id', $this->program->id)->count())->toBe(1)
        ->and($this->c[$who]->fresh()->can('view', $space->fresh()))->toBeTrue()
        // The entry opens the spaces of the cohort, and no step that is closed for the person
        ->and($this->c[$who]->fresh()->can('view', $closed->fresh()))->toBeFalse();
    expectAccessOfThePeople();

    $this->travel(1)->hours();
    entryCall($who, 'POST', '/entry', ['notice_key' => 'of another day'])->assertOk()->assertJsonPath('data.mine.entered_at', $row->entered_at->toJSON());
    expect($row->fresh()->getAttributes())->toBe($row->getAttributes());
})->with(['member', 'kept']);

test('the text of a number never changes', function () {
    // Other words need the next number, and the words of this one stay: people said yes to them
    expect(hash('sha256', (string) json_encode([CohortNotice::TITLE, CohortNotice::lines(1)])))->toBe('be9c09e1da1b4f598a631bcf54e2c78c0aabcdf5a0ca7fa0804ab9e8e31a5e33')
        ->and(CohortNotice::VERSION)->toBe(1)->and(CohortNotice::lines(CohortNotice::VERSION))->not->toBe([]);
});

test('a yes is to the hosts and the days of now: after a change of them the person reads the text again', function (array $change, bool $isNew) {
    runningCohort();
    $read = entryCall('member', 'GET')->assertJsonPath('data.notice.version', 1)->assertJsonPath('data.notice.title', CohortNotice::TITLE)->json('data.notice.key');
    $hosts = $change['hosts'] ?? null;
    $hosts === null ? entryCall('owner', 'PATCH', '', $change)->assertOk() : entryCall('owner', 'PUT', '/hosts', ['hosts' => array_map(fn (string $who): string => $this->c[$who]->cuid, $hosts)])->assertOk();

    $answer = entryCall('member', 'POST', '/entry', ['notice_key' => $read]);
    if (! $isNew) {
        $answer->assertOk();

        return;
    }
    $answer->assertConflict()->assertJsonPath('metadata.reason', 'notice_changed')->assertJsonPath('data.mine.can_enter', true);
    expect($answer->json('data.notice.key'))->not->toBe($read)->and(CohortMember::query()->where('user_id', $this->c['member']->id)->exists())->toBeFalse();
    entryCall('member', 'POST', '/entry', ['notice_key' => $answer->json('data.notice.key')])->assertOk();
})->with([
    'a longer cohort' => [['ends_on' => '2027-03-20'], true],
    'another first day' => [['starts_on' => '2027-02-04'], true],
    'another time zone' => [['time_zone' => 'Asia/Tokyo'], true],
    'one more host' => [['hosts' => ['host', 'admin']], true],
    'another host' => [['hosts' => ['admin']], true],
    'another name, more places and a longer entry' => [['title' => 'Autumn', 'places' => 12, 'entry_until' => '2027-03-01'], false],
    'the same host' => [['hosts' => ['host']], false],
]);

test('a person in it reads the text of their own yes, and the word of a text is of one cohort only', function () {
    runningCohort();
    $other = runningCohort(fields: $this->cohort->only(['starts_on', 'ends_on', 'time_zone']));
    expect(CohortNotice::key($other))->not->toBe(CohortNotice::key(Cohort::query()->where('id', '!=', $other->id)->sole()));

    // Another number than the one of now
    CohortMember::query()->where('cohort_id', $other->id)->update(['notice_version' => CohortNotice::VERSION + 1]);
    entryCall('in', 'GET')->assertJsonPath('data.notice.version', CohortNotice::VERSION + 1)->assertJsonPath('data.notice.key', null);
});

test('who cannot see the program any more does not read who is in its cohort', function () {
    runningCohort();
    $this->program->update(['state' => 'draft']);
    foreach (['in' => 404, 'host' => 404, 'owner' => 200] as $who => $status) {
        entryCall($who, 'GET', '/people')->assertStatus($status);
        expect(User::query()->findOrFail($this->c[$who]->id)->can('seePeople', $this->cohort->fresh()))->toBe($status === 200);
    }
});

test('the number of weeks is there before, in and after the cohort, and a last week that is shorter counts', function (string $last, int $weeks) {
    runningCohort(fields: ['starts_on' => '2027-03-01', 'ends_on' => $last, 'entry_until' => null]);
    foreach (['2027-02-10', '2027-03-01', '2028-01-01'] as $day) {
        $this->travelTo($day.' 12:00:00');
        entryCall('in', 'GET')->assertJsonPath('data.weeks', $weeks)->assertJsonPath('data.week.of', $day === '2027-03-01' ? $weeks : null);
    }
})->with(['one day' => ['2027-03-01', 1], 'six whole weeks' => ['2027-04-11', 6], 'six weeks and a day' => ['2027-04-12', 7]]);

test('a yes without the word of the text is no yes', function () {
    runningCohort();
    entryCall('member', 'POST', '/entry')->assertBadRequest()->assertJsonValidationErrors('notice_key');
    entryCall('member', 'POST', '/entry', ['notice_key' => ['1']])->assertBadRequest();
    expect(CohortMember::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Who can enter, and when
// ---------------------------------------------------------------------------------------------------------------------

test('each rule says no in its own words, before the yes and on it', function (string $who, array $fields, string $reason, bool $keptCanEnter) {
    runningCohort(fields: $fields);
    $key = CohortNotice::key($this->cohort);
    $read = entryCall($who, 'GET')->assertOk()->assertJsonPath('data.mine.refusal.reason', $reason)->assertJsonPath('data.mine.can_enter', false)->assertJsonPath('data.notice', null);
    entryCall($who, 'POST', '/entry', ['notice_key' => $key])->assertConflict()->assertJsonPath('metadata.reason', $reason)->assertJsonPath('message', $read->json('data.mine.refusal.message'));

    // A kept place passes by the door, by the last day of the entry and by the number of places
    entryCall('kept', 'POST', '/entry', ['notice_key' => $key])->assertStatus($keptCanEnter ? 200 : 409);
})->with([
    'closed' => ['owner', ['state' => 'closed'], 'cohort_closed', false],
    'over' => ['owner', ['starts_on' => '2027-01-01', 'ends_on' => '2027-02-09'], 'cohort_ended', false],
    'after the last day of the entry' => ['member', ['entry_until' => '2027-02-09'], 'cohort_entry_over', true],
    'full, with the kept place' => ['member', ['places' => 2], 'cohort_full', true],
    'for named people, and who writes the programs is not one of them' => ['owner', ['entry' => 'named'], 'cohort_named', true],
    'a host' => ['host', [], 'is_host', true],
]);

test('the last day of the entry and the last day are whole days of the cohort', function () {
    runningCohort(fields: ['entry_until' => '2027-02-10', 'ends_on' => '2027-02-10', 'time_zone' => 'Asia/Tokyo']);
    $this->travelTo('2027-02-10 14:59:59');
    entryCall('member', 'GET')->assertJsonPath('data.mine.can_enter', true);
    $this->travelTo('2027-02-10 15:00:00');
    entryCall('member', 'GET')->assertJsonPath('data.mine.refusal.reason', 'cohort_ended');
});

test('the door of the program counts for who comes by the door, and not for a kept place or for who is in it', function () {
    runningCohort();
    $club = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Club']);
    $this->program->update(['door' => 'groups']);
    $this->program->accessGroups()->syncWithPivotValues([$club->id], ['community_id' => $this->community->id]);

    entryCall('member', 'GET')->assertOk()->assertJsonPath('data.mine.refusal.reason', 'program_door');
    AccessGroupMemberships::give($club, $this->c['member'], AccessReason::manual($this->c['owner']->id));
    saysYes('member')->assertOk();
    saysYes('kept')->assertOk();

    // The yes is the right to be there: the club ends, and the place stays
    $club->delete();
    entryCall('member', 'GET')->assertJsonPath('data.mine.state', 'in');
    expectAccessOfThePeople();

    // Nobody new starts an archived program, and a kept place still counts
    $this->program->update(['state' => 'archived']);
    CohortPlace::query()->create(['cohort_id' => $this->cohort->id, 'community_id' => $this->community->id, 'user_id' => $this->c['moderator']->id, 'given_at' => now()]);
    entryCall('owner', 'GET')->assertJsonPath('data.mine.refusal.reason', 'program_door');
    saysYes('moderator')->assertOk();
});

test('the door is the one of the moment of the yes, whatever the request read before', function () {
    runningCohort();
    $club = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Club']);
    $this->program->update(['door' => 'groups']);
    $this->program->accessGroups()->syncWithPivotValues([$club->id], ['community_id' => $this->community->id]);
    AccessGroupMemberships::give($club, $this->c['member'], AccessReason::manual($this->c['owner']->id));
    $person = User::query()->findOrFail($this->c['member']->id)->load(['communities', 'accessGroups']);
    AccessGroupMemberships::takeAway($club, $this->c['member'], $this->c['owner']);

    expect(fn () => app(EntersCohorts::class)->enter($person, $this->cohort, ['notice_key' => CohortNotice::key($this->cohort)]))->toThrow(ConflictException::class, KnowiiCohortRefusal::ProgramDoor->words());
    expectAccessOfThePeople();
});

test('a draft is unknown to a person with a kept place until it opens', function () {
    runningCohort(byTheDoor: false, fields: ['state' => 'draft']);
    foreach ([['GET', ''], ['POST', '/entry'], ['POST', '/place/decline'], ['GET', '/people']] as [$method, $path]) {
        entryCall('kept', $method, $path, ['notice_key' => CohortNotice::key($this->cohort)])->assertNotFound();
    }
    $this->getJson('/api/v1/user/cohorts')->assertOk()->assertJsonCount(0, 'data');
    entryCall('owner', 'GET')->assertJsonPath('data.mine.refusal.reason', 'cohort_draft');
    entryCall('owner', 'POST', '/entry', ['notice_key' => CohortNotice::key($this->cohort)])->assertConflict()->assertJsonPath('metadata.reason', 'cohort_draft');
    entryCall('host', 'GET')->assertJsonPath('data.kept_count', 1);
    DB::table('communities')->update(['plan_key' => 'forest']);
    entryCall('host', 'POST', '/open')->assertOk();
    entryCall('kept', 'GET')->assertOk()->assertJsonPath('data.mine.state', 'kept')->assertJsonPath('data.mine.can_enter', true);
});

// ---------------------------------------------------------------------------------------------------------------------
// The ends, and who comes back
// ---------------------------------------------------------------------------------------------------------------------

test('nothing of the access is left after each of the ends, and an access with another reason stays', function (string $end) {
    runningCohort(byTheDoor: false);
    ['in' => $person, 'owner' => $owner] = $this->c;
    $group = $this->cohort->accessGroup;
    $club = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Club']);
    AccessGroupMemberships::give($club, $person, AccessReason::manual($owner->id));
    [$ofCohort, $ofBoth] = [Space::factory()->create(['community_id' => $this->community->id, 'visibility' => 'groups']), Space::factory()->create(['community_id' => $this->community->id, 'visibility' => 'groups'])];
    $ofCohort->accessGroups()->sync([$group->id]);
    $ofBoth->accessGroups()->sync([$group->id, $club->id]);
    expect($person->fresh()->can('view', $ofCohort->fresh()))->toBeTrue();

    match ($end) {
        'they leave' => entryCall('in', 'DELETE', '/entry')->assertNoContent(),
        'a host takes them out' => entryCall('host', 'DELETE', '/people/'.$person->cuid)->assertNoContent(),
        'they leave the community' => $this->community->removeUser($person),
        'they delete their account' => app(DeletesUsers::class)->delete($person),
    };

    expectAccessOfThePeople();
    expect(DB::table('access_group_members')->where('access_group_id', $group->id)->where('user_id', $person->id)->exists())->toBeFalse();
    $row = CohortMember::query()->where('user_id', $person->id)->first();
    if (in_array($end, ['they leave', 'a host takes them out'], true)) {
        expect($person->fresh()->can('view', $ofCohort->fresh()))->toBeFalse()->and($person->fresh()->can('view', $ofBoth->fresh()))->toBeTrue()
            ->and($row?->end_reason)->toBe($end === 'they leave' ? KnowiiCohortEnd::Left : KnowiiCohortEnd::TakenOut)->and($row?->ended_at?->toJSON())->toBe(now()->toJSON());
        // A cohort for named people does not exist for them any more, and a second request says so
        entryCall('in', 'GET')->assertNotFound();
        entryCall('in', 'DELETE', '/entry')->assertNotFound();
    } else {
        expect($row)->toBeNull();
    }
})->with(['they leave', 'a host takes them out', 'they leave the community', 'they delete their account']);

test('who leaves keeps their program, and comes back by the door with a new yes', function () {
    runningCohort();
    ProgramEnrolment::query()->create(['user_id' => $this->c['in']->id, 'community_id' => $this->community->id, 'program_id' => $this->program->id, 'started_at' => now()->subDays(5), 'last_activity_at' => now()]);
    $before = CohortMember::query()->where('user_id', $this->c['in']->id)->sole();
    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    expect(ProgramEnrolment::query()->where('user_id', $this->c['in']->id)->exists())->toBeTrue();
    // They read who is in it no more, and they are in no count
    entryCall('in', 'GET', '/people')->assertForbidden();
    entryCall('host', 'GET')->assertJsonPath('data.people_count', 0);

    $this->travel(2)->days();
    saysYes('in')->assertOk();
    $after = $before->fresh();
    expect($after?->notice_at->toJSON())->toBe(now()->toJSON())->and($after?->entered_at->toJSON())->toBe(now()->toJSON())->and($after?->ended_at)->toBeNull()->and($after?->end_reason)->toBeNull()
        ->and(ProgramEnrolment::query()->where('user_id', $this->c['in']->id)->sole()->started_at->toJSON())->toBe(now()->subDays(7)->toJSON());
    expectAccessOfThePeople();
});

test('who was taken out comes back with a kept place only, also after they left the community', function () {
    runningCohort();
    entryCall('host', 'DELETE', '/people/'.$this->c['in']->cuid)->assertNoContent();
    saysYes('in')->assertConflict()->assertJsonPath('metadata.reason', 'taken_out');

    $this->community->removeUser($this->c['in']);
    entryCall('host', 'GET', '/people?state=ended')->assertOk()->assertJsonCount(0, 'data');
    $this->community->users()->attach($this->c['in'], ['role' => 'member']);
    saysYes('in')->assertConflict()->assertJsonPath('metadata.reason', 'taken_out');

    entryCall('host', 'POST', '/places', ['people' => [$this->c['in']->cuid]])->assertOk();
    saysYes('in')->assertOk();
    expectAccessOfThePeople();
});

test('a kept place goes with the membership, and who left the cohort before they left the community comes back as a new member', function () {
    runningCohort();
    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    foreach (['in', 'kept'] as $who) {
        $this->community->removeUser($this->c[$who]);
        $this->community->users()->attach($this->c[$who], ['role' => 'member']);
        entryCall($who, 'GET')->assertJsonPath('data.mine.state', 'none')->assertJsonPath('data.mine.can_enter', true);
    }
    expect(CohortPlace::query()->count() + CohortMember::query()->count())->toBe(0);
});

test('a yes after an end writes its row in one statement: a deletion at that moment comes before it or after it', function () {
    runningCohort();
    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^(select \*|insert|update|delete).* "cohort_members"/', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    saysYes('in')->assertOk()->assertJsonPath('data.mine.state', 'in');
    expect($writes)->toHaveCount(1)->and($writes[0])->toStartWith('insert')->toContain('on conflict')
        ->and(CohortMember::query()->sole()->only(['user_id', 'ended_at', 'end_reason']))->toBe(['user_id' => $this->c['in']->id, 'ended_at' => null, 'end_reason' => null]);
});

test('who was taken out stays so after a leave, a "No, thank you" and a place that is taken back', function () {
    runningCohort();
    $cuid = $this->c['in']->cuid;
    entryCall('host', 'DELETE', "/people/{$cuid}")->assertNoContent();
    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    foreach ([['in', 'POST', '/place/decline'], ['host', 'DELETE', "/places/{$cuid}"]] as [$who, $method, $path]) {
        entryCall('host', 'POST', '/places', ['people' => [$cuid]])->assertOk();
        entryCall($who, $method, $path)->assertNoContent();
        saysYes('in')->assertConflict()->assertJsonPath('metadata.reason', 'taken_out');
    }
    expect(CohortMember::query()->sole()->end_reason)->toBe(KnowiiCohortEnd::TakenOut);
    expectAccessOfThePeople();
});

test('a person in it who becomes the owner of the community stays in it, and the hosts read when they leave it', function () {
    runningCohort();
    $offer = OwnershipOffer::query()->create(['community_id' => $this->community->id, 'owner_id' => $this->c['owner']->id, 'user_id' => $this->c['in']->id, 'accept_member_role' => true, 'created_at' => now(), 'ends_at' => now()->addDay()]);
    app(TransfersCommunityOwnership::class)->accept($this->c['in'], $this->community, ['offer' => $offer->cuid]);
    expect($this->community->fresh()->owner_id)->toBe($this->c['in']->id);
    expectAccessOfThePeople();

    // An owner has no row as a member, and is a person of the community all the same
    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    entryCall('host', 'GET', '/people?state=ended')->assertOk()->assertJsonPath('data.0.person.cuid', $this->c['in']->cuid)->assertJsonPath('data.0.end_reason', 'left');
    expectAccessOfThePeople();
});

test('"No, thank you" gives the place back, and a host can keep one again', function () {
    runningCohort(byTheDoor: false, fields: ['places' => 2]);
    entryCall('kept', 'GET')->assertJsonPath('data.places_left', 0);
    entryCall('kept', 'POST', '/place/decline')->assertNoContent();
    entryCall('kept', 'GET')->assertNotFound();
    entryCall('host', 'GET')->assertJsonPath('data.places_left', 1)->assertJsonPath('data.kept_count', 0);
    entryCall('host', 'GET', '/people?state=kept')->assertJsonPath('data.0.declined_at', now()->toJSON());

    entryCall('host', 'POST', '/places', ['people' => [$this->c['kept']->cuid]])->assertOk();
    entryCall('kept', 'GET')->assertOk()->assertJsonPath('data.mine.kept_by', 'Qxhost');
    saysYes('kept')->assertOk();
});

test('who said "No, thank you" comes in by the door as everybody', function () {
    runningCohort();
    entryCall('kept', 'POST', '/place/decline')->assertNoContent();
    entryCall('kept', 'GET')->assertJsonPath('data.mine.state', 'none')->assertJsonPath('data.mine.kept_by', null)->assertJsonPath('data.mine.can_enter', true);
    saysYes('kept')->assertOk();
    expect(CohortPlace::query()->count())->toBe(0);
});

test('a person who becomes a host is not one of its people any more, and keeps the access', function () {
    runningCohort();
    entryCall('owner', 'PUT', '/hosts', ['hosts' => array_map(fn (string $who): string => $this->c[$who]->cuid, ['host', 'in', 'kept'])])->assertOk();
    expect(CohortMember::query()->count() + CohortPlace::query()->count())->toBe(0);
    expectAccessOfThePeople();
    entryCall('owner', 'PUT', '/hosts', ['hosts' => [$this->c['host']->cuid]])->assertOk();
    expectAccessOfThePeople();
});

// ---------------------------------------------------------------------------------------------------------------------
// The kept places
// ---------------------------------------------------------------------------------------------------------------------

test('places are kept for all of these people or for nobody', function (array $who, int $status, array $answer) {
    runningCohort(fields: ['places' => 3]);
    $before = CohortPlace::query()->pluck('user_id')->all();
    $people = array_map(fn (string $name): string => $this->c[$name]->cuid ?? $name, $who);
    entryCall('host', 'POST', '/places', ['people' => $people])->assertStatus($status)->assertJson($answer);
    expect(CohortPlace::query()->pluck('user_id')->all())->toEqualCanonicalizing($status === 200 ? array_values(array_unique([...$before, $this->c['member']->id])) : $before);
})->with([
    'a member, one with a place and one who is in it' => [['member', 'kept', 'in'], 200, ['data' => ['places_left' => 0, 'kept_count' => 2]]],
    'more than the free places' => [['member', 'admin'], 409, ['message' => KeepCohortPlaces::NOT_ENOUGH_PLACES, 'metadata' => ['reason' => 'cohort_full']]],
    'a host' => [['member', 'host'], 409, ['metadata' => ['reason' => 'is_host']]],
    'an outsider' => [['member', 'outsider'], 400, ['errors' => ['people' => [KeepCohortPlaces::NOT_A_MEMBER]]]],
    'an account that does not exist' => [['member', 'nobody'], 400, ['errors' => ['people' => [KeepCohortPlaces::NOT_A_MEMBER]]]],
    'nobody' => [[], 400, []],
]);

test('who may not keep a place reads that, whatever they send', function (array $people) {
    runningCohort();
    entryCall('member', 'POST', '/places', ['people' => $people])->assertForbidden();
    entryCall('in', 'POST', '/places', ['people' => $people])->assertForbidden();
    expect(CohortPlace::query()->sole()->user_id)->toBe($this->c['kept']->id);
})->with(['nobody' => [[]], 'an account that does not exist' => [['nobody']]]);

test('a place is for the owner too, and never in a cohort that is over', function () {
    runningCohort();
    entryCall('host', 'POST', '/places', ['people' => [$this->c['owner']->cuid]])->assertOk();
    saysYes('owner')->assertOk();
    expectAccessOfThePeople();
    $this->cohort->update(['ends_on' => '2027-02-09', 'starts_on' => '2027-02-01']);
    entryCall('host', 'POST', '/places', ['people' => [$this->c['member']->cuid]])->assertConflict()->assertJsonPath('metadata.reason', 'cohort_ended');
});

test('a cohort never has fewer places than people and kept places, and a place taken back is free', function () {
    runningCohort(fields: ['places' => 5]);
    entryCall('host', 'PATCH', '', ['places' => 1])->assertUnprocessable()->assertJsonPath('errors.places.0', '2 places of this cohort are taken or kept. Choose at least 2');
    entryCall('host', 'PATCH', '', ['places' => 2])->assertOk()->assertJsonPath('data.places_left', 0);
    foreach ([$this->c['kept']->cuid, $this->c['kept']->cuid, 'nobody'] as $cuid) {
        entryCall('host', 'DELETE', '/places/'.$cuid)->assertNoContent();
    }
    entryCall('host', 'PATCH', '', ['places' => 1])->assertOk();
    entryCall('host', 'DELETE', '/people/nobody')->assertConflict()->assertJsonPath('metadata.reason', 'not_in_cohort');
});

// ---------------------------------------------------------------------------------------------------------------------
// Who reads what
// ---------------------------------------------------------------------------------------------------------------------

test('each list of people is for the readers that the notice names', function (string $who, int $in, int $kept, int $ended, int $run) {
    runningCohort();
    CohortMember::query()->create(['cohort_id' => $this->cohort->id, 'community_id' => $this->community->id, 'user_id' => $this->c['moderator']->id, 'notice_at' => now(), 'notice_version' => 1, 'entered_at' => now(), 'ended_at' => now(), 'end_reason' => 'left']);
    foreach (['in' => $in, 'kept' => $kept, 'ended' => $ended] as $list => $status) {
        $answer = entryCall($who, 'GET', "/people?state={$list}")->assertStatus($status);
        if ($status === 200) {
            $answer->assertJsonCount(1, 'data')->assertJsonPath('data.0.person.cuid', $this->c[['in' => 'in', 'kept' => 'kept', 'ended' => 'moderator'][$list]]->cuid);
        }
    }
    // Of who is in it, nobody reads more than the name: the notice says no more. The hosts read the end of who left
    $in !== 200 || expect(array_keys(entryCall($who, 'GET', '/people')->json('data.0')))->toBe(['person']);
    $ended !== 200 || expect(array_keys(entryCall($who, 'GET', '/people?state=ended')->json('data.0')))->toBe(['person', 'ended_at', 'end_reason']);
    $cohort = entryCall($who, 'GET');
    if ($cohort->status() === 200) {
        expect(array_key_exists('people_count', $cohort->json('data')))->toBe($in === 200)->and(array_key_exists('kept_count', $cohort->json('data')))->toBe($kept === 200)
            // The card of the program says how many places are free, and no name of a person in it
            ->and($who === 'member' ? $cohort->getContent() : '')->not->toContain('Qxin')->not->toContain('Qxkept');
    }
    foreach ([['POST', '/places', ['people' => [$this->c['member']->cuid]], 200], ['DELETE', '/places/'.$this->c['kept']->cuid, [], 204], ['DELETE', '/people/'.$this->c['in']->cuid, [], 204]] as [$method, $path, $body, $done]) {
        entryCall($who, $method, $path, $body)->assertStatus($run === 200 ? $done : $run);
    }
})->with([
    'owner' => ['owner', 200, 200, 403, 200],
    'admin' => ['admin', 200, 200, 403, 200],
    'a moderator who does not write the programs' => ['moderator', 403, 403, 403, 403],
    'host' => ['host', 200, 200, 200, 200],
    'a person in it' => ['in', 200, 403, 403, 403],
    'a person with a kept place' => ['kept', 403, 403, 403, 403],
    'member' => ['member', 403, 403, 403, 403],
    'outsider' => ['outsider', 404, 404, 404, 404],
]);

test('a block between two people of a cohort changes nothing in its list, as in the member list', function () {
    runningCohort();
    saysYes('member')->assertOk();
    $this->c['in']->blockedUsers()->attach($this->c['member'], ['created_at' => now()]);
    foreach (['in', 'member', 'host'] as $who) {
        expect(entryCall($who, 'GET', '/people')->assertOk()->json('data.*.person.cuid'))->toEqualCanonicalizing([$this->c['in']->cuid, $this->c['member']->cuid]);
    }
});

test('a cohort that somebody deletes while it is read gives an answer without the person in it', function () {
    $cohort = runningCohort();
    $cohort->newQuery()->whereKey($cohort->id)->delete();
    CohortAccess::load($this->c['in'], $this->program, new Collection([$cohort]));
    expect($cohort->toResource()->resolve())->toMatchArray(['mine' => ['state' => 'none', 'kept_by' => null, 'entered_at' => null, 'notice_at' => null, 'notice_version' => null, 'can_enter' => false, 'refusal' => null], 'notice' => null]);
});

test('"Your cohorts" has the ones of the person only, the ones that are over last, and as many queries for 20 as for 1', function () {
    $mine = fn (): array => $this->actingAs(User::query()->findOrFail($this->c['in']->id))->getJson('/api/v1/user/cohorts')->assertOk()->json('data');
    $of = fn (string $title): object => Cohort::factory()->of($this->program)->open()->byTheDoor()->state(['title' => $title]);
    $of('over')->ended()->havingIn($this->c['in'])->create();
    $queries = cohortQueries($mine);

    $of('runs')->havingIn($this->c['in'])->create(['starts_on' => '2027-02-02']);
    $of('led')->hostedBy($this->c['in'])->create(['starts_on' => '2027-02-04']);
    $of('kept')->keepingPlacesFor($this->c['in'])->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-04-01']);
    $of('by the door')->create();
    $of('kept, and over')->ended()->keepingPlacesFor($this->c['in'])->create();
    $of('kept, and closed')->closed()->keepingPlacesFor($this->c['in'])->create();
    $of('kept, and a draft')->keepingPlacesFor($this->c['in'])->create(['state' => 'draft']);
    $of('declined')->keepingPlacesFor($this->c['in'])->create()->placesKept()->update(['declined_at' => now()]);
    $of('left')->havingIn($this->c['in'])->create()->people()->update(['ended_at' => now(), 'end_reason' => 'left']);
    $gone = communityWithMembers()['community'];
    $gone->users()->attach($this->c['in'], ['role' => 'member']);
    Cohort::factory()->of(Program::factory()->published()->create(['community_id' => $gone->id]))->open()->havingIn($this->c['in'])->create();
    DB::table('community_members')->where('community_id', $gone->id)->where('user_id', $this->c['in']->id)->delete();
    expect(array_column($mine(), 'title'))->toBe(['runs', 'led', 'kept', 'over'])
        ->and(array_column(array_column($mine(), 'mine'), 'state'))->toBe(['in', 'host', 'kept', 'in'])
        ->and($mine()[0]['week'])->toBe(['number' => 2, 'of' => 6, 'starts_on' => '2027-02-09', 'ends_on' => '2027-02-15'])
        // What only who runs a cohort reads is in the one that they lead, and in no other one
        ->and(array_map(static fn (array $one): int => count(array_intersect_key($one, array_flip(['state', 'entry', 'opened_at', 'kept_count']))), $mine()))->toBe([0, 4, 0, 0])
        ->and($mine()[0]['program']['cuid'])->toBe($this->program->cuid)->and($mine()[0]['community']['cuid'])->toBe($this->community->cuid);

    foreach (range(1, 16) as $i) {
        $other = communityWithMembers()['community'];
        $other->users()->attach($this->c['in'], ['role' => 'member']);
        Cohort::factory()->of(Program::factory()->published()->create(['community_id' => $other->id]))->open()->hostedBy()->havingIn($this->c['in'])->create();
    }
    expect($mine())->toHaveCount(20)->and(cohortQueries($mine))->toBe($queries);
});

test('the cohorts of a program ask the same number of queries for 8 people and for 60', function (string $who) {
    runningCohort();
    $list = fn () => $this->actingAs(User::query()->findOrFail($this->c[$who]->id))->getJson("/api/v1/communities/{$this->community->cuid}/programs/{$this->program->cuid}/cohorts")->assertOk();
    $program = fn () => $this->actingAs(User::query()->findOrFail($this->c[$who]->id))->getJson("/api/v1/communities/{$this->community->cuid}/programs/{$this->program->cuid}")->assertOk();
    $count = [];
    foreach ([8, 52] as $more) {
        $people = User::factory()->count($more)->create();
        $this->community->users()->attach($people, ['role' => 'member']);
        foreach ($people as $person) {
            CohortMember::query()->create(['cohort_id' => $this->cohort->id, 'community_id' => $this->community->id, 'user_id' => $person->id, 'notice_at' => now(), 'notice_version' => 1, 'entered_at' => now()]);
        }
        $count[] = cohortQueries($list);
    }
    // The page of the program has the person, the community and the program already: what is left is the cohorts, their number, the hosts and
    // the person in them
    expect($count[0])->toBe($count[1])->and(cohortQueries($list, '/"cohort/'))->toBeLessThanOrEqual(4)->and(cohortQueries($program, '/"cohort/'))->toBe(0);
})->with(['member', 'in', 'kept', 'host']);

test('30 days after the last day, who left and the kept places go, and who is in it stays', function () {
    runningCohort(fields: ['starts_on' => '2027-02-01', 'ends_on' => '2027-02-10', 'time_zone' => 'Asia/Tokyo']);
    $other = Cohort::factory()->of($this->program)->open()->keepingPlacesFor($this->c['kept'])->create();
    CohortMember::query()->create(['cohort_id' => $this->cohort->id, 'community_id' => $this->community->id, 'user_id' => $this->c['member']->id, 'notice_at' => now(), 'notice_version' => 1, 'entered_at' => now(), 'ended_at' => now(), 'end_reason' => 'taken_out']);

    // 2027-03-12 is the thirtieth day after it, in Tokyo
    $this->travelTo('2027-03-12 14:59:00');
    expect(app(PrunesExpiredData::class)->prune())->toMatchArray(['cohort_places' => 0, 'cohort_ends' => 0]);
    $this->travelTo('2027-03-12 15:00:00');
    expect(app(PrunesExpiredData::class)->prune(true))->toMatchArray(['cohort_places' => 1, 'cohort_ends' => 1])
        ->and(app(PrunesExpiredData::class)->prune())->toMatchArray(['cohort_places' => 1, 'cohort_ends' => 1])
        ->and(CohortMember::query()->sole()->user_id)->toBe($this->c['in']->id)->and(CohortPlace::query()->sole()->cohort_id)->toBe($other->id);
});

test('the notice says how long each thing is read: the name with the cohort, and the end for 30 days', function () {
    runningCohort(byTheDoor: false, fields: ['starts_on' => '2027-02-01', 'ends_on' => '2027-02-10']);
    $lines = array_column(entryCall('kept', 'GET')->json('data.notice.lines'), 'text', 'subject');
    expect($lines['The people of this cohort'])->toContain('your name, your username and your picture')->toContain('also after its last day')
        ->and($lines['When you leave'])->toContain('30 days after its last day');
    $this->travelTo('2027-09-01 10:00:00');
    app(PrunesExpiredData::class)->prune();
    foreach (['in', 'host', 'owner'] as $who) {
        $person = entryCall($who, 'GET', '/people')->assertOk()->assertJsonCount(1, 'data')->json('data.0.person');
        expect(array_keys($person))->toBe(['cuid', 'name', 'username', 'avatar_url']);
    }
});

test('the exports have the people of a cohort, and for a person their yes, their end and their kept places', function () {
    runningCohort();
    Cohort::factory()->of($this->program)->keepingPlacesFor($this->c['kept'])->create();
    $json = static function (string $path, string $file): array {
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $of = json_decode((string) $zip->getFromName($file), true);
        $zip->close();

        return $of;
    };
    $inExport = fn (): array => collect($json(app(ExportsCommunities::class)->export($this->community), 'programs.json')['programs'][0]['cohorts'])->keyBy('cuid')[$this->cohort->cuid];
    $cohort = $inExport();
    // The date of a yes is for the person only
    expect($cohort['people'])->toBe([$this->c['in']->cuid])
        ->and($cohort['kept_places'])->toBe([['user' => $this->c['kept']->cuid, 'given_at' => now()->toIso8601String(), 'declined_at' => null]]);

    entryCall('in', 'DELETE', '/entry')->assertNoContent();
    expect($inExport()['people'])->toBe([])
        ->and($json(app(ExportsUsers::class)->export($this->c['in']), 'activity.json')['cohorts'])->toHaveCount(1)
        ->and($json(app(ExportsUsers::class)->export($this->c['in']), 'activity.json')['cohorts'][0])->toMatchArray(['cohort' => $this->cohort->cuid, 'notice_at' => now()->toIso8601String(), 'notice_version' => 1, 'ended_at' => now()->toIso8601String(), 'end_reason' => 'left'])
        // The one in the draft is said with its opening
        ->and(array_column($json(app(ExportsUsers::class)->export($this->c['kept']), 'activity.json')['cohort_places'], 'cohort'))->toBe([$this->cohort->cuid]);
});

test('a list of people says who of these members is in it, with a right that stays the one of the list', function () {
    runningCohort();
    $this->cohort->placesKept()->create(['community_id' => $this->community->id, 'user_id' => $this->c['moderator']->id, 'given_by_id' => $this->c['host']->id, 'given_at' => now()]);
    $ask = fn (string $state, array $names, string $who = 'host'): TestResponse => entryCall($who, 'GET', "/people?state={$state}&people=".implode(',', array_map(fn (string $name): string => $this->c[$name]->cuid ?? $name, $names)));
    $names = fn (TestResponse $answer): array => array_column(array_column($answer->assertOk()->json('data'), 'person'), 'cuid');
    expect($names($ask('in', ['member', 'in', 'kept', 'host'])))->toBe([$this->c['in']->cuid])
        ->and($names($ask('kept', ['member', 'in', 'kept', 'host'], 'owner')))->toBe([$this->c['kept']->cuid])
        ->and($names($ask('in', ['member'])))->toBe([]);
    // No name is a mistake of the caller, and never the whole list
    entryCall('host', 'GET', '/people?people=')->assertStatus(400);
    $ask('kept', ['kept'], 'in')->assertForbidden();
    $ask('ended', ['in'], 'owner')->assertForbidden();
    $ask('in', array_fill(0, 101, 'in'))->assertStatus(400)->assertJsonStructure(['errors' => ['people']]);
    entryCall('host', 'GET', '/people?people[]='.$this->c['in']->cuid)->assertOk()->assertJsonCount(1, 'data');
});

// ---------------------------------------------------------------------------------------------------------------------
// Live changes
// ---------------------------------------------------------------------------------------------------------------------

test('a cohort for named people tells its own people of each change, and never the community', function (string $who, string $method, string $path, array $body, array $hear) {
    runningCohort(byTheDoor: false);
    Event::fake([CohortChanged::class, ProgramsChanged::class]);
    $path = str_replace(['{in}', '{kept}'], [$this->c['in']->cuid, $this->c['kept']->cuid], $path);
    $body = match ($path) {
        '/entry' => ['notice_key' => CohortNotice::key($this->cohort)],
        '/places' => ['people' => [$this->c['member']->cuid]],
        '/hosts' => ['hosts' => [$this->c['admin']->cuid]],
        default => $body,
    };
    entryCall($who, $method, $path, $body)->assertSuccessful();

    Event::assertNotDispatched(ProgramsChanged::class);
    Event::assertDispatchedTimes(CohortChanged::class, 1);
    Event::assertDispatched(CohortChanged::class, function (CohortChanged $event) use ($hear): bool {
        // Who writes the programs reads every cohort, so they hear of each one
        expect($event->userCuids)->toEqualCanonicalizing(array_map(fn (string $name): string => $this->c[$name]->cuid, array_values(array_unique([...$hear, 'owner', 'admin']))))
            ->and($event->broadcastWith())->toBe(['community_cuid' => $this->community->cuid, 'program_cuid' => $this->program->cuid, 'cohort_cuid' => $this->cohort->cuid])
            ->and(array_map(strval(...), $event->broadcastOn()))->toBe(array_map(static fn (string $cuid): string => "private-user.{$cuid}", $event->userCuids));

        return true;
    });
})->with([
    'a yes' => ['kept', 'POST', '/entry', [], ['host', 'in', 'kept']],
    'a "No, thank you"' => ['kept', 'POST', '/place/decline', [], ['host', 'in', 'kept']],
    'a leave' => ['in', 'DELETE', '/entry', [], ['host', 'in', 'kept']],
    'a person taken out' => ['host', 'DELETE', '/people/{in}', [], ['host', 'in', 'kept']],
    'a new kept place' => ['host', 'POST', '/places', [], ['host', 'in', 'kept', 'member']],
    'a place taken back' => ['host', 'DELETE', '/places/{kept}', [], ['host', 'in', 'kept']],
    'another day' => ['host', 'PATCH', '', ['ends_on' => '2027-03-20'], ['host', 'in', 'kept']],
    'the close' => ['host', 'POST', '/close', [], ['host', 'in', 'kept']],
    'another host' => ['owner', 'PUT', '/hosts', [], ['host', 'in', 'kept', 'admin']],
    'the delete' => ['owner', 'DELETE', '', [], ['host', 'in', 'kept']],
]);

test('the open is told to who has a kept place, and a yes tells the open pages that the spaces of somebody changed', function () {
    runningCohort(byTheDoor: false, fields: ['state' => 'draft']);
    Event::fake([CohortChanged::class, AccessGroupsChanged::class, SpaceTreeChanged::class]);
    entryCall('host', 'POST', '/open')->assertOk();
    expect(Event::dispatched(CohortChanged::class)->sole()[0]->userCuids)->toEqualCanonicalizing([$this->c['host']->cuid, $this->c['in']->cuid, $this->c['kept']->cuid, $this->c['owner']->cuid, $this->c['admin']->cuid]);
    Event::assertNotDispatched(SpaceTreeChanged::class);

    saysYes('kept')->assertOk();
    Event::assertDispatched(AccessGroupsChanged::class);
    Event::assertDispatched(SpaceTreeChanged::class);
});

test('a place that is taken back in a draft is not told to the person: they did not know of it', function () {
    runningCohort(byTheDoor: false, fields: ['state' => 'draft']);
    Event::fake([CohortChanged::class]);
    entryCall('host', 'DELETE', '/places/'.$this->c['kept']->cuid)->assertNoContent();
    expect(Event::dispatched(CohortChanged::class)->sole()[0]->userCuids)->toEqualCanonicalizing([$this->c['host']->cuid, $this->c['in']->cuid, $this->c['owner']->cuid, $this->c['admin']->cuid]);
});

test('a change of a draft is not told to who has a kept place, and who declined hears nothing more', function (string $state, bool $isDeclined) {
    runningCohort(byTheDoor: false, fields: ['state' => $state]);
    ! $isDeclined || $this->cohort->placesKept()->update(['declined_at' => now()]);
    Event::fake([CohortChanged::class]);
    entryCall('host', 'PATCH', '', ['title' => 'Autumn'])->assertOk();
    expect(Event::dispatched(CohortChanged::class)->sole()[0]->userCuids)->toEqualCanonicalizing([$this->c['host']->cuid, $this->c['in']->cuid, $this->c['owner']->cuid, $this->c['admin']->cuid]);
})->with(['a draft' => ['draft', false], 'a declined place' => ['open', true]]);

test('a cohort by the door tells every member, also when it stops to be one, and a large one tells its people in parts', function () {
    runningCohort();
    Event::fake([CohortChanged::class, ProgramsChanged::class]);
    saysYes('member')->assertOk();
    entryCall('host', 'PATCH', '', ['entry' => 'named'])->assertOk();
    Event::assertDispatchedTimes(ProgramsChanged::class, 2);
    Event::assertNotDispatched(CohortChanged::class);

    $people = User::factory()->count(99)->create();
    CohortPlace::query()->insert($people->map(fn (User $person): array => ['cohort_id' => $this->cohort->id, 'community_id' => $this->community->id, 'user_id' => $person->id, 'given_at' => now()])->all());
    entryCall('host', 'PATCH', '', ['title' => 'Autumn'])->assertOk();
    $told = Event::dispatched(CohortChanged::class)->map(static fn (array $of): array => $of[0]->userCuids);
    expect($told->map(count(...))->all())->toBe([100, 5])->and($told->flatten()->unique())->toHaveCount(105);
});

test('of the team, who writes the programs hears of a cohort for named people, and no other one', function (bool $moderatorsWrite, string $state) {
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => $moderatorsWrite]]);
    runningCohort(byTheDoor: false, fields: ['state' => $state]);
    Event::fake([CohortChanged::class]);
    entryCall('host', 'PATCH', '', ['title' => 'Autumn'])->assertOk();
    $told = Event::dispatched(CohortChanged::class)->sole()[0]->userCuids;
    foreach (['owner', 'admin', 'moderator', 'member', 'outsider'] as $who) {
        $person = User::query()->findOrFail($this->c[$who]->id);
        expect(in_array($person->cuid, $told, true))->toBe($person->can('view', $this->cohort->fresh()), $who);
    }
    expect(in_array($this->c['moderator']->cuid, $told, true))->toBe($moderatorsWrite);
})->with([true, false])->with(['draft', 'open']);
