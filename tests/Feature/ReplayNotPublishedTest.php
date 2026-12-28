<?php

use App\ApiRoutes;
use App\Contracts\Events\SavesReplays;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;

/*
 * A replay that is not published (#1936, ADR 0096): every address gives a person who does not run the event the bytes, the
 * status and the number of queries that it gives without a replay.
 */

beforeEach(function () {
    $this->freezeTime();
    $this->c = communityWithMembers();
    $this->c['host'] = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->c['host'], ['role' => KnowiiCommunityMemberRole::Member]);
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))
        ->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public]);
});

function rnpEvent(bool $expected = true, int $days = 1): EventModel
{
    return EventModel::factory()->inSpace(test()->space)->hostedBy(test()->c['host'])
        ->create(['starts_at' => now()->subDays($days)->subHour(), 'ends_at' => now()->subDays($days), 'replay_expected' => $expected]);
}

/**
 * The answer of an address and the number of its queries
 *
 * @return array{TestResponse, int}
 */
function rnpGet(string $url, string $reader): array
{
    app('auth')->forgetGuards();
    if ($reader !== 'visitor') {
        test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id));
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = str_starts_with($url, '/api/') || str_contains($url, '/api/v1/') ? test()->getJson($url) : test()->get($url);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$response, $queries];
}

test('every address gives the same bytes after the same number of queries as without a replay', function (string $reader, bool $expected, int $days) {
    $event = rnpEvent($expected, $days);
    if (in_array($reader, ['member', 'moderator'], true)) {
        EventAnswer::factory()->to($event)->of($this->c[$reader])->yes()->create();
    }
    $program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->to(KnowiiProgramStepKind::Event, $event)->create(['minutes' => 10]);
    $ids = [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid];
    $community = ['communitySlug' => $this->c['community']->slug];
    $slugs = [...$community, 'spaceSlug' => $this->space->slug];
    $addresses = [
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, $ids),
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, $ids),
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, $ids),
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, $ids),
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, array_slice($ids, 0, 2)).'?scope=past',
        ApiRoutes::path(ApiRoutes::USER_EVENTS).'?scope=past',
        ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]),
        ApiRoutes::path(ApiRoutes::NOTIFICATIONS),
        route('events.show', [...$slugs, 'eventSlug' => $event->slug]),
        route('spaces.show', $slugs).'?scope=past',
        route('events.index').'?scope=past',
        route('programs.show', [...$community, 'programSlug' => $program->slug]),
        route('communities.show', $community),
        route('dashboard'),
    ];
    $read = static function () use ($addresses, $reader): array {
        $answers = [];
        foreach ($addresses as $address) {
            [$response, $queries] = rnpGet($address, $reader);
            // The props of a page: its HTML holds a nonce
            $body = $response->original instanceof View ? json_encode($response->viewData('page')) : (string) $response->baseResponse->getContent();
            $answers[$address] = [$response->status(), $queries, $body];
        }

        return $answers;
    };
    // The first read fills the caches
    $read();
    $without = $read();
    app(SavesReplays::class)->save($this->c['host'], $event, ['url' => 'https://replays.example.com/hidden', 'published' => false]);
    expect(Replay::query()->sole()->published_at)->toBeNull();

    expect($read())->toBe($without);

    // A stored film (#1937)
    Replay::query()->delete();
    Replay::factory()->of($event)->film()->unpublished()->create();
    expect($read())->toBe($without);
})->with(['member', 'moderator', 'outsider', 'visitor'])
    ->with(['planned' => [true, 1], 'no promise' => [false, 1], 'too late' => [true, 9]]);

test('a list asks for the same number of queries for one event as for five, for the people who run them too', function (string $reader) {
    $add = static fn () => Replay::factory()->of(rnpEvent())->create(['published_at' => null, 'published_by_id' => null]);
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid]).'?scope=past';
    $add();
    rnpGet($list, $reader);
    [, $one] = rnpGet($list, $reader);
    foreach (range(1, 4) as $_) {
        $add();
    }
    [$response, $five] = rnpGet($list, $reader);

    expect($response->assertOk()->json('data.items') ?? $response->json('data'))->toHaveCount(5)
        ->and($five)->toBe($one);
})->with(['member', 'host', 'admin', 'owner']);

test('a list of stored films asks for the same number of queries for one as for five (#1937)', function (string $reader) {
    $add = static fn () => Replay::factory()->of(rnpEvent())->film()->create();
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid]).'?scope=past';
    $all = ApiRoutes::path(ApiRoutes::USER_EVENTS).'?scope=past';
    $counts = static fn (): array => [rnpGet($list, $reader)[1], rnpGet($all, $reader)[1]];
    $add();
    $counts();
    $one = $counts();
    foreach (range(1, 4) as $_) {
        $add();
    }

    expect($counts())->toBe($one)->and(json_encode(rnpGet($list, $reader)[0]->json('data')))->toContain('film?film=');
})->with(['member', 'host', 'owner']);
