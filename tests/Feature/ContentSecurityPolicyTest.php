<?php

use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Support\ContentSecurityPolicySources;
use App\Support\VideoEmbed;

/**
 * The Content Security Policy never accepts a whole scheme (#1183): every origin is listed explicitly.
 */

/**
 * @return array<string, list<string>> The directives of the CSP header, with their sources
 */
function cspDirectives(string $header): array
{
    $directives = [];

    foreach (array_filter(array_map('trim', explode(';', $header))) as $directive) {
        $parts = preg_split('/\s+/', $directive) ?: [];
        $name = array_shift($parts);
        $directives[(string) $name] = $parts;
    }

    return $directives;
}

it('sends a Content Security Policy without scheme-wide sources', function () {
    $response = $this->get('/');

    $response->assertOk();
    $header = (string) $response->headers->get('Content-Security-Policy');
    expect($header)->not->toBe('');

    foreach (cspDirectives($header) as $name => $sources) {
        foreach ($sources as $source) {
            expect(preg_match('/^(https?|wss?):$/i', $source))
                ->toBe(0, "The {$name} directive accepts the whole {$source} scheme");
            expect($source)->not->toBe('*', "The {$name} directive accepts any origin");
        }
    }
});

it('limits styles, fonts, images, media and manifests to explicit origins', function () {
    $directives = cspDirectives((string) $this->get('/')->headers->get('Content-Security-Policy'));

    expect($directives['style-src'])->toContain("'self'")
        ->and($directives['style-src'])->not->toContain("'unsafe-inline'")->not->toContain('https://fonts.googleapis.com')
        ->and(collect($directives['style-src'])->contains(fn (string $source) => str_starts_with($source, "'nonce-")))->toBeTrue()
        ->and($directives['font-src'])->toBe(["'self'", 'data:'])
        ->and($directives['img-src'])->toBe(["'self'", 'data:', 'blob:'])
        ->and($directives['media-src'])->toBe(["'self'"])
        ->and($directives['manifest-src'])->toBe(["'self'"]);
});

it('loads no font from a font service: Knowii serves its font itself (#1341)', function () {
    foreach (['/', '/login', '/privacy-policy'] as $path) {
        $this->get($path)
            ->assertOk()
            ->assertDontSee('fonts.googleapis.com')
            ->assertDontSee('fonts.gstatic.com');
    }

    $directives = cspDirectives((string) $this->get('/')->headers->get('Content-Security-Policy'));
    expect(implode(' ', [...$directives['font-src'], ...$directives['style-src']]))->not->toContain('google')->not->toContain('gstatic');
});

it('allows WebSockets to the Reverb host only', function () {
    $directives = cspDirectives((string) $this->get('/')->headers->get('Content-Security-Policy'));

    $expectedReverb = ContentSecurityPolicySources::reverbOrigin(env('REVERB_HOST'), env('REVERB_PORT'), env('REVERB_SCHEME'));

    expect($directives['connect-src'])->toContain("'self'")
        ->and($directives['connect-src'])->not->toContain('ws:')->not->toContain('wss:');

    if ($expectedReverb !== null) {
        expect($directives['connect-src'])->toContain($expectedReverb);
    }
});

it('names where a form may send its data, loads no plugin and accepts no base address: on a page, an error page and the API documentation', function () {
    configuredInstance();
    $answers = ['a page' => $this->get('/login')->assertOk(), 'the API documentation' => $this->get('/docs/api')];
    app()->detectEnvironment(fn () => 'production');
    $answers['an error page'] = $this->get('/no-such-page')->assertNotFound()->assertInertia(fn ($page) => $page->component('Error'));

    foreach ($answers as $name => $response) {
        $directives = cspDirectives((string) $response->headers->get('Content-Security-Policy'));

        expect($directives['form-action'] ?? null)->toBe(["'self'"], "form-action of {$name}")
            ->and($directives['object-src'] ?? null)->toBe(["'none'"], "object-src of {$name}")
            ->and($directives['base-uri'] ?? null)->toBe(["'none'"], "base-uri of {$name}");
    }
});

it('lets a form go to the sign-in provider of the instance, and to no other host, when the instance has one', function () {
    $load = function (?string $issuer): array {
        $issuer === null ? putenv('OIDC_ISSUER') : putenv("OIDC_ISSUER={$issuer}");
        unset($_ENV['OIDC_ISSUER'], $_SERVER['OIDC_ISSUER']);

        return require config_path('secure-headers.php');
    };
    $formAction = fn (): array => cspDirectives((string) $this->get('/login')->assertOk()->headers->get('Content-Security-Policy'))['form-action'] ?? [];

    try {
        config(['secure-headers' => $load('https://id.example.com/realms/knowii')]);
        expect($formAction())->toBe(["'self'", 'https://id.example.com']);

        config(['secure-headers' => $load(null)]);
        expect($formAction())->toBe(["'self'"]);
    } finally {
        putenv('OIDC_ISSUER');
    }
});

it('sends on the page of an event with a replay the same frame-src as on a lesson, with the two player hosts only (#1516)', function () {
    $c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $c['community']->id]);
    $events = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $course = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $event = EventModel::factory()->inSpace($events)->hostedBy($c['member'])->past()->withReplay('https://www.youtube.com/watch?v=dQw4w9WgXcQ')->create();
    $lesson = Page::factory()->inSpace($course)->create(['author_id' => $c['owner']->id, 'video_url' => 'https://vimeo.com/76979871', 'position' => 1]);
    $this->actingAs($c['member']);
    $slugs = ['communitySlug' => $c['community']->slug];

    $eventPage = $this->get(route('events.show', [...$slugs, 'spaceSlug' => $events->slug, 'eventSlug' => $event->slug]))->assertOk();
    $lessonPage = $this->get(route('pages.show', [...$slugs, 'spaceSlug' => $course->slug, 'pageSlug' => $lesson->slug]))->assertOk();
    $frames = fn ($response) => cspDirectives((string) $response->headers->get('Content-Security-Policy'))['frame-src'] ?? [];

    expect($frames($eventPage))->toBe($frames($lessonPage))
        ->and($frames($eventPage))->toContain(...VideoEmbed::PLAYER_HOSTS)
        ->and(array_diff($frames($eventPage), $frames($this->get('/'))))->toBe([])
        ->and($frames($eventPage))->not->toContain('https://www.youtube.com')->not->toContain('https://vimeo.com');
});

it('lets a page connect to the media server of the live rooms, and to it alone, when the instance has one (#1933)', function () {
    $headers = static function (?string $url): array {
        $before = [$_SERVER['ROOMS_URL'] ?? null, $_ENV['ROOMS_URL'] ?? null];
        try {
            $_SERVER['ROOMS_URL'] = $_ENV['ROOMS_URL'] = $url;
            $config = require config_path('secure-headers.php');
        } finally {
            [$_SERVER['ROOMS_URL'], $_ENV['ROOMS_URL']] = $before;
        }

        return [$config['csp']['connect-src']['allow'], $config['permissions-policy']];
    };
    [$without, $closed] = $headers('');
    [$with, $open] = $headers('wss://rooms.example.com/');
    [$local] = $headers('ws://localhost:3402');

    expect(array_values(array_diff($with, $without)))->toBe(['wss://rooms.example.com', 'https://rooms.example.com'])
        ->and(array_values(array_diff($local, $without)))->toBe(['ws://localhost:3402', 'http://localhost:3402'])
        // The screen of a phone stays on in a room, and a person can share a screen there
        ->and($closed['screen-wake-lock']['self'])->toBeFalse()
        ->and($open['screen-wake-lock']['self'])->toBeTrue()
        ->and($closed['display-capture']['self'])->toBeFalse()
        ->and($open['display-capture']['self'])->toBeTrue()
        ->and($open['camera']['self'])->toBeTrue()
        ->and($open['microphone']['self'])->toBeTrue();
});
