<?php

use App\ApiRoutes;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\FeatureParts;
use App\Support\Features;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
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
        '{communitySlug}' => test()->community->slug, '{programSlug}' => test()->program->slug,
        '{community}' => test()->community->cuid, '{program}' => test()->program->cuid, '{stage}' => test()->stage->cuid,
        '{step}' => test()->step->cuid, '{course}' => test()->course->cuid,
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
    expect(FeatureParts::of(KnowiiFeature::Programs)->pages)->toHaveCount(5)
        ->and(switchRoutes(FeatureParts::of(KnowiiFeature::Programs)))->toHaveCount(26);
});

test('a feature that is off has no page, no route, no job, no command and no live event', function (KnowiiFeature $feature, KnowiiFeature $switch) {
    config()->set('features.off', [$switch->value]);
    $parts = FeatureParts::of($feature);
    expect(Features::exists($feature))->toBeFalse()->and(Features::names())->not->toContain($feature->value);

    foreach (switchRoutes($parts) as [$route, $method, $address]) {
        foreach (['visitor', 'outsider', 'member', 'owner'] as $role) {
            $unknown = str_starts_with($address, '/api/') ? '/api/v1/no-such-thing' : '/community/'.$this->community->slug.'/no-such-thing';
            $answer = switchVisit($role, $method, $address);
            $expected = switchVisit($role, $method, $unknown);
            expect($answer->status())->toBe(404, "{$method} {$address} as {$role}")
                ->and(switchPage($answer))->toBe(switchPage($expected), "{$method} {$address} as {$role}");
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
    expect($queries)->toBe(0, 'a job or a command of a feature that is off reads the data');
    foreach ($parts->events as $event) {
        expect((new ReflectionClass($event))->newInstanceWithoutConstructor()->broadcastWhen())->toBeFalse($event);
    }
})->with('switches');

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
    expect($inParts)->toEqualCanonicalizing($byWord)->and($inParts)->toEqualCanonicalizing($byMiddleware);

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
    expect([...$parts->jobs, ...$parts->commands, ...$parts->events])->toEqualCanonicalizing($found);

    // The kinds, the rights and the abilities
    $values = static fn (array $cases): array => array_values(array_filter(array_column($cases, 'value'), $holds));
    expect(array_column($parts->notificationKinds, 'value'))->toEqualCanonicalizing($values(KnowiiNotificationKind::cases()))
        ->and(array_column($parts->mailKinds, 'value'))->toEqualCanonicalizing($values(KnowiiMailKind::cases()))
        ->and(array_column($parts->rights, 'value'))->toEqualCanonicalizing($values(KnowiiModeratorPermission::cases()))
        ->and($parts->abilities)->toEqualCanonicalizing(array_values(array_filter(Jetstream::$permissions, $holds)));

    // A feature that this version does not have has no part, and one that it has is marked by its words
    expect($parts->words !== [] && $byWord !== [])->toBe($feature->isBuilt());
})->with(KnowiiFeature::cases());
