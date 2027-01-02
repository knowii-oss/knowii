<?php

use App\Actions\Programs\ProgramInputRules;
use App\Support\Landing;
use App\Support\TextKey;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * The OpenAPI document that Scramble generates (served on /docs/api). The document comes from the code only, and an
 * export takes seconds: the tests of this file share one export (#1740).
 *
 * @return array{paths: array<string, array<string, array<string, mixed>>>}
 */
function openApiDocument(): array
{
    /** @var array{paths: array<string, array<string, array<string, mixed>>>}|null $cached */
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $path = tempnam(sys_get_temp_dir(), 'openapi');
    test()->artisan('scramble:export', ['--path' => $path])->assertSuccessful();
    /** @var array{paths: array<string, array<string, array<string, mixed>>>} $document */
    $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    unlink($path);

    return $cached = $document;
}

/**
 * The API routes of the application, as "METHOD /path" relative to /api (the server URL of the document).
 *
 * @return list<string>
 */
function applicationApiRoutes(): array
{
    $routes = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        $uri = $route->uri();
        // Sanctum's CSRF cookie route is not part of the documented API
        if (! str_starts_with($uri, 'api/') || $uri === 'api/v1/csrf-cookie') {
            continue;
        }
        foreach ($route->methods() as $method) {
            if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                continue;
            }
            $routes[] = $method.' '.substr($uri, strlen('api'));
        }
    }

    return $routes;
}

test('the OpenAPI document describes every API route', function () {
    $document = openApiDocument();

    $documented = [];
    foreach ($document['paths'] as $path => $operations) {
        foreach (array_keys($operations) as $method) {
            $documented[] = strtoupper($method).' '.$path;
        }
    }

    $routes = applicationApiRoutes();
    expect($routes)->not->toBeEmpty()
        ->and(array_values(array_diff($routes, $documented)))->toBe([]);
});

test('every documented operation documents its success response', function () {
    foreach (openApiDocument()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            $responses = array_keys($operation['responses'] ?? []);
            $success = array_filter($responses, fn ($code) => str_starts_with((string) $code, '2'));
            expect($success)->not->toBeEmpty(strtoupper($method)." {$path} documents no success response");
        }
    }
});

test('every write operation documents its request body', function () {
    // Validation lives in the actions (ADR 0006), so a body needs #[BodyParameter] on the controller method
    // Operations that take no body at all
    $noBody = [
        'POST /v1/communities/{community}/spaces/{space}/resources/{resource}/capture',
        // Block a member (#1186): the member is in the path
        'PUT /v1/user/blocks/{userCuid}',
        // Mark a notification as read, or open it again (#1474): the notification is in the path
        'PUT /v1/notifications/{notification}/read',
        'POST /v1/notifications/{notification}/unread',
        // Mark a lesson as done (#1304): the lesson is in the path
        'PUT /v1/communities/{community}/spaces/{space}/pages/{page}/progress',
        // Publish a program (#1861): the program is in the path
        'POST /v1/communities/{community}/programs/{program}/publish',
        // Take it back to draft (#1863): the program is in the path
        'POST /v1/communities/{community}/programs/{program}/unpublish',
        // Archive it (#1868): the program is in the path
        'POST /v1/communities/{community}/programs/{program}/archive',
        // Open and close a cohort (#2062): the cohort is in the path
        'POST /v1/communities/{community}/programs/{program}/cohorts/{cohort}/open',
        'POST /v1/communities/{community}/programs/{program}/cohorts/{cohort}/close',
        // "No, thank you" to the kept place of the caller (#2063)
        'POST /v1/communities/{community}/programs/{program}/cohorts/{cohort}/place/decline',
        // Start a program, mark a step, "I know this already" (#1864): the program, the step and the stage are in the path
        'PUT /v1/communities/{community}/programs/{program}/enrolment',
        'PUT /v1/communities/{community}/programs/{program}/steps/{step}/mark',
        'PUT /v1/communities/{community}/programs/{program}/stages/{stage}/marks',
        // "I have the result", and a program from a course (#1865): the stage and the course are in the path
        'PUT /v1/communities/{community}/programs/{program}/stages/{stage}/result',
        'POST /v1/communities/{community}/programs/from-course/{course}',
        // A free preview, and the own mark on it (#1881): the page is in the path
        'PUT /v1/communities/{community}/spaces/{space}/pages/{page}/free-preview',
        'PUT /v1/communities/{community}/free-previews/{previewPage}/done',
        // Turn the comments of a lesson off (#1440): the page is in the path
        'PUT /v1/communities/{community}/spaces/{space}/pages/{page}/comments-closed',
        // Join an open community (#1486): the person is the signed-in account, the community is in the path
        'POST /v1/communities/{community}/membership',
        // Follow or mute a thread (#1475): the thread is in the path
        'PUT /v1/communities/{community}/spaces/{space}/posts/{post}/follow',
        'PUT /v1/communities/{community}/spaces/{space}/posts/{post}/mute',
        'PUT /v1/communities/{community}/spaces/{space}/messages/{message}/follow',
        'PUT /v1/communities/{community}/spaces/{space}/messages/{message}/mute',
        // Visit a space (#1476): the space is in the path
        'PUT /v1/communities/{community}/spaces/{space}/visit',
        // Duplicate an event (#1513): the event is in the path
        'POST /v1/communities/{community}/spaces/{space}/events/{event}/duplicate',
        // Open and end the live room of an event, and get a place in it (#1931): the event is in the path, the person is the account
        'POST /v1/communities/{community}/spaces/{space}/events/{event}/room/sessions',
        'POST /v1/communities/{community}/spaces/{space}/events/{event}/room/end',
        'POST /v1/communities/{community}/spaces/{space}/events/{event}/room/place',
        // Record the live room, or "Not this time" (#1939): the event is in the path
        'POST /v1/communities/{community}/spaces/{space}/events/{event}/room/recording',
        'POST /v1/communities/{community}/spaces/{space}/events/{event}/room/recording/skip',
        // Send the link of a change of the email address again (#1706): the change waits on the account
        'POST /v1/user/email-change/resend',
        // Send a preview of invitations from a file (#1390): the import is in the path
        'POST /v1/communities/{community}/invitation-imports/{invitationImport}/confirm',
        // Join through an invite link (#1391): the person is the signed-in account, the link is in the path
        'POST /v1/invite-links/{inviteLinkToken}/membership',
        // Stop the notification email about a community (#1393): the community is in the path
        'PUT /v1/communities/{community}/email-stop',
        // Let nobody new join for 7 days (#1910): the length is fixed, the community is in the path
        'PUT /v1/communities/{community}/join-pause',
    ];
    $withoutBody = [];
    foreach (openApiDocument()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            $name = strtoupper($method).' '.$path;
            if (in_array($method, ['post', 'put', 'patch'], true) && empty($operation['requestBody']) && ! in_array($name, $noBody, true)) {
                $withoutBody[] = $name;
            }
        }
    }

    expect($withoutBody)->toBe([]);
});

test('the older endpoints document their required body fields', function (string $path, array $required) {
    $schema = openApiDocument()['paths'][$path]['post']['requestBody']['content']['application/json']['schema'] ?? [];

    expect($schema['required'] ?? [])->toEqualCanonicalizing($required);
})->with([
    'communities' => ['/v1/communities', ['name', 'visibility']],
    'resources' => ['/v1/communities/{community}/spaces/{space}/resources', ['url', 'level']],
    'username availability' => ['/v1/users/is-username-available', ['usernameToCheck']],
    'newsletter' => ['/v1/newsletter', ['email', 'turnstileToken']],
]);

test('the path of a program is documented: its shape, and the 409 with the program of now (#1861)', function () {
    $paths = openApiDocument()['paths'];
    $one = $paths['/v1/communities/{community}/programs/{program}'] ?? [];
    $path = $paths['/v1/communities/{community}/programs/{program}/path']['put'] ?? [];
    $schema = $path['requestBody']['content']['application/json']['schema'] ?? [];
    $step = $schema['properties']['stages']['items']['properties']['steps']['items']['properties'] ?? [];

    expect($one)->toHaveKeys(['get', 'patch', 'delete'])
        ->and($schema['required'] ?? [])->toBe(['stages'])
        ->and(array_keys($step))->toBe(['cuid', 'target', 'title', 'minutes', 'required', 'only_if'])
        ->and($path['responses']['409']['content']['application/json']['schema']['properties']['data']['$ref'] ?? null)->toBe('#/components/schemas/ProgramResource')
        ->and($one['patch']['responses']['409']['content']['application/json']['schema']['properties']['data']['$ref'] ?? null)->toBe('#/components/schemas/ProgramResource');
});

test('the routes of the programs document their refusals (#1861)', function (string $path, string $method, array $codes, array $withErrors) {
    $responses = openApiDocument()['paths']['/v1/communities/{community}/programs'.$path][$method]['responses'] ?? [];

    expect(array_values(array_intersect(array_map(intval(...), array_keys($responses)), [400, 403, 409, 422])))->toEqualCanonicalizing($codes);
    foreach ($withErrors as $code) {
        expect($responses[$code]['content']['application/json']['schema']['properties'] ?? [])->toHaveKey('errors');
    }
})->with([
    'list' => ['', 'get', [403], []],
    'create' => ['', 'post', [400, 403, 422], [400]],
    'read' => ['/{program}', 'get', [403], []],
    'change' => ['/{program}', 'patch', [400, 403, 409, 422], [400, 422]],
    'delete' => ['/{program}', 'delete', [403, 409], []],
    'save the path' => ['/{program}/path', 'put', [400, 403, 409, 422], [400, 422]],
    'publish' => ['/{program}/publish', 'post', [400, 403, 409, 422], [400, 422]],
    'back to draft' => ['/{program}/unpublish', 'post', [403, 409], []],
]);

test('a new space documents the number of the plan and the most of the platform (#1910)', function () {
    $responses = openApiDocument()['paths']['/v1/communities/{community}/spaces']['post']['responses'] ?? [];

    expect($responses['403']['description'] ?? '')->toContain('`limit_reached`')
        ->and($responses['422']['description'] ?? '')->toContain('the most spaces that a community can have');
});

test('a role and an invitation document the answer of a full team, and a community documents its door (#1910)', function () {
    $paths = openApiDocument()['paths'];
    foreach ([['/v1/communities/{community}/members/{member}', 'patch'], ['/v1/communities/{community}/invitations', 'post']] as [$path, $method]) {
        $answer = (string) json_encode($paths[$path][$method]['responses']['403'] ?? null);
        foreach (['no free place in the team', '`limit_reached`', '`errors.role`', '`communities:read`', '"limit_reached"', '"team"', '"role"', '"used"', '"most"', '"plan_url"'] as $words) {
            expect($answer)->toContain($words);
        }
    }
    expect($answer)->toContain('no email goes out');
    $text = static fn (string $path, string $method): string => ($paths[$path][$method]['summary'] ?? '').' '.($paths[$path][$method]['description'] ?? '');
    expect($text('/v1/communities/{community}', 'get'))->toContain('`join_policy`')->toContain('`is_full: true`')
        ->and($text('/v1/communities/{community}/membership', 'post'))->toContain('An address that is not verified is a 403')->toContain('A community that is not open, or a manager who removed you, is a 422')->not->toContain('Every other refusal');
});

test('each route that asks the plan for a live room documents it, with both reasons (#1910)', function () {
    $found = [];
    foreach (openApiDocument()['paths'] as $address => $operations) {
        foreach ($operations as $method => $operation) {
            $answer = (string) json_encode($operation['responses']['403'] ?? null);
            if (str_contains($answer, 'has no live rooms')) {
                expect($answer)->toContain('plan_required')->toContain('"not_available"');
                $found[] = $method.' '.substr($address, (int) strpos($address, '/events') + strlen('/events'));
            }
        }
    }
    sort($found);
    expect($found)->toBe(['patch /{event}', 'post ', 'post /{event}/room/sessions', 'put /{event}/state']);
});

test('each route that can make a community private documents the answer of the plan (#1910)', function () {
    $paths = openApiDocument()['paths'];
    $refusal = static fn (string $path, string $method): string => (string) json_encode($paths[$path][$method]['responses']['403'] ?? null);

    foreach ([['/v1/communities/{community}', 'visibility'], ['/v1/communities/{community}/join-policy', 'join_policy']] as [$path, $field]) {
        expect($refusal($path, 'patch'))->toContain('its plan has no private community')->toContain('"plan_required"')->toContain('"not_available"')->toContain('"'.$field.'"');
    }
    expect($refusal('/v1/communities', 'post'))->toContain('open to everybody with an account')->toContain('"not_available"')->not->toContain('plan')
        ->and($paths['/v1/communities']['post']['requestBody']['content']['application/json']['schema']['required'])->toBe(['name', 'visibility'])
        ->and($paths['/v1/communities']['post']['requestBody']['content']['application/json']['schema']['properties']['join_policy']['description'])->toContain('open');
});

test('the join routes are documented (#1486)', function () {
    $paths = openApiDocument()['paths'];

    $policy = $paths['/v1/communities/{community}/join-policy']['patch'] ?? [];
    expect($policy['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['join_policy']);

    expect($paths['/v1/communities/{community}/membership'])->toHaveKeys(['post', 'delete'])
        ->and($paths['/v1/communities/{community}/join-blocks'])->toHaveKey('get')
        ->and($paths['/v1/communities/{community}/join-blocks/{member}'])->toHaveKey('delete')
        // The pause (#1910), and its answer at the two ways in
        ->and($paths['/v1/communities/{community}/join-pause'])->toHaveKeys(['put', 'delete']);
    foreach (['/v1/communities/{community}/membership', '/v1/invite-links/{inviteLinkToken}/membership'] as $path) {
        expect((string) json_encode($paths[$path]['post']['responses']['422'] ?? null))->toContain('"joins_paused"')->toContain('"until"');
    }
});

test('the setting of new members is documented, with both fields required (#1398)', function () {
    $onboarding = openApiDocument()['paths']['/v1/communities/{community}/onboarding'] ?? [];

    expect($onboarding)->toHaveKeys(['get', 'put'])
        ->and($onboarding['put']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toEqualCanonicalizing(['access_groups', 'landing_space'])
        // The setting that the client read, optional, and the answer when it is no longer the stored one (#1824)
        ->and($onboarding['put']['requestBody']['content']['application/json']['schema']['properties']['expected']['required'] ?? [])->toEqualCanonicalizing(['access_groups', 'landing_space'])
        ->and($onboarding['put']['responses']['409']['content']['application/json']['schema']['properties']['data']['$ref'] ?? null)->toBe('#/components/schemas/OnboardingResource');
});

test('the "Getting started" card is documented, with its three states (#1398)', function () {
    $paths = openApiDocument()['paths'];
    $card = $paths['/v1/communities/{community}/getting-started'] ?? [];
    $schema = $card['patch']['requestBody']['content']['application/json']['schema'] ?? [];

    expect($card)->toHaveKeys(['get', 'patch'])
        ->and($schema['required'] ?? [])->toBe(['state'])
        ->and($schema['properties']['state']['enum'] ?? [])->toEqualCanonicalizing(['open', 'hidden', 'done'])
        ->and($paths['/v1/user/getting-started'] ?? [])->toHaveKey('get');
});

test('the settings of the notification email and its pause are documented, each field of a change optional (#1393)', function () {
    $paths = openApiDocument()['paths'];
    $settings = $paths['/v1/notifications/email-settings'] ?? [];
    $change = $settings['patch']['requestBody']['content']['application/json']['schema'] ?? [];
    $pause = $paths['/v1/notifications/email-pause'] ?? [];

    expect($settings)->toHaveKeys(['get', 'patch'])
        ->and(array_keys($change['properties'] ?? []))->toEqualCanonicalizing(['rhythm', 'quiet_hours', 'groups'])
        ->and($change['required'] ?? [])->toBe([])
        ->and(array_keys($change['properties']['quiet_hours']['properties'] ?? []))->toEqualCanonicalizing(['from', 'until'])
        ->and($change['properties']['quiet_hours']['required'] ?? [])->toBe([])
        ->and(array_keys($change['properties']['groups']['properties'] ?? []))->toEqualCanonicalizing(['replies_and_mentions', 'direct_messages', 'member_places', 'cohorts'])
        ->and($pause)->toHaveKeys(['put', 'delete'])
        ->and($pause['put']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['duration'])
        // "Stop all email from this community" names the community in its address, and takes no body
        ->and($paths['/v1/communities/{community}/email-stop'] ?? [])->toHaveKeys(['put', 'delete'])
        ->and($paths['/v1/communities/{community}/email-stop']['put'])->not->toHaveKey('requestBody');
});

test('the open join documents its optional page, and the join through an invite link takes none (#1398)', function () {
    $paths = openApiDocument()['paths'];
    $join = $paths['/v1/communities/{community}/membership']['post']['requestBody']['content']['application/json']['schema'] ?? [];

    expect($join['properties']['from']['type'] ?? null)->toBe(['string', 'null'])
        ->and($join['properties']['from']['maxLength'] ?? null)->toBe(Landing::MAX_LENGTH)
        ->and($join['required'] ?? [])->not->toContain('from')
        ->and($paths['/v1/invite-links/{inviteLinkToken}/membership']['post'])->not->toHaveKey('requestBody');
});

test('the indexing route is documented (#1487)', function () {
    $indexing = openApiDocument()['paths']['/v1/communities/{community}/indexing']['patch'] ?? [];

    expect($indexing['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['indexing_enabled']);
});

test('the follows, the levels and "I am caught up" are documented (#1475)', function () {
    $paths = openApiDocument()['paths'];
    $space = '/v1/communities/{community}/spaces/{space}';

    expect($paths[$space.'/posts/{post}/follow'])->toHaveKeys(['get', 'put', 'delete'])
        ->and($paths[$space.'/posts/{post}/mute'])->toHaveKeys(['put', 'delete'])
        ->and($paths[$space.'/messages/{message}/follow'])->toHaveKeys(['get', 'put', 'delete'])
        ->and($paths[$space.'/messages/{message}/mute'])->toHaveKeys(['put', 'delete'])
        ->and($paths[$space.'/notification-level'])->toHaveKeys(['get', 'put', 'delete'])
        ->and($paths['/v1/communities/{community}/notification-levels'])->toHaveKey('get')
        ->and($paths['/v1/notifications/caught-up'])->toHaveKey('post');

    $level = $paths[$space.'/notification-level']['put'];
    expect($level['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['level']);

    $names = array_column($paths['/v1/notifications']['get']['parameters'] ?? [], 'name');
    expect($names)->toContain('level')->toContain('state');
    $post = $paths[$space.'/posts']['post']['requestBody']['content']['application/json']['schema']['properties'] ?? [];
    expect($post)->toHaveKey('notify_now');
    $update = $paths[$space]['patch']['requestBody']['content']['application/json']['schema']['properties'] ?? [];
    expect($update)->toHaveKey('default_notification_level');
});

test('the deletes of a comment and of a post document their option and both answers (#1565)', function () {
    $paths = openApiDocument()['paths'];
    $post = '/v1/communities/{community}/spaces/{space}/posts/{post}';

    foreach ([
        $post.'/comments/{comment}' => 'delete_replies',
        '/v1/communities/{community}/spaces/{space}/resources/{resource}/comments/{comment}' => 'delete_replies',
        '/v1/communities/{community}/spaces/{space}/events/{event}/comments/{comment}' => 'delete_replies',
        '/v1/communities/{community}/spaces/{space}/pages/{page}/comments/{comment}' => 'delete_replies',
        $post => 'delete_comments',
    ] as $path => $option) {
        $operation = $paths[$path]['delete'] ?? [];
        // Scramble lists the body fields of a DELETE as parameters, like the ones of DELETE /v1/user
        expect(array_column($operation['parameters'] ?? [], 'name'))->toContain($option)
            ->and(array_keys($operation['responses'] ?? []))->toContain(200)->toContain(204);
    }
});

test('the events routes are documented with their required fields and their query parameters (#1513)', function () {
    $paths = openApiDocument()['paths'];
    $events = '/v1/communities/{community}/spaces/{space}/events';

    expect($paths[$events]['post']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toEqualCanonicalizing(['title', 'starts_at', 'ends_at', 'time_zone'])
        ->and($paths[$events.'/{event}/state']['put']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['state'])
        ->and(array_column($paths[$events]['get']['parameters'] ?? [], 'name'))->toContain('scope', 'limit', 'offset')
        ->and($paths[$events.'/{event}'])->toHaveKeys(['get', 'patch', 'delete'])
        ->and($paths[$events.'/{event}/duplicate'])->toHaveKey('post')
        ->and($paths['/v1/communities/{community}/events'])->toHaveKey('get');
});

test('the routes of the answers to events are documented, with the limit of places and the replay choice of an event (#1515)', function () {
    $paths = openApiDocument()['paths'];
    $events = '/v1/communities/{community}/spaces/{space}/events';
    $answer = $paths[$events.'/{event}/answer'] ?? [];
    $answers = $paths[$events.'/{event}/answers'] ?? [];

    expect($answer)->toHaveKeys(['get', 'put', 'delete'])
        ->and($answer['put']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['answer'])
        ->and(array_keys($answer['delete']['responses'] ?? []))->toContain(204)
        ->and($answers)->toHaveKey('get')
        ->and(array_column($answers['get']['parameters'] ?? [], 'name'))->toContain('answer', 'limit', 'offset');

    foreach ([$paths[$events]['post'], $paths[$events.'/{event}']['patch']] as $operation) {
        $properties = $operation['requestBody']['content']['application/json']['schema']['properties'] ?? [];
        expect($properties)->toHaveKeys(['capacity', 'replay_expected', 'location_visibility'])
            ->and($properties['location_visibility']['description'] ?? '')->toContain('the members who answer Yes');
    }
});

test('the change of an event documents the notes, and its delete the refusal "cancel it first" (#1516)', function () {
    $paths = openApiDocument()['paths'];
    $event = '/v1/communities/{community}/spaces/{space}/events/{event}';
    $update = $paths[$event]['patch']['requestBody']['content']['application/json']['schema']['properties'] ?? [];
    $create = $paths['/v1/communities/{community}/spaces/{space}/events']['post']['requestBody']['content']['application/json']['schema']['properties'] ?? [];

    expect($update)->toHaveKey('notes')
        ->and($update)->not->toHaveKey('replay_url')
        ->and($create)->not->toHaveKey('notes')
        ->and(array_keys($paths[$event]['delete']['responses'] ?? []))->toContain(204, 422);
});

test('the routes that book the live rooms document the next free times, and the room says when it closes (#1932)', function () {
    $paths = openApiDocument()['paths'];
    $events = '/v1/communities/{community}/spaces/{space}/events';
    $metadata = static fn (array $operation): string => (string) json_encode($operation['responses'][422]['content']['application/json']['schema']['properties']['metadata'] ?? null);

    foreach ([$paths[$events]['post'], $paths[$events.'/{event}']['patch'], $paths[$events.'/{event}/state']['put']] as $operation) {
        expect($metadata($operation))->toContain('free_starts');
    }
    expect($metadata($paths[$events.'/{event}/room/sessions']['post']))->toContain('free_from')
        ->and($paths[$events.'/{event}/room']['get']['description'] ?? '')->toContain('closes_at', 'closes_because', 'no_host', 'ended_at', 'ended_because')
        // The camera (#1933)
        ->and(json_encode($paths[$events.'/{event}/room/place']['patch']))->toContain('"camera"', '12 cameras are on')
        ->and(array_keys($paths[$events.'/{event}/room/place']['patch']['responses']))->toContain(204, 404, 422, 503);
});

test('the routes of the replay of an event are documented, with their fields and the refusal of "there is no replay" (#1936)', function () {
    $replay = openApiDocument()['paths']['/v1/communities/{community}/spaces/{space}/events/{event}/replay'] ?? [];
    $fields = $replay['patch']['requestBody']['content']['application/json']['schema']['properties'] ?? [];

    expect($replay)->toHaveKeys(['get', 'patch', 'delete'])
        ->and(($replay['get']['summary'] ?? '').($replay['get']['description'] ?? ''))->toContain('what the members read')
        ->and(array_keys($fields))->toBe(['url', 'published', 'state', 'expected_version'])
        ->and($fields['url']['description'] ?? '')->toContain('never a visitor')
        ->and(array_keys($replay['patch']['responses'] ?? []))->toContain(200, 409, 422)
        ->and(array_keys($replay['delete']['responses'] ?? []))->toContain(204, 409)
        // The version that the person saw is in the address of a removal
        ->and(array_column($replay['delete']['parameters'] ?? [], 'in', 'name')['expected_version'] ?? null)->toBe('query');
});

test('the stored film of a replay is documented as a film, whole or a part of it (#1937)', function () {
    $film = openApiDocument()['paths']['/v1/communities/{community}/spaces/{space}/events/{event}/replay/film']['get'] ?? [];

    expect(array_keys($film['responses'] ?? []))->toContain(200, 206, 403, 404, 416)
        ->and($film['responses'][206]['content'] ?? [])->toHaveKey('video/mp4')
        ->and(array_column($film['parameters'] ?? [], 'in', 'name'))->toMatchArray(['film' => 'query', 'download' => 'query']);
});

test('the four operations with a stored file document the answer of a disk that is away (#1943)', function () {
    $paths = openApiDocument()['paths'];
    $space = '/v1/communities/{community}/spaces/{space}';
    $operations = [
        $paths[$space.'/materials']['post'], $paths[$space.'/materials/{material}/download']['get'], $paths[$space.'/events/{event}/replay/film']['get'],
        array_find($paths, static fn (array $_, string $path): bool => str_contains($path, 'free-preview') && str_ends_with($path, '/materials/{material}/download'))['get'],
    ];

    foreach ($operations as $operation) {
        expect($operation['responses'][503]['description'] ?? '')->toContain('storage_unavailable');
    }
});

test('the routes of the comments of an event are documented, with their body and no reaction on the event itself (#1516)', function () {
    $paths = openApiDocument()['paths'];
    $event = '/v1/communities/{community}/spaces/{space}/events/{event}';
    $comments = $paths[$event.'/comments'] ?? [];
    $comment = $paths[$event.'/comments/{comment}'] ?? [];
    $reactions = $paths[$event.'/comments/{comment}/reactions'] ?? [];
    $body = $comments['post']['requestBody']['content']['application/json']['schema'] ?? [];

    expect($comments)->toHaveKeys(['get', 'post'])
        ->and($body['required'] ?? [])->toBe(['body'])
        ->and(array_keys($body['properties'] ?? []))->toContain('body', 'parent_cuid')
        ->and($body['properties']['body']['description'] ?? '')->toContain('anyone on the internet can read it')
        ->and(array_keys($comments['post']['responses'] ?? []))->toContain(201)
        ->and($comment)->toHaveKeys(['patch', 'delete'])
        ->and($comment['patch']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['body'])
        ->and($reactions)->toHaveKeys(['get', 'post'])
        ->and($reactions['post']['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['emoji'])
        ->and($paths)->not->toHaveKey($event.'/reactions');
});

test('the routes of the comments of a lesson are documented, with the quiz, the switch and no reaction on the lesson itself (#1440)', function () {
    $paths = openApiDocument()['paths'];
    $page = '/v1/communities/{community}/spaces/{space}/pages/{page}';
    $comments = $paths[$page.'/comments'] ?? [];
    $body = $comments['post']['requestBody']['content']['application/json']['schema'] ?? [];

    expect($comments)->toHaveKeys(['get', 'post'])
        ->and($comments['get']['description'] ?? '')->toContain('answered the quiz once')
        ->and($body['required'] ?? [])->toBe(['body'])
        ->and($body['properties']['body']['description'] ?? '')->toContain('anyone on the internet can read it')
        ->and($paths[$page.'/comments/{comment}'] ?? [])->toHaveKeys(['patch', 'delete'])
        ->and($paths[$page.'/comments/{comment}/reactions'] ?? [])->toHaveKeys(['get', 'post'])
        ->and($paths[$page.'/comments-closed'] ?? [])->toHaveKeys(['put', 'delete'])
        ->and($paths)->not->toHaveKey($page.'/reactions');
    foreach ([['/v1/communities/{community}/spaces', 'post'], ['/v1/communities/{community}/spaces/{space}', 'patch']] as [$path, $method]) {
        expect($paths[$path][$method]['requestBody']['content']['application/json']['schema']['properties'] ?? [])->toHaveKey('comments_enabled');
    }
});

test('the list of the lesson comments is documented with its views, its filter and the last comment that the person read (#1440)', function () {
    $paths = openApiDocument()['paths'];
    $base = '/v1/communities/{community}/lesson-comments';
    $settled = $paths[$base.'/{comment}/settled'] ?? [];

    expect($paths[$base]['get']['description'] ?? '')->toContain('whose author wrote again')
        ->and(array_column($paths[$base]['get']['parameters'] ?? [], 'name'))->toContain('view', 'space', 'limit', 'offset')
        ->and($settled)->toHaveKeys(['put', 'delete'])
        ->and($settled['put']['requestBody']['content']['application/json']['schema']['properties'] ?? [])->toHaveKey('last_comment');
});

test('the calendar file of an event and "Your events" are documented, the file as text/calendar with its refusals (#1515)', function () {
    $paths = openApiDocument()['paths'];
    $file = $paths['/v1/communities/{community}/spaces/{space}/events/{event}/calendar-file']['get'] ?? [];
    $mine = $paths['/v1/user/events']['get'] ?? [];

    expect(array_keys($file['responses'][200]['content'] ?? []))->toBe(['text/calendar; charset=utf-8'])
        ->and($file['responses'][200]['content']['text/calendar; charset=utf-8']['schema']['type'] ?? null)->toBe('string')
        ->and(array_keys($file['responses'][200]['headers'] ?? []))->toContain('Content-Disposition', 'X-Content-Type-Options', 'Cache-Control')
        ->and(array_keys($file['responses'] ?? []))->toContain(401, 403, 404, 422, 429)
        ->and(array_column($mine['parameters'] ?? [], 'name'))->toContain('scope', 'answer', 'limit', 'offset')
        ->and(array_keys($mine['responses'] ?? []))->toContain(200, 400, 401, 403);
});

test('"Your programs" is documented with its pages, its next step and the program that is a draft again (#1868)', function () {
    $mine = openApiDocument()['paths']['/v1/user/programs']['get'] ?? [];

    expect(array_column($mine['parameters'] ?? [], 'name'))->toContain('limit', 'offset')
        ->and(array_keys($mine['responses'] ?? []))->toContain(200, 401, 403, 404)
        ->and($mine['description'] ?? '')->toContain('`next`')->toContain('`is_here: false`')->toContain('`archived`');
});

test('the routes of the invitations from a file are documented, the upload as a multipart body with its file (#1390)', function () {
    $paths = openApiDocument()['paths'];
    $base = '/v1/communities/{community}/invitation-imports';
    $upload = $paths[$base]['post'] ?? [];
    $content = $upload['requestBody']['content'] ?? [];
    $schema = $content['multipart/form-data']['schema'] ?? ($content['application/json']['schema'] ?? []);

    expect(array_keys($paths[$base] ?? []))->toContain('get', 'post')
        ->and(array_keys($paths[$base.'/{invitationImport}'] ?? []))->toContain('get', 'delete')
        ->and($paths)->toHaveKeys([$base.'/{invitationImport}/rows', $base.'/{invitationImport}/confirm', $base.'/{invitationImport}/resend'])
        ->and(array_keys($content))->toContain('multipart/form-data')
        ->and($schema['properties']['file']['format'] ?? null)->toBe('binary')
        ->and($schema['required'] ?? [])->toContain('file')
        ->and(array_column($paths[$base.'/{invitationImport}/rows']['get']['parameters'] ?? [], 'name'))->toContain('outcome', 'limit', 'offset')
        // The confirm and the send again answer 202: the mails go out after the answer
        ->and(array_keys($paths[$base.'/{invitationImport}/confirm']['post']['responses'] ?? []))->toContain(202)->not->toContain(200)
        ->and(array_keys($paths[$base.'/{invitationImport}/resend']['post']['responses'] ?? []))->toContain(202)->not->toContain(200);
});

test('the routes of the invite links are documented, the create with its required name and the list of who joined with its paging (#1391)', function () {
    $paths = openApiDocument()['paths'];
    $base = '/v1/communities/{community}/invite-links';
    $create = $paths[$base]['post'] ?? [];

    expect(array_keys($paths[$base] ?? []))->toContain('get', 'post')
        ->and(array_keys($paths[$base.'/{inviteLink}'] ?? []))->toContain('get', 'patch', 'delete')
        ->and($create['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['name'])
        ->and(array_keys($create['requestBody']['content']['application/json']['schema']['properties'] ?? []))->toContain('name', 'active', 'expires_at', 'max_uses', 'access_groups', 'member_tags')
        ->and(array_column($paths[$base.'/{inviteLink}/uses']['get']['parameters'] ?? [], 'name'))->toContain('limit', 'offset')
        ->and(array_keys($paths['/v1/invite-links/{inviteLinkToken}'] ?? []))->toContain('get')
        ->and(array_keys($paths['/v1/invite-links/{inviteLinkToken}/membership'] ?? []))->toContain('post');
});

test('the routes of the reports are documented, the report with its required fields, its two answers and the paging of the own list (#1394)', function () {
    $paths = openApiDocument()['paths'];
    $create = $paths['/v1/communities/{community}/reports']['post'] ?? [];

    expect($create['requestBody']['content']['application/json']['schema']['required'] ?? [])->toBe(['item_kind', 'item_cuid', 'reason'])
        ->and(array_keys($create['requestBody']['content']['application/json']['schema']['properties'] ?? []))->toContain('item_kind', 'item_cuid', 'reason', 'text', 'good_faith')
        ->and(array_keys($create['responses'] ?? []))->toContain(200, 201)
        ->and(array_keys($paths['/v1/communities/{community}/reports/{report}']['delete']['responses'] ?? []))->toContain(204)
        ->and(array_column($paths['/v1/user/reports']['get']['parameters'] ?? [], 'name'))->toContain('limit', 'offset');
});

test('the deletion of a community documents the name that it needs', function () {
    $operation = openApiDocument()['paths']['/v1/communities/{community}']['delete'] ?? [];

    // Scramble lists the body fields of a DELETE as parameters, like the ones of DELETE /v1/user
    $name = collect($operation['parameters'] ?? [])->firstWhere('name', 'name');
    expect($name)->not->toBeNull()
        ->and($name['required'] ?? false)->toBeTrue()
        ->and(array_keys($operation['responses'] ?? []))->toContain(204);
});

test('the add of a member to an access group documents both answers: the member, and no body for an email address', function () {
    $operation = openApiDocument()['paths']['/v1/communities/{community}/access-groups/{accessGroup}/members']['post'] ?? [];

    // The three selectors of the body, wherever the schema of the body holds them
    $body = (string) json_encode($operation['requestBody'] ?? []);
    expect($body)->toContain('"member"')->toContain('"username"')->toContain('"email"')
        ->and(array_keys($operation['responses'] ?? []))->toContain(200)->toContain(204);
});

test('every operation documents the 429 of the limits, and every write but an upload the 413 of a large body', function () {
    $paths = openApiDocument()['paths'];
    $codes = fn (string $path, string $method) => array_keys($paths[$path][$method]['responses'] ?? []);

    expect($codes('/v1/user/online-status', 'patch'))->toContain(429, 413)
        ->and($codes('/v1/ping', 'get'))->toContain(429)->not->toContain(413)
        ->and($codes('/v1/user/avatar', 'post'))->toContain(429)->not->toContain(413);
});

test('each answer with an author says which ability a token needs for "can_open" (#1586)', function (string $path) {
    $operation = openApiDocument()['paths']['/v1'.$path]['get'] ?? [];

    expect(($operation['summary'] ?? '').' '.($operation['description'] ?? ''))->toContain('`can_open`')->toContain('`communities:read`');
})->with([
    '/communities/{community}/newest-posts',
    '/communities/{community}/spaces/{space}/posts',
    '/communities/{community}/spaces/{space}/posts/{post}',
    '/communities/{community}/spaces/{space}/posts/{post}/comments',
    '/communities/{community}/spaces/{space}/messages',
    '/communities/{community}/spaces/{space}/messages/{message}',
    '/communities/{community}/spaces/{space}/messages/{message}/thread',
    '/communities/{community}/spaces/{space}/resources',
    '/communities/{community}/spaces/{space}/resources/{resource}',
    '/communities/{community}/spaces/{space}/resources/{resource}/comments',
    '/communities/{community}/spaces/{space}/events',
    '/communities/{community}/spaces/{space}/events/{event}',
    '/communities/{community}/spaces/{space}/events/{event}/comments',
    '/communities/{community}/spaces/{space}/pages/{page}/comments',
    '/communities/{community}/conversations/{conversation}/messages',
    '/communities/{community}/events',
    '/user/events',
]);

test('each route of a feature says that it answers 404 when the instance has the feature off (#1908)', function () {
    $words = '404 when the instance has this feature off';
    $paths = openApiDocument()['paths'];
    $says = [];
    foreach ($paths as $path => $operations) {
        foreach ($operations as $method => $operation) {
            if (str_contains($operation['description'] ?? '', $words)) {
                $says[] = strtoupper($method).' /api'.$path;
                expect(array_keys($operation['responses']))->toContain(404);
            }
        }
    }
    $routes = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/') && preg_grep('/^feature:/', $route->gatherMiddleware()) !== []) {
            $routes[] = $route->methods()[0].' /'.$route->uri();
        }
    }

    expect($says)->toEqualCanonicalizing($routes)->toHaveCount(63)
        ->and($paths['/v1/features']['get']['responses'])->toHaveKey(200);
});

test('a save of a program documents each field that it takes', function (string $path, string $method, array $more) {
    $schema = openApiDocument()['paths'][$path][$method]['requestBody']['content']['application/json']['schema'] ?? [];

    expect(array_keys($schema['properties'] ?? []))->toEqualCanonicalizing([...ProgramInputRules::FIELDS, 'stages', ...$more]);
})->with([
    'a new program' => ['/v1/communities/{community}/programs', 'post', []],
    'a change' => ['/v1/communities/{community}/programs/{program}', 'patch', [ProgramInputRules::FIELD_EXPECTED_VERSION]],
]);

test('a route that saves a new text documents the key of the text, and the refusal of a used key (#1981)', function () {
    $paths = [];
    foreach (openApiDocument()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            $header = collect($operation['parameters'] ?? [])->firstWhere('name', TextKey::HEADER);
            if ($header !== null) {
                $paths[] = strtoupper($method).' '.$path;
                expect($header)->toMatchArray(['in' => 'header', 'schema' => ['type' => 'string']])->not->toHaveKey('required')
                    ->and($operation['responses'])->toHaveKey('409');
            }
        }
    }
    $routes = array_filter(RouteFacade::getRoutes()->getRoutes(), static fn (Route $route): bool => TextKey::isAmong($route->signatureParameters()));

    expect($paths)->toEqualCanonicalizing(array_map(static fn (Route $route): string => 'POST '.substr($route->uri(), strlen('api')), array_values($routes)))->toHaveCount(10);
});
