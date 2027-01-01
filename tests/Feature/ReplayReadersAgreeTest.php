<?php

use App\Actions\Notifications\EventAnswerFanOut;
use App\ApiRoutes;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\ModerationCase;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramPaths;
use App\Support\StepsOnHold;
use Illuminate\Database\Eloquent\Collection;

/*
 * Every part of Knowii says the same thing about the replay of an event (#1936, ADR 0096, rule 21 of the rooms design): one
 * table of cases goes through the page, the API, a program, the messages, a report and the exports. The cases with a film
 * hold too: a stored replay changes no reader.
 */

const RRA_LINK = 'https://replays.example.com/one-place';

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
});

/**
 * An event that ended this many days ago, with its replay in this case
 */
function rraEvent(string $case, bool $expected = false, int $days = 1): EventModel
{
    $over = str_ends_with($case, ', at its day') ? now() : (str_ends_with($case, ', before its day') ? now()->addSecond() : null);
    $case = explode(', ', $case)[0];
    $event = EventModel::factory()->inSpace(test()->space)->hostedBy(test()->c['moderator'])
        ->create(['starts_at' => now()->subDays($days)->subHour(), 'ends_at' => now()->subDays($days), 'replay_expected' => $expected]);
    $replay = Replay::factory()->of($event);
    match ($case) {
        'nothing' => null,
        'a link', 'a link of a cancelled event' => $replay->create(['url' => RRA_LINK]),
        'a link that is not published' => $replay->unpublished()->create(['url' => RRA_LINK]),
        'no replay', '"no replay" of a cancelled event' => $replay->none()->create(),
        'a film' => $replay->film(KnowiiReplaySource::File)->create(),
        'a film that is not published' => $replay->film()->unpublished()->create(),
        'a film that is being made' => $replay->create(['source' => 'recording', 'url' => null, 'state' => 'making', 'published_at' => null]),
        'a film that is made again' => $replay->create(['source' => 'recording', 'url' => null, 'state' => 'making', 'published_at' => now()]),
        'a film that waits to be made again' => $replay->create(['source' => 'recording', 'url' => null, 'state' => 'waiting', 'published_at' => now()]),
        'a film that could not be made again' => $replay->create(['source' => 'recording', 'url' => null, 'state' => 'failed', 'failed_reason' => 'broken', 'published_at' => now()]),
        'a film that cannot be made again without somebody' => $replay->film()->unpublished()->create(['taken_out_at' => now(), 'goes_at' => now()->addWeek()]),
        'a film whose last day is over' => $replay->create(['source' => 'recording', 'url' => null, 'state' => 'failed', 'failed_reason' => 'taken_out', 'published_at' => null]),
    };

    // Somebody did not agree to be in it (#1941), and the day without an answer is now, or in one second
    if ($over !== null) {
        ReplayRequest::query()->create(['community_id' => $event->community_id, 'event_id' => $event->id, 'user_id' => test()->c['admin']->id, 'replay' => '', 'due_at' => $over]);
    }

    if (str_ends_with($case, 'of a cancelled event')) {
        $event->update(['state' => 'cancelled']);
    }

    return $event->fresh();
}

function rraPath(string $route, ?EventModel $event = null): string
{
    return ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid, ...($event === null ? [] : [ApiRoutes::PARAM_EVENT => $event->cuid])]);
}

test('the page, the API, a program, a report and the messages agree on the replay of an event', function (string $case, bool $expected, int $days, string $state) {
    $this->freezeSecond();
    $event = rraEvent($case, $expected, $days);
    $hasReplay = $state === 'published';
    $keepsIt = $hasReplay || $state === 'again';
    $member = User::query()->findOrFail($this->c['member']->id);
    EventAnswer::factory()->to($event)->of($member)->yes()->create();
    $program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->to(KnowiiProgramStepKind::Event, $event)->create(['minutes' => 10]);
    $this->actingAs($member);

    // The database and the model
    expect(EventModel::query()->withPublishedReplay()->whereKey($event->id)->exists())->toBe($hasReplay)
        ->and($event->hasPublishedReplay())->toBe($hasReplay)
        ->and($event->replayState()->value)->toBe($state);

    // The page and the API
    $slugs = ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug];
    $page = $this->get(route('events.show', [...$slugs, 'eventSlug' => $event->slug]))->assertOk()->viewData('page')['props']['event'];
    $answers = [
        $page['replay'] ?? $page['data']['replay'],
        $this->getJson(rraPath(ApiRoutes::COMMUNITY_SPACE_EVENT, $event))->assertOk()->json('data.replay'),
        $this->getJson(rraPath(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, $event))->assertOk()->json('data'),
        $this->getJson(rraPath(ApiRoutes::COMMUNITY_SPACE_EVENTS).'?scope=past')->assertOk()->json('data.0.replay'),
        $this->getJson(ApiRoutes::path(ApiRoutes::USER_EVENTS).'?scope=past')->assertOk()->json('data.0.replay'),
    ];
    foreach ($answers as $index => $answer) {
        $answer = json_decode((string) json_encode($answer), true);
        // A list never says what only this reader can do
        expect([...$answer, 'mine' => null])->toEqual([...$answers[1], 'mine' => null])
            ->and($answer['mine']['can_ask'] ?? false)->toBe($index < 3 && ((str_starts_with($case, 'a film') && $state === 'published') || $state === 'again'))
            ->and($answer['state'])->toBe($state)
            ->and($answer['url'])->toBe($hasReplay && str_starts_with($case, 'a link') ? RRA_LINK : null)
            ->and($answer['published_at'] !== null)->toBe($hasReplay)
            ->and($answer['planned_until'] !== null)->toBe($state === 'planned')
            ->and($answer['team'])->toBeNull();
    }

    // A step of a program, its numbers in the path, and the same numbers in a list
    $path = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]))->assertOk();
    $step = $path->json('data.stages.0.steps.0');
    $list = Program::query()->whereKey($program->id)->with('community')->get();
    ProgramPaths::counts($member, $list);
    expect($step['event']['has_replay'])->toBe($hasReplay)
        ->and($step['event']['replay'])->toBe($state)
        // Without a replay it counts for nobody, whether one can still come or not. One that is made again comes back (#1941)
        ->and($step['counts'] ?? true)->toBe($keepsIt)
        ->and($path->json('data.counts.steps'))->toBe($keepsIt ? 1 : 0)
        ->and($list->sole()->counts->steps)->toBe($keepsIt ? 1 : 0)
        // Nobody can do it now
        ->and(StepsOnHold::among($member, $list))->toHaveCount($keepsIt ? 0 : 1);

    // The messages of the members who answered, and the copy of a report
    expect(app(EventAnswerFanOut::class)->stillTrue($event->fresh(['space']), KnowiiEventNotice::Replay, null, $event->starts_at->toIso8601String()))->toBe($hasReplay);
    app(ReportsContent::class)->report($member, $this->c['community'], ['item_kind' => 'event', 'item_cuid' => $event->cuid, 'reason' => 'spam']);
    expect(str_contains(ModerationCase::query()->sole()->content_copy, RRA_LINK))->toBe($hasReplay && str_starts_with($case, 'a link'));
})->with([
    'nothing' => ['nothing', false, 1, 'absent'],
    'nothing, and a replay is planned' => ['nothing', true, 1, 'planned'],
    'nothing, and the planned one is late' => ['nothing', true, 8, 'unavailable'],
    'a link' => ['a link', false, 1, 'published'],
    'a link of a cancelled event' => ['a link of a cancelled event', true, 1, 'absent'],
    '"no replay" of a cancelled event' => ['"no replay" of a cancelled event', true, 1, 'absent'],
    'a link that is late' => ['a link', true, 30, 'published'],
    'a link that is not published' => ['a link that is not published', false, 1, 'absent'],
    'a link that is not published, and a replay is planned' => ['a link that is not published', true, 1, 'planned'],
    'no replay' => ['no replay', true, 1, 'unavailable'],
    'a film' => ['a film', true, 1, 'published'],
    'a film that is not published' => ['a film that is not published', true, 8, 'unavailable'],
    'a film that is made for the first time' => ['a film that is being made', true, 1, 'planned'],
    'a film that is made again' => ['a film that is made again', false, 30, 'again'],
    'a film that waits to be made again' => ['a film that waits to be made again', true, 1, 'again'],
    'a film that could not be made again' => ['a film that could not be made again', false, 1, 'absent'],
    'a film that failed, and a replay was planned' => ['a film that could not be made again', true, 1, 'unavailable'],
    'a film that cannot be made again without somebody' => ['a film that cannot be made again without somebody', true, 8, 'unavailable'],
    'a film whose last day is over, and a replay was planned' => ['a film whose last day is over', true, 1, 'unavailable'],
    'a film whose last day is over' => ['a film whose last day is over', false, 1, 'absent'],
    'a link that somebody did not agree to, before the day' => ['a link, before its day', false, 1, 'published'],
    'a link that somebody did not agree to, without an answer' => ['a link, at its day', false, 1, 'absent'],
    'a film that somebody did not agree to, before the day' => ['a film, before its day', true, 1, 'published'],
    'a film that somebody did not agree to, without an answer' => ['a film, at its day', true, 8, 'unavailable'],
    'the same while it is made again' => ['a film that is made again, at its day', true, 1, 'planned'],
    'the same while it is made again, before the day' => ['a film that is made again, before its day', true, 1, 'again'],
]);

test('a list of events asks for the replays once, whatever their number and their state', function () {
    $count = function (): int {
        $queries = 0;
        DB::listen(static function ($query) use (&$queries): void {
            $queries += (int) str_contains($query->sql, 'replays');
        });
        $this->actingAs(User::query()->findOrFail($this->c['member']->id))->getJson(rraPath(ApiRoutes::COMMUNITY_SPACE_EVENTS).'?scope=past')->assertOk();

        return $queries;
    };
    rraEvent('nothing');
    expect($count())->toBe(1);
    foreach (['a link', 'no replay', 'a film', 'a link that is not published'] as $case) {
        rraEvent($case);
    }
    expect($count())->toBe(1);
});

/**
 * The events of an export, by their cuid
 *
 * @return Collection<string, array<string, mixed>>|Illuminate\Support\Collection<string, array<string, mixed>>
 */
function rraExported(string $path): Illuminate\Support\Collection
{
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $events = collect(json_decode((string) $zip->getFromName('events.json'), true)['events'])->keyBy('cuid');
    $zip->close();

    return $events;
}

test('the export of a community holds each replay as it is, published or not', function () {
    $link = rraEvent('a link');
    $hidden = rraEvent('a link that is not published');
    $none = rraEvent('no replay');
    $nothing = rraEvent('nothing');

    $events = rraExported(app(ExportsCommunities::class)->export($this->c['community']));

    expect($events[$link->cuid])->toMatchArray(['replay_url' => RRA_LINK, 'replay_state' => 'ready'])
        ->and($events[$link->cuid]['replay_published_at'])->not->toBeNull()
        ->and($events[$hidden->cuid])->toMatchArray(['replay_url' => RRA_LINK, 'replay_state' => 'ready', 'replay_published_at' => null])
        ->and($events[$none->cuid])->toMatchArray(['replay_url' => null, 'replay_state' => 'none', 'replay_published_at' => null])
        ->and($events[$nothing->cuid])->toMatchArray(['replay_url' => null, 'replay_state' => null, 'replay_published_at' => null]);
});

test('the export of a person holds the events whose replay they published', function () {
    $published = rraEvent('a link');
    $published->replay->update(['published_by_id' => $this->c['admin']->id]);
    $other = rraEvent('a link');
    $other->replay->update(['published_by_id' => $this->c['member']->id]);
    $own = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['admin'])->create();

    $events = rraExported(app(ExportsUsers::class)->export($this->c['admin']));

    expect($events)->toHaveCount(2)->not->toHaveKey($other->cuid)
        ->and($events[$published->cuid])->toMatchArray(['hosted_by_you' => false, 'created_by_you' => false, 'replay_published_by_you' => true])
        ->and($events[$own->cuid])->toMatchArray(['hosted_by_you' => true, 'replay_published_by_you' => false]);
});
