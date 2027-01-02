<?php

use App\ApiRoutes;
use App\Console\Commands\RoomsIdleCommand;
use App\Console\Commands\RoomsSettleCommand;
use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\Pages\TracksLessonProgress;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiRoomEndReason;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\EndOutdatedSessions;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\EndRooms;
use App\Models\AccessGroup;
use App\Models\Cohort;
use App\Models\CommunityPlanGrant;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramLink;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\FeatureParts;
use App\Support\Features;
use App\Support\Landing;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\Broadcasters\LogBroadcaster;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/*
 * A feature that is off has no page, route, job, message or word, and its data stays (#1908, ADR 0087, rule 4 of the design).
 * The walk reads App\Support\FeatureParts, so a new part of a feature is in it.
 */

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->course = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->lesson = Page::factory()->inSpace($this->course)->create(['title' => 'First lesson', 'position' => 0]);
    $this->paid = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Paid']);
    $this->program = Program::factory()->published()->create([
        'community_id' => $this->community->id, 'title' => 'Notes that work', 'slug' => 'notes-that-work', 'start_here_for' => 'You are new',
    ]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->step = ProgramStep::factory()->inStage($this->stage)->toPage($this->lesson)->create();
    $this->cohort = Cohort::factory()->of($this->program)->open()->byTheDoor()->hostedBy($this->c['owner'])->create();
    // A live room is open (#1931)
    roomsConfigured();
    $events = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->roomEvent = EventModel::factory()->inSpace($events)->withRoom()->create(['host_id' => $this->c['owner']->id]);
    $this->roomSession = RoomSession::factory()->of($this->roomEvent)->create();
    // A plan that was given by hand (#1910)
    $this->planGrant = CommunityPlanGrant::query()->create(['community_id' => $this->community->id, 'plan_key' => 'oak', 'reason' => 'Pilot', 'starts_on' => now()->toDateString()]);
});

/**
 * The answer to this person: a role of the community, or `visitor`
 */
function switchVisit(string $role, string $method, string $url): TestResponse
{
    app('auth')->forgetGuards();
    if ($role !== 'visitor') {
        test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web');
    }

    return test()->call($method, $url, server: str_starts_with($url, '/api/')
        ? ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json']
        : ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => (string) app(HandleInertiaRequests::class)->version(request())]);
}

/**
 * The real address of a route, for the community, the program and the course of the test
 */
function switchAddress(string $uri): string
{
    $values = [
        '{communitySlug}' => test()->community->slug, '{programSlug}' => test()->program->slug, '{cohortSlug}' => test()->cohort->slug,
        '{community}' => test()->community->cuid, '{program}' => test()->program->cuid, '{stage}' => test()->stage->cuid,
        '{step}' => test()->step->cuid, '{cohort}' => test()->cohort->cuid, '{course}' => test()->course->cuid,
        '{space}' => test()->roomEvent->space->cuid, '{event}' => test()->roomEvent->cuid, '{userCuid}' => test()->c['member']->cuid,
        '{planGrant}' => test()->planGrant->cuid,
    ];
    $address = '/'.strtr($uri, $values);
    // A new parameter needs its value here: an address with a hole would give a 404 by itself
    expect($address)->not->toContain('{');

    // This one answers about an address, so it needs one
    return $address.(str_ends_with($uri, ApiRoutes::COMMUNITY_PROGRAM_TARGETS_AT) ? '?space='.test()->course->slug.'&page='.test()->lesson->slug : '');
}

/**
 * The routes of a feature: each method with its address
 *
 * @return list<array{Route, string, string}>
 */
function switchRoutes(FeatureParts $parts): array
{
    $routes = [];
    $paths = array_map(static fn (string $path): string => ApiRoutes::BASE_PATH.'/'.$path, $parts->apiPaths);
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        if (in_array($route->getName(), $parts->pages, true) || in_array($route->uri(), $paths, true)) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = [$route, $method, switchAddress($route->uri())];
            }
        }
    }

    return $routes;
}

/**
 * The part of a page that does not name its own address
 *
 * @return array<string, mixed>
 */
function switchPage(TestResponse $answer): array
{
    $page = $answer->json();
    unset($page['url'], $page['props']['ziggy'], $page['props']['statistics']);

    return $page;
}

/**
 * The headers of an answer, without the ones that each answer has for itself: the date, the nonce of the policy, the cookies.
 * The walk compares the storage rule apart
 *
 * @return array<string, list<string|null>>
 */
function switchHeaders(TestResponse $answer): array
{
    $headers = array_diff_key($answer->headers->all(), array_flip(['date', 'content-security-policy', 'set-cookie', 'cache-control']));
    ksort($headers);

    return $headers;
}

// Each feature with each switch that takes it away: its own, and the one of the feature that it needs
dataset('switches', static function (): array {
    $rows = [];
    foreach (KnowiiFeature::cases() as $feature) {
        for ($switch = $feature; $switch !== null; $switch = $switch->needs()) {
            $rows[$feature->value.' by the switch '.$switch->value] = [$feature, $switch];
        }
    }

    return $rows;
});

test('the walk has the programs, and each feature that needs another one', function () {
    expect(FeatureParts::of(KnowiiFeature::Programs)->pages)->toHaveCount(10)
        ->and(switchRoutes(FeatureParts::of(KnowiiFeature::Programs)))->toHaveCount(52);
});

test('a feature that is off has no page, no route, no job, no command and no live event', function (KnowiiFeature $feature, KnowiiFeature $switch) {
    plansConfigured();
    config()->set('features.off', [$switch->value]);
    $parts = FeatureParts::of($feature);
    expect(Features::exists($feature))->toBeFalse()->and(Features::names())->not->toContain($feature->value);

    foreach (switchRoutes($parts) as [$route, $method, $address]) {
        foreach (['visitor', 'outsider', 'member', 'owner'] as $role) {
            $unknown = match (true) {
                str_starts_with($address, '/api/') => '/api/v1/no-such-thing',
                str_starts_with($address, '/community/') => '/community/'.$this->community->slug.'/no-such-thing',
                // No page and no session: the answer is the one of another webhook that this instance does not use (#1931)
                $address === '/webhooks/rooms' => '/webhooks/resend',
                // "Your programs" is of no community (#1868)
                default => '/no-such-thing',
            };
            $answer = switchVisit($role, $method, $address);
            $expected = switchVisit($role, $method, $unknown);
            // The routes stay registered, so the API knows who is signed in and lets no browser store its answer. An address of the
            // administrators of the instance has every header of an unknown one (#1910)
            $storage = str_starts_with($address, '/api/') && ! str_starts_with($address, '/api/v1/instance/') && $role !== 'visitor' ? ['no-store, private'] : $expected->headers->all('cache-control');
            expect($answer->status())->toBe(404, "{$method} {$address} as {$role}")
                ->and($answer->headers->all('cache-control'))->toBe($storage, "{$method} {$address} as {$role}")
                ->and(switchPage($answer))->toBe(switchPage($expected), "{$method} {$address} as {$role}")
                // The other webhook counts its calls before it looks at its setting
                ->and(switchHeaders($answer))->toBe(str_starts_with($address, '/webhooks/') ? array_diff_key(switchHeaders($expected), ['x-ratelimit-limit' => 1, 'x-ratelimit-remaining' => 1]) : switchHeaders($expected), "{$method} {$address} as {$role}");
        }
        // Also a token without the ability: nothing says that the address could be there
        if (str_starts_with($address, '/api/')) {
            app('auth')->forgetGuards();
            Sanctum::actingAs($this->c['member'], ['user:read']);
            $this->json($method, $address)->assertNotFound();
        }
    }

    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });
    foreach ($parts->jobs as $job) {
        app()->call([(new ReflectionClass($job))->newInstanceWithoutConstructor(), 'handle']);
    }
    foreach ($parts->commands as $command) {
        $this->artisan($command)->assertSuccessful();
    }
    foreach ($parts->operatorCommands as $command) {
        // An operator runs it by hand: it says why it does nothing
        Artisan::call($command);
        expect(str_contains(Artisan::output(), 'This instance has no plans'))->toBeTrue($command);
    }
    expect($queries)->toBe(0, 'a job or a command of a feature that is off reads the data');
    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (! str_starts_with(strtolower($query->sql), 'select ')) {
            $writes[] = $query->sql;
        }
    });
    foreach ($parts->checksBeforeOn as $command) {
        // It says what comes with the feature, and that this is not so yet
        Artisan::call($command);
        expect(str_contains(Artisan::output(), 'This instance has no plans'))->toBeTrue($command);
    }
    expect($writes)->toBe([], 'a check before a feature comes on writes something');
    foreach ($parts->events as $event) {
        expect((new ReflectionClass($event))->newInstanceWithoutConstructor()->broadcastWhen())->toBeFalse($event);
    }
})->with('switches');

test('the parts that run also while a feature is off end what is open (#1931)', function () {
    $parts = FeatureParts::of(KnowiiFeature::Rooms);
    expect($parts->alsoWhileOff)->toEqualCanonicalizing([EndRooms::class, RoomsIdleCommand::class, RoomsSettleCommand::class]);
    config()->set('features.off', ['rooms']);
    app(MediaServer::class)->makeRoom($this->roomSession->room_name, 12);

    $this->artisan(RoomsIdleCommand::class)->assertExitCode(RoomsIdleCommand::ROOM_OPEN);
    $this->artisan(RoomsSettleCommand::class)->assertSuccessful();
    // The session ended here, and the job ended its room there
    expect($this->roomSession->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Off);
    $this->artisan(RoomsIdleCommand::class)->assertSuccessful();
});

test('a session that ended gets the answer of an ended session at the address of a feature that is off, as at an unknown one', function () {
    switchOff();
    $answers = [];
    foreach (['programs', 'no-such-thing'] as $page) {
        $this->withSession([EndOutdatedSessions::SESSION_KEY => 7]);
        $answer = switchVisit('member', 'GET', '/community/'.$this->community->slug.'/'.$page);
        $answers[] = [$answer->status(), $answer->headers->get('Location')];
    }

    expect($answers[0])->toBe([302, route('login')])->and($answers[1])->toBe($answers[0]);
});

test('with the feature on, no route of it answers as an unknown address', function () {
    foreach (switchRoutes(FeatureParts::of(KnowiiFeature::Programs)) as [$route, $method, $address]) {
        // The delete of the program would take the other addresses away
        if ($method !== 'DELETE') {
            expect(switchVisit('owner', $method, $address)->status())->not->toBe(404, "{$method} {$address}");
        }
        expect(switchVisit('visitor', $method, $address)->status())->not->toBe(404, "{$method} {$address} as a visitor");
    }
    expect((new ReflectionClass(FeatureParts::of(KnowiiFeature::Programs)->events[0]))->newInstanceWithoutConstructor()->broadcastWhen())->toBeTrue();
});

test('each route, job, command, mail and event of a feature is in its parts', function (KnowiiFeature $feature) {
    $parts = FeatureParts::of($feature);
    $holds = static fn (string $text): bool => $parts->words !== [] && preg_match('/'.implode('|', $parts->words).'/i', $text) === 1;

    // The routes with the words of the feature, the ones of its parts and the ones with its middleware are the same
    $byWord = $byMiddleware = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $id = implode('|', $route->methods()).' '.$route->uri();
        if ($holds($route->uri().' '.$route->getName().' '.$route->getActionName())) {
            $byWord[] = $id;
        }
        if (in_array('feature:'.$feature->value, $route->gatherMiddleware(), true)) {
            $byMiddleware[] = $id;
        }
    }
    $inParts = array_values(array_unique(array_map(static fn (array $row): string => implode('|', $row[0]->methods()).' '.$row[0]->uri(), switchRoutes($parts))));
    // What stays while it is off: a person gets out of an instance that stopped to record (#1941)
    $stays = array_values(array_filter($byWord, static fn (string $id): bool => array_any($parts->apiPathsWhileOff, static fn (string $path): bool => str_ends_with($id, ' '.ApiRoutes::BASE_PATH.'/'.$path))));
    expect([...$inParts, ...$stays])->toEqualCanonicalizing($byWord)->and($inParts)->toEqualCanonicalizing($byMiddleware);

    // The classes that run or tell something by themselves
    $found = [];
    foreach (['Jobs', 'Console/Commands', 'Events', 'Mail', 'Notifications', 'Listeners'] as $folder) {
        if (! is_dir(app_path($folder))) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            $class = 'App'.strtr(substr($file->getPathname(), strlen(app_path()), -4), '/', chr(92));
            if ($file->getExtension() === 'php' && $holds($class)) {
                $found[] = $class;
            }
        }
    }
    expect([...$parts->jobs, ...$parts->commands, ...$parts->alsoWhileOff, ...$parts->operatorCommands, ...$parts->checksBeforeOn, ...$parts->mails, ...$parts->events])->toEqualCanonicalizing($found);

    // The kinds, the rights and the abilities
    $values = static fn (array $cases): array => array_values(array_filter(array_column($cases, 'value'), $holds));
    expect(array_column($parts->notificationKinds, 'value'))->toEqualCanonicalizing($values(KnowiiNotificationKind::cases()))
        ->and(array_column($parts->mailKinds, 'value'))->toEqualCanonicalizing($values(KnowiiMailKind::cases()))
        ->and(array_column($parts->rights, 'value'))->toEqualCanonicalizing($values(KnowiiModeratorPermission::cases()))
        ->and($parts->abilities)->toEqualCanonicalizing(array_values(array_filter(Jetstream::$permissions, $holds)));

    // A feature that this version does not have has no part, and one that it has is marked by its words: a route or a class
    expect($parts->words !== [] && [...$byWord, ...$found] !== [])->toBe($feature->isBuilt());
})->with(KnowiiFeature::cases());

// ---------------------------------------------------------------------------------------------------------------------
// The programs in the shared parts of the application
// ---------------------------------------------------------------------------------------------------------------------

function switchOff(): void
{
    config()->set('features.off', ['programs']);
}

function switchOn(): void
{
    config()->set('features.off', []);
}

/**
 * What the reader gets with the switch on, off, and on again
 *
 * @template T
 *
 * @param  Closure(): T  $read
 * @return array{T, T, T}
 */
function switchOnOffOn(Closure $read): array
{
    switchOn();
    $on = $read();
    switchOff();
    $off = $read();
    switchOn();

    return [$on, $off, $read()];
}

/**
 * One file of an export, as data
 *
 * @param  array<string, string>  $arguments
 * @return array<string, mixed>
 */
function switchExport(string $command, array $arguments, string $file): array
{
    expect(Artisan::call($command, $arguments))->toBe(0);
    $path = trim(Artisan::output());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $contents = (string) $zip->getFromName($file);
    $zip->close();
    unlink($path);

    return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
}

function switchPages(string $route, array $more = []): string
{
    return route($route, ['communitySlug' => test()->community->slug, 'program' => 'notes-that-work', ...$more]);
}

test('the menu, the home and "Getting started" have no program while the switch is off', function () {
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    DB::table('community_members')->where('user_id', $this->c['member']->id)->update(['getting_started' => 'open']);
    $home = route('communities.show', ['communitySlug' => $this->community->slug]);

    [$on, $off, $again] = switchOnOffOn(fn (): array => switchVisit('member', 'GET', $home)->assertOk()->json('props'));

    expect($on['community']['shows_programs'])->toBeTrue()
        ->and($on['runningProgram']['title'])->toBe('Notes that work')
        ->and(array_column($on['gettingStarted']['steps'], 'key'))->toContain('program')
        ->and($off['community'])->not->toHaveKey('shows_programs')
        ->and($off['runningProgram'])->toBeNull()
        ->and(array_column($off['gettingStarted']['steps'], 'key'))->not->toContain('program')
        ->and($off['gettingStarted']['total'])->toBe($on['gettingStarted']['total'] - 1)
        ->and($again['runningProgram'])->toBe($on['runningProgram'])
        ->and($again['gettingStarted'])->toBe($on['gettingStarted']);

    // The start page and the entry of the user menu (#1868), and what comes after a program
    app(MarksProgramSteps::class)->mark($this->c['member'], $this->program, $this->step->cuid);
    $next = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Letters']);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($next)->create())->toPage($this->lesson)->create();
    ProgramLink::query()->create(['community_id' => $this->community->id, 'program_id' => $this->program->id, 'next_program_id' => $next->id, 'position' => 0, 'for_whom' => 'You write']);
    [$on, $off] = switchOnOffOn(fn (): array => switchVisit('member', 'GET', $home)->assertOk()->json('props'));
    expect($on['afterProgram']['next']['title'])->toBe('Letters')->and($off['afterProgram'])->toBeNull();
    switchOn();
    app(FollowsPrograms::class)->start($this->c['member'], $next);
    // The same lesson is a step of both: only a start is needed here
    ProgramEnrolment::query()->where('program_id', $next->id)->update(['completed_at' => null]);
    [$on, $off] = switchOnOffOn(fn (): array => switchVisit('member', 'GET', route('dashboard'))->assertOk()->json('props'));
    expect($on)->toMatchArray(['hasPrograms' => true])->toHaveKey('programs.0.title', 'Letters')
        ->and($off)->toMatchArray(['hasPrograms' => false, 'programs' => []]);

    // The people who write the programs lose the entry too
    switchOff();
    expect(switchVisit('owner', 'GET', $home)->json('props.community'))->not->toHaveKey('shows_programs');
    // And the API gives the same
    $card = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_GETTING_STARTED, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    expect(array_column(switchVisit('member', 'GET', '/'.ltrim($card, '/'))->assertOk()->json('data.steps'), 'key'))->not->toContain('program');
});

test('a page that is a step opens without its program while the switch is off, and writes no place in it', function (string $kind) {
    $group = $this->course->spaceGroup;
    [$step, $url] = match ($kind) {
        'a lesson' => [$this->step, switchPages('pages.show', ['spaceSlug' => $this->course->slug, 'pageSlug' => $this->lesson->slug])],
        'a course' => (function (): array {
            $step = ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Space, $this->course)->create(['position' => 1]);

            return [$step, switchPages('spaces.show', ['spaceSlug' => $this->course->slug])];
        })(),
        'an event' => (function () use ($group): array {
            $space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
            $event = EventModel::factory()->inSpace($space)->create();
            $step = ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Event, $event)->create(['position' => 1]);

            return [$step, switchPages('events.show', ['spaceSlug' => $space->slug, 'eventSlug' => $event->slug])];
        })(),
        default => (function () use ($group): array {
            $space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Resources, 'visibility' => KnowiiSpaceVisibility::Members]);
            $resource = CommunityResource::factory()->create(['community_id' => $this->community->id, 'space_id' => $space->id]);
            $step = ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Resource, $resource)->create(['position' => 1]);

            return [$step, switchPages('resources.show', ['spaceSlug' => $space->slug, 'resourceSlug' => $resource->slug])];
        })(),
    };
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    $without = str_replace(['?program=notes-that-work', 'program=notes-that-work&'], '', $url);
    DB::table('program_enrolments')->update(['last_step_id' => null]);

    switchOff();
    $props = switchVisit('member', 'GET', $url)->assertOk()->json('props');
    $this->get($url)->assertOk();
    app()->terminate();
    expect($props['program'])->toBeNull()
        ->and($props['inProgram'])->toBeNull()
        ->and(switchVisit('member', 'GET', $without)->assertOk()->json('props.inProgram'))->toBeNull()
        ->and(DB::table('program_enrolments')->value('last_step_id'))->toBeNull();
    if ($kind === 'a lesson') {
        // The course is beside the lesson again
        expect($props['progress'])->not->toBeNull();
    }

    switchOn();
    expect(switchVisit('member', 'GET', $url)->assertOk()->json('props.program.title'))->toBe('Notes that work')
        ->and(switchVisit('member', 'GET', $without)->assertOk()->json('props.inProgram.title'))->toBe('Notes that work');
    // The write of the last step comes after a whole page only
    app('auth')->forgetGuards();
    $this->actingAs(User::findOrFail($this->c['member']->id), 'web')->get($url)->assertOk();
    app()->terminate();
    expect(DB::table('program_enrolments')->value('last_step_id'))->toBe($step->id);
})->with(['a lesson', 'a course', 'an event', 'a resource']);

test('the access groups name no program while the switch is off, and the delete of a group tells nobody about one', function () {
    $this->program->update(['door' => KnowiiProgramDoor::Groups]);
    $this->program->accessGroups()->attach($this->paid, ['community_id' => $this->community->id]);
    $list = '/'.ltrim(ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUPS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), '/');

    [$on, $off, $again] = switchOnOffOn(fn (): array => switchVisit('owner', 'GET', $list)->assertOk()->json('data.0'));
    expect(array_column($on['programs'], 'title'))->toBe(['Notes that work'])
        ->and($off)->not->toHaveKey('programs')
        ->and($again)->toBe($on);

    // The event goes through its own rule, in the dispatcher of the framework
    $sent = [];
    Broadcast::extend('switch-spy', static function () use (&$sent): Broadcaster {
        return new class($sent) extends LogBroadcaster
        {
            /** @param  list<string>  $sent */
            public function __construct(private array &$sent) {}

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                $this->sent[] = $event;
            }
        };
    });
    config()->set(['broadcasting.default' => 'spy', 'broadcasting.connections.spy' => ['driver' => 'switch-spy']]);
    $second = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Second']);
    $this->program->accessGroups()->attach($second, ['community_id' => $this->community->id]);

    switchOff();
    app(DeletesAccessGroups::class)->delete($this->c['owner'], $this->paid);
    expect($sent)->not->toBeEmpty()->not->toContain('community.programs.changed');
    switchOn();
    app(DeletesAccessGroups::class)->delete($this->c['owner'], $second);
    expect($sent)->toContain('community.programs.changed');
});

test('a link of before to a program lands on the home of its community while the switch is off', function () {
    $this->community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $program = '/community/'.$this->community->slug.'/program/notes-that-work';
    $home = '/community/'.$this->community->slug;
    $value = Landing::linkValueOf($program);
    expect(Landing::pathOf($program))->toBe($program);

    switchOff();
    $session = app('session.store');
    $request = Request::create('/');
    $request->setLaravelSession($session);
    Landing::remember($request, $this->c['member'], Landing::pathOfLinkValue($value));
    expect(Landing::pathOf($program))->toBe($home)
        ->and(Landing::pathOfLinkValue($value))->toBe($home)
        ->and($session->get('url.intended'))->toBe(url($home));

    // The page after a join: the home, and no program is read
    $person = User::factory()->withUserProfile()->create();
    app(JoinsCommunities::class)->join($person, $this->community);
    expect(Landing::afterJoin($person, $this->community, $program))->toBe($home);

    // The sign-in page and the sign-up page do not speak of a program
    foreach (['login', 'register'] as $page) {
        app('auth')->forgetGuards();
        $props = fn (): array => $this->withSession(['url.intended' => url($program)])->get(route($page))->assertOk()->inertiaProps();
        expect($props()['opensProgram'])->toBeFalse();
        switchOn();
        expect($props()['opensProgram'])->toBeTrue();
        switchOff();
    }
});

test('the abilities of a feature that is off are not offered, and a token keeps the ones that it has', function () {
    $owner = $this->c['owner'];
    $token = $owner->createToken('Before', ['posts:read', 'programs:read'])->accessToken;
    $other = $owner->createToken('Other', ['posts:read'])->accessToken;
    $change = fn (PersonalAccessToken $of, array $permissions) => $this->withSession(['auth.password_confirmed_at' => time()])
        ->put('/user/api-tokens/'.$of->id, ['permissions' => $permissions])->assertRedirect()->assertSessionHasNoErrors();
    $page = fn (): array => $this->get(route('api-tokens.index'))->assertOk()->inertiaProps();
    $this->actingAs($owner);

    // The ones of the administrators of the instance are for them only (#1910, PlanGrantApiTest)
    $all = array_values(array_diff(Jetstream::$permissions, ['instance:read', 'instance:write']));
    expect($page()['availablePermissions'])->toBe($all)
        ->and($page()['defaultPermissions'])->toBe(Jetstream::$defaultPermissions)
        ->and($page()['offPermissions'])->toBe([]);

    switchOff();
    expect($page()['availablePermissions'])->toBe(array_values(array_diff($all, ['programs:read', 'programs:write'])))
        ->and($page()['defaultPermissions'])->not->toContain('programs:read')
        ->and($page()['offPermissions'])->toBe(['programs:read', 'programs:write'])
        ->and($page()['tokens'][0]['abilities'])->toBe(['posts:read', 'programs:read']);

    // A new token, and a token without it, do not get it
    $this->withSession(['auth.password_confirmed_at' => time()])->post('/user/api-tokens', ['name' => 'New', 'permissions' => ['user:read', 'programs:read', 'programs:write']])->assertSessionHasNoErrors();
    expect($owner->tokens()->where('name', 'New')->firstOrFail()->abilities)->toBe(['user:read']);
    $change($other, ['posts:read', 'programs:read']);
    expect($other->refresh()->abilities)->toBe(['posts:read']);

    // The token keeps it beside another change, gets no second one, and loses it when the owner takes it away
    $change($token, ['chat:read', 'programs:read', 'programs:write']);
    expect($token->refresh()->abilities)->toBe(['chat:read', 'programs:read']);
    $change($token, ['chat:read']);
    expect($token->refresh()->abilities)->toBe(['chat:read']);
    $change($token, ['chat:read', 'programs:read']);
    expect($token->refresh()->abilities)->toBe(['chat:read']);

    switchOn();
    $change($token, ['chat:read', 'programs:read']);
    expect($token->refresh()->abilities)->toBe(['chat:read', 'programs:read']);
});

test('the data of the programs stays while the switch is off, and the exports hold it', function () {
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    $tables = ['programs', 'program_stages', 'program_steps', 'access_group_program', 'program_enrolments', 'program_marks'];
    $rows = static fn (): array => array_map(static fn (string $table): array => DB::table($table)->orderByRaw('1')->get()->map(static fn (object $row): array => (array) $row)->all(), array_combine($tables, $tables));
    $export = fn (): array => [
        switchExport('users:export', ['email' => $this->c['member']->email], 'activity.json'),
        switchExport('communities:export', ['slug' => $this->community->slug], 'programs.json'),
    ];
    Storage::fake('local');
    $before = $rows();
    [$on, $off] = switchOnOffOn($export);

    expect($on[0]['programs'][0]['program_title'])->toBe('Notes that work')
        ->and($off[0]['programs'])->toBe($on[0]['programs'])
        ->and($off[1])->toBe($on[1])
        ->and($off[1]['programs'][0]['title'])->toBe('Notes that work')
        ->and($rows())->toBe($before);

    // A lesson that the member does meanwhile counts, so the program is right when it is back
    switchOff();
    app(TracksLessonProgress::class)->complete($this->c['member'], $this->lesson);
    switchOn();
    expect(DB::table('program_enrolments')->value('completed_at'))->not->toBeNull();

    // And a person who leaves takes it with them, also while the switch is off
    ProgramMark::query()->create(['user_id' => $this->c['member']->id, 'community_id' => $this->community->id, 'page_id' => $this->lesson->id, 'marked_at' => now()]);
    switchOff();
    $this->community->removeUser($this->c['member']);
    expect(DB::table('program_enrolments')->count())->toBe(0)
        ->and(DB::table('program_marks')->count())->toBe(0);
});

test('a switch changes nothing of what a person reads', function () {
    $closed = Space::factory()->inGroup($this->course->spaceGroup)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $shut = Page::factory()->inSpace($closed)->create(['title' => 'Behind the door', 'position' => 0]);
    $free = Page::factory()->inSpace($closed)->create(['title' => 'A free one', 'position' => 1, 'free_preview' => true]);
    foreach ([$shut, $free] as $index => $page) {
        ProgramStep::factory()->inStage($this->stage)->toPage($page)->create(['position' => $index + 1]);
    }
    $read = function () use ($closed, $shut, $free): array {
        $statuses = [];
        foreach (['visitor', 'outsider', 'member', 'moderator', 'admin', 'owner'] as $role) {
            foreach ([[$this->course, $this->lesson], [$closed, $shut], [$closed, $free]] as [$space, $page]) {
                $answer = switchVisit($role, 'GET', route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $space->slug, 'pageSlug' => $page->slug]));
                $statuses["{$role} {$page->title}"] = [$answer->status(), $answer->status() === 200 ? $answer->json('component') : null];
            }
        }

        return $statuses;
    };
    [$on, $off, $again] = switchOnOffOn($read);

    expect($off)->toBe($on)->and($again)->toBe($on)
        ->and($on['member First lesson'][0])->toBe(200)
        ->and($on['member A free one'][1])->toBe('SpacePages/Preview')
        ->and($on['member Behind the door'])->not->toBe($on['owner Behind the door']);
});

test('the free previews and the own marks work the same with the switch off', function () {
    $closed = Space::factory()->inGroup($this->course->spaceGroup)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $free = Page::factory()->inSpace($closed)->create(['title' => 'A free one', 'position' => 0, 'free_preview' => true]);
    $list = '/'.ApiRoutes::BASE_PATH.'/communities/'.$this->community->cuid.'/free-previews';
    $mark = '/'.ApiRoutes::BASE_PATH.'/communities/'.$this->community->cuid.'/own-marks/'.$free->cuid;
    $use = fn (): array => array_map(static function (array $call): array {
        [$role, $method, $address, $body] = [...$call, []];
        app('auth')->forgetGuards();
        $answer = test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web')->json($method, $address, $body);

        return [$answer->status(), $answer->getContent() === '' ? null : $answer->json('data')];
    }, [
        ['member', 'GET', $list], ['member', 'GET', $list.'/'.$free->cuid], ['member', 'PUT', $list.'/'.$free->cuid.'/done'], ['member', 'DELETE', $mark],
        ['owner', 'PATCH', $list, ['pages' => [['cuid' => $free->cuid, 'free_preview' => true]]]], ['member', 'PATCH', $list, ['pages' => []]],
    ]);
    [$on, $off, $again] = switchOnOffOn($use);

    expect($off)->toBe($on)->and($again)->toBe($on)
        ->and(array_column($on, 0))->toBe([200, 200, 200, 204, 200, 403])
        ->and($on[4][1][0]['page_access']['access'])->toBe('free');
});

test('everybody reads the features of the instance, and a page has the same list', function () {
    $address = '/'.ApiRoutes::BASE_PATH.'/'.ApiRoutes::FEATURES;
    foreach ([[[], ['programs', 'cohorts', 'rooms']], [['programs'], ['rooms']], [['programs', 'rooms'], []]] as [$off, $names]) {
        config()->set('features.off', $off);
        foreach (['visitor', 'outsider', 'member', 'owner'] as $role) {
            expect(switchVisit($role, 'GET', $address)->assertOk()->json('data'))->toBe(['features' => $names]);
        }
        expect(switchVisit('member', 'GET', route('dashboard'))->json('props.features'))->toBe($names);
        app('auth')->forgetGuards();
        expect($this->get(route('login'))->inertiaProps('features'))->toBe($names);
    }
    expect(RouteFacade::getRoutes()->match(Request::create($address))->gatherMiddleware())->toContain('throttle:public-reads');
    // A token needs no ability for it
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->c['member'], []);
    $this->getJson($address)->assertOk()->assertJsonPath('data.features', []);
});
