<?php

use App\Contracts\Cohorts\ClosesCohorts;
use App\Contracts\Cohorts\DeletesCohorts;
use App\Contracts\Cohorts\EntersCohorts;
use App\Contracts\Cohorts\KeepsCohortPlaces;
use App\Contracts\Cohorts\SetsCohortHosts;
use App\Contracts\Cohorts\UpdatesCohorts;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Pages\TracksLessonProgress;
use App\Contracts\Programs\ArchivesPrograms;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use App\Support\CohortNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * An entry into a cohort and another change at the same moment (#2063): the one that comes second reads what the first one left. Each race has
 * two real connections. The locks have the order of CohortRaceTest.
 */

/**
 * A running cohort by the door with three places: one person is in it, one place is kept, and one is free
 */
function peopleRaceSetUp(array $fields = []): void
{
    $c = communityWithMembers();
    foreach (['in', 'kept'] as $name) {
        $c[$name] = User::factory()->withUserProfile()->create();
        $c['community']->users()->attach($c[$name], ['role' => 'member']);
    }
    $c['program'] = Program::factory()->published()->create(['community_id' => $c['community']->id]);
    $c['cohort'] = Cohort::factory()->of($c['program'])->hostedBy($c['moderator'])->havingIn($c['in'])->keepingPlacesFor($c['kept'])->open()->byTheDoor()->create(['places' => 3, ...$fields]);
    test()->c = $c;
}

/**
 * Each act, with the models read again on the connection of the act. The word of the notice is the one that the person read before
 *
 * @return array<string, Closure(): mixed>
 */
function peopleActs(): array
{
    $ids = array_map(static fn ($model) => $model->id, test()->c);
    $key = CohortNotice::key(test()->c['cohort']);
    $person = static fn (string $name): User => User::query()->findOrFail($ids[$name]);
    $one = static fn (): Cohort => Cohort::query()->findOrFail($ids['cohort']);
    $yes = static fn (string $name): Closure => static fn () => app(EntersCohorts::class)->enter($person($name), $one(), ['notice_key' => $key]);

    return [
        'a member says yes' => $yes('member'),
        // As a request does, which reads the communities of the person before the locks
        'a member whose communities are read says yes' => static fn () => app(EntersCohorts::class)->enter($person('member')->load('communities'), $one(), ['notice_key' => $key]),
        'the admin says yes' => $yes('admin'),
        'the named person says yes' => $yes('kept'),
        'the named person says no' => fn () => app(EntersCohorts::class)->decline($person('kept'), $one()),
        'a person leaves it' => fn () => app(EntersCohorts::class)->leave($person('in'), $one()),
        'a person is taken out' => fn () => app(KeepsCohortPlaces::class)->takeOut($person('moderator'), $one(), $person('in')->cuid),
        'the place is taken back' => fn () => app(KeepsCohortPlaces::class)->takeBack($person('moderator'), $one(), $person('kept')->cuid),
        'a place is kept for the admin' => fn () => app(KeepsCohortPlaces::class)->keep($person('moderator'), $one(), ['people' => [$person('admin')->cuid]]),
        'a place is kept for the member' => fn () => app(KeepsCohortPlaces::class)->keep($person('moderator'), $one(), ['people' => [$person('member')->cuid]]),
        'two places' => fn () => app(UpdatesCohorts::class)->update($person('moderator'), $one(), ['places' => 2]),
        'the entry ends' => fn () => app(UpdatesCohorts::class)->update($person('moderator'), $one(), ['entry_until' => now()->subDays(2)->toDateString()]),
        'another last day' => fn () => app(UpdatesCohorts::class)->update($person('moderator'), $one(), ['ends_on' => now()->addDays(9)->toDateString()]),
        'the close' => fn () => app(ClosesCohorts::class)->close($person('moderator'), $one()),
        'the delete' => fn () => app(DeletesCohorts::class)->delete($person('owner'), $one()),
        'the member becomes a host' => fn () => app(SetsCohortHosts::class)->set($person('owner'), $one(), ['hosts' => [$person('moderator')->cuid, $person('member')->cuid]]),
        'another host leads it' => fn () => app(SetsCohortHosts::class)->set($person('owner'), $one(), ['hosts' => [$person('admin')->cuid]]),
        'the program is archived' => fn () => app(ArchivesPrograms::class)->archive($person('owner'), Program::query()->findOrFail($ids['program'])),
        'the member leaves the community' => fn () => app(LeavesCommunities::class)->leave($person('member'), $one()->community),
        'the account of the member goes' => fn () => app(DeletesUsers::class)->delete($person('member')),
    ];
}

function peopleAnswer(Closure $act): string
{
    try {
        $act();
    } catch (BusinessException $e) {
        return (string) ($e->getMetadata()['reason'] ?? array_key_first($e->getErrors()));
    } catch (AuthorizationException|ModelNotFoundException|ValidationException $e) {
        return class_basename($e);
    }

    return 'done';
}

test('the one that comes second reads what the first one left', function (string $first, string $second, string $waitsAt, string $answer, int $in, int $kept, array $fields = []) {
    withoutTestTransaction(function () use ($first, $second, $waitsAt, $answer, $in, $kept, $fields): void {
        peopleRaceSetUp($fields);
        $acts = peopleActs();

        expect(changesAtTheSameMoment($acts[$first], fn (): string => peopleAnswer($acts[$second]), "/from \"{$waitsAt}\" .* for /"))->toBe($answer);

        $open = CohortMember::query()->whereNull('ended_at')->pluck('user_id');
        $hosts = DB::table('cohort_hosts')->pluck('user_id');
        $places = Cohort::query()->first()->places ?? PHP_INT_MAX;
        expect([$open->count(), CohortPlace::query()->whereNull('declined_at')->count()])->toBe([$in, $kept])->and($in + $kept)->toBeLessThanOrEqual($places)
            // Who has the access is who said yes, and the hosts. Each of them is in the community
            ->and(DB::table('access_group_members')->pluck('user_id')->all())->toEqualCanonicalizing([...$open, ...$hosts])
            ->and(DB::table('access_group_grants')->whereNull('ended_at')->pluck('user_id')->all())->toEqualCanonicalizing([...$open, ...$hosts])
            ->and($open->diff(DB::table('community_members')->where('community_id', $this->c['community']->id)->pluck('user_id'))->all())->toBe([])
            ->and($open->intersect($hosts)->all())->toBe([]);
    });
})->with([
    'two people and the last place' => ['a member says yes', 'the admin says yes', 'cohorts', 'cohort_full', 2, 1],
    'the last place is kept, then a yes' => ['a place is kept for the admin', 'a member says yes', 'cohorts', 'cohort_full', 1, 2],
    'a yes, then the last place for another person' => ['a member says yes', 'a place is kept for the admin', 'cohorts', 'cohort_full', 2, 1],
    'a yes, then a place for the same person' => ['a member says yes', 'a place is kept for the member', 'cohorts', 'done', 2, 1],
    'a leave, then a yes' => ['a person leaves it', 'a member says yes', 'cohorts', 'done', 1, 1, ['places' => 2]],
    'a person out, then a yes' => ['a person is taken out', 'a member says yes', 'cohorts', 'done', 1, 1, ['places' => 2]],
    'a person out, then they leave' => ['a person is taken out', 'a person leaves it', 'cohorts', 'done', 0, 1],
    'a "No, thank you", then a yes' => ['the named person says no', 'a member says yes', 'cohorts', 'done', 2, 0, ['places' => 2]],
    'the place goes, then its yes' => ['the place is taken back', 'the named person says yes', 'cohorts', 'ModelNotFoundException', 1, 0, ['entry' => 'named']],
    'the yes, then its place goes' => ['the named person says yes', 'the place is taken back', 'cohorts', 'done', 2, 0],
    'fewer places, then a yes' => ['two places', 'a member says yes', 'cohorts', 'cohort_full', 1, 1],
    'a yes, then fewer places' => ['a member says yes', 'two places', 'cohorts', 'places', 2, 1],
    'the end of the entry, then a yes' => ['the entry ends', 'a member says yes', 'cohorts', 'cohort_entry_over', 1, 1],
    'another day, then a yes to the one of before' => ['another last day', 'a member says yes', 'cohorts', 'notice_changed', 1, 1],
    'the close, then the yes to a kept place' => ['the close', 'the named person says yes', 'cohorts', 'cohort_closed', 1, 1],
    // A member reads open cohorts only
    'the close, then a yes by the door' => ['the close', 'a member says yes', 'cohorts', 'ModelNotFoundException', 1, 1],
    'the delete, then a yes' => ['the delete', 'a member says yes', 'communities', 'ModelNotFoundException', 0, 0],
    'a host, then a yes of the same person' => ['the member becomes a host', 'a member says yes', 'communities', 'is_host', 1, 1],
    'a yes, then a host' => ['a member says yes', 'the member becomes a host', 'communities', 'done', 1, 1],
    'the host is one no more, then they keep a place' => ['another host leads it', 'a place is kept for the member', 'communities', 'AuthorizationException', 1, 1],
    'the host is one no more, then they take a person out' => ['another host leads it', 'a person is taken out', 'communities', 'AuthorizationException', 1, 1],
    'no new people in the program, then a yes' => ['the program is archived', 'a member says yes', 'programs', 'program_door', 1, 1],
    'no member any more, then a yes' => ['the member leaves the community', 'a member says yes', 'communities', 'ModelNotFoundException', 1, 1],
    'no member any more, then a yes of a request that knew them as one' => ['the member leaves the community', 'a member whose communities are read says yes', 'communities', 'ModelNotFoundException', 1, 1],
    'a yes, then no member any more' => ['a member says yes', 'the member leaves the community', 'communities', 'done', 1, 1],
    'no account any more, then a yes' => ['the account of the member goes', 'a member says yes', 'users', 'ModelNotFoundException', 1, 1],
]);

test('a lesson that the person finishes at the moment of their yes counts: the program is complete', function () {
    withoutTestTransaction(function (): void {
        peopleRaceSetUp();
        $lesson = Page::factory()->inSpace(Space::factory()->create(['community_id' => $this->c['community']->id, 'type' => KnowiiSpaceType::Course]))->create();
        ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->c['program'])->create())->toPage($lesson)->create();
        $done = fn () => app(TracksLessonProgress::class)->complete(User::query()->findOrFail($this->c['member']->id), Page::query()->findOrFail($lesson->id));

        expect(changesAtTheSameMoment($done, fn (): string => peopleAnswer(peopleActs()['a member says yes']), '/from "community_members" .* for no key update/'))->toBe('done')
            ->and(ProgramEnrolment::query()->where('user_id', $this->c['member']->id)->sole()->completed_at)->not->toBeNull();
    });
});

test('each act about the people takes its locks in the one order', function (string $name) {
    peopleRaceSetUp();
    $act = peopleActs()[$name];
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/ from "(communities|programs|users|cohorts|community_members|access_groups)" .* for (update|no key update|share|key share)$/', strtolower($query->sql), $match) === 1) {
            $locks[] = $match[1];
        }
    });
    $act();

    $firsts = array_values(array_unique($locks));
    expect($firsts)->toBe(array_values(array_intersect(['communities', 'programs', 'users', 'cohorts', 'community_members', 'access_groups'], $firsts)))->toContain('communities', 'users', 'cohorts');
})->with(['a member says yes', 'a person leaves it', 'the named person says no', 'a person is taken out', 'the place is taken back', 'a place is kept for the admin']);
