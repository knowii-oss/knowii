<?php

use App\ApiRoutes;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ChatMessage;
use App\Models\EventAnswer;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * Each address that tells of an event says the same to a reader who may not join, with an open session and without one (#1935, ADR 0103)
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    $this->c['yes'] = $this->c['other'];
    EventAnswer::factory()->to($this->event)->of($this->c['yes'])->yes()->create();
    EventAnswer::factory()->to($this->event)->of($this->c['member'])->create(['answer' => KnowiiEventAnswer::No]);
    roomOpen();
    $this->before = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['member']->id]);
    ChatMessage::factory()->replyTo($this->before)->create(['author_id' => $this->c['host']->id]);
    roomCall('POST', '/end', 'host')->assertSuccessful();
    $this->travel(5)->minutes();
});

/**
 * What each address answers to this reader
 *
 * @param  list<string>|null  $abilities  An API token with these abilities. Null: the session of a browser
 * @return array<string, array{int, string}>
 */
function silenceAnswers(?string $reader, ?array $abilities = null): array
{
    $event = test()->event->fresh();
    $path = static fn (string $route): string => '/'.ApiRoutes::path($route, array_filter([
        ApiRoutes::PARAM_COMMUNITY => $event->community->cuid,
        ApiRoutes::PARAM_SPACE => str_contains($route, '{'.ApiRoutes::PARAM_SPACE.'}') ? $event->space->cuid : null,
        ApiRoutes::PARAM_EVENT => str_contains($route, '{'.ApiRoutes::PARAM_EVENT.'}') ? $event->cuid : null,
        ApiRoutes::PARAM_MESSAGE => str_contains($route, '{'.ApiRoutes::PARAM_MESSAGE.'}') ? test()->before->cuid : null,
    ], static fn (?string $value): bool => $value !== null));
    $page = "/community/{$event->community->slug}/space/{$event->space->slug}";
    $addresses = [
        ...array_map($path, [
            ApiRoutes::COMMUNITY_SPACE_EVENT, ApiRoutes::COMMUNITY_SPACE_EVENTS, ApiRoutes::COMMUNITY_EVENTS, ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE,
            ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGES, ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE, ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE_THREAD, ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM,
            ApiRoutes::COMMUNITY_SPACE_EVENT_ANSWERS,
        ]),
        '/api/v1/user/events',
        ...($abilities === null ? [$page, "{$page}/event/{$event->slug}", '/events'] : []),
    ];
    $version = (string) app(HandleInertiaRequests::class)->version(request());
    $answers = [];
    foreach ($addresses as $address) {
        app('auth')->forgetGuards();
        if ($reader !== null) {
            $user = User::query()->findOrFail(test()->c[$reader]->id);
            $abilities === null ? test()->actingAs($user, 'web') : Sanctum::actingAs($user, $abilities);
        }
        $answer = str_starts_with($address, '/api/') ? test()->getJson($address) : test()->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version]);
        // Without what is new in each answer
        $answers[$address] = [$answer->status(), (string) preg_replace(['/"csrf_token":"[^"]*"/', '/DTSTAMP:\S+/'], '', (string) $answer->getContent())];
    }

    return $answers;
}

test('each address says the same with an open session and without one', function (?string $reader, bool $isPublic, ?array $abilities) {
    if ($isPublic) {
        $this->space->update(['visibility' => KnowiiSpaceVisibility::Public]);
    }
    $closed = silenceAnswers($reader, $abilities);
    if ($reader === 'member') {
        $event = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
        // The messages of the session of before
        expect($closed[$event][0])->toBe(200)->and($closed[$event][1])->toContain('"chat_count":'.($abilities === ['events:read'] ? 'null' : '2'));
    }
    $session = roomOpen();
    foreach (['host', 'yes'] as $person) {
        roomEnter($person);
    }
    $now = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id]);
    ChatMessage::factory()->replyTo($now)->create(['author_id' => $this->c['yes']->id]);

    $open = silenceAnswers($reader, $abilities);
    foreach ($closed as $address => $answer) {
        expect($open[$address])->toBe($answer, $address)
            ->and(str_contains($open[$address][1], $session->cuid))->toBeFalse("{$address} names the session")
            ->and(str_contains($open[$address][1], $now->cuid))->toBeFalse("{$address} names a message");
    }
})->with([
    'a member who said No' => ['member', false, null],
    'a member who said No, in a public space' => ['member', true, null],
    'a moderator' => ['moderator', false, null],
    'a person who is not a member' => ['outsider', false, null],
    'a person who is not a member, in a public space' => ['outsider', true, null],
    'a visitor' => [null, true, null],
    'a token with the chat' => ['member', false, ['events:read', 'chat:read']],
    'a token without the chat' => ['member', false, ['events:read']],
]);
