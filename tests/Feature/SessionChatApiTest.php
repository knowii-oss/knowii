<?php

use App\ApiRoutes;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\User;
use App\Support\SessionChat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The routes of the chat of the live sessions of an event (#1935, ADR 0103). The rules: SessionChatRightsTest and SessionChatTest.
 */

beforeEach(function () {
    roomsSetUp($this);
    // The member and the moderator did not say Yes: only the host and the admins may join
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
});

/**
 * One call of a route of the chat of the event
 *
 * @param  array<string, mixed>  $input
 */
function sessionChatCall(string $method, string|User|null $reader, ?ChatMessage $message = null, string $path = '', array $input = [], ?Event $event = null): TestResponse
{
    app('auth')->forgetGuards();
    if ($reader !== null) {
        test()->actingAs($reader instanceof User ? $reader : test()->c[$reader]->fresh(), 'web');
    }

    return test()->json($method, sessionChatPath($message?->cuid, $path, $event), $input);
}

function sessionChatPath(?string $cuid = null, string $path = '', ?Event $event = null): string
{
    $event ??= test()->event;
    $params = [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid];

    return '/'.($cuid === null ? ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGES, $params) : ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE, [...$params, ApiRoutes::PARAM_MESSAGE => $cuid])).$path;
}

test('the people in the room write to each other, and everybody reads it afterwards', function () {
    $session = roomOpen();
    foreach (['host', 'admin'] as $reader) {
        roomEnter($reader);
    }
    $first = sessionChatCall('POST', 'host', input: ['body' => 'Hello **everyone**'])->assertCreated()
        ->assertJsonPath('data.author.cuid', $this->c['host']->cuid)->assertJsonPath('data.can_delete', true)->assertJsonPath('data.reply_count', 0)->assertJsonPath('data.session.cuid', $session->cuid)->json('data.cuid');
    $message = ChatMessage::query()->where('cuid', $first)->sole();
    sessionChatCall('POST', 'admin', input: ['body' => 'Hi', 'parent_cuid' => $first])->assertCreated()->assertJsonPath('data.parent_cuid', $first);
    sessionChatCall('PATCH', 'host', $message, input: ['body' => 'Hello all'])->assertOk()->assertJsonPath('data.body', 'Hello all')->assertJsonPath('data.session.cuid', $session->cuid);
    sessionChatCall('POST', 'admin', $message, '/reactions', ['emoji' => '👍'])->assertOk()->assertJsonPath('data.0.emoji', '👍');
    // At the door: the reason, and nothing is written
    sessionChatCall('POST', 'owner', input: ['body' => 'Hello'])->assertUnprocessable()->assertJsonPath('message', SessionChat::NOT_IN_THE_ROOM_MESSAGE);
    roomCall('POST', '/end', 'host')->assertSuccessful();
    sessionChatCall('POST', 'host', input: ['body' => 'Late'])->assertUnprocessable()->assertJsonPath('message', SessionChat::OVER_MESSAGE);

    // Also when the live rooms are switched off
    config()->set('features.off', ['rooms']);
    sessionChatCall('GET', 'member')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cuid', $first)->assertJsonPath('data.0.can_delete', false)->assertJsonPath('metadata.has_more', false);
    sessionChatCall('GET', 'member', $message)->assertOk()->assertJsonPath('data.reactions.0.count', 1);
    sessionChatCall('GET', 'member', $message, '/thread')->assertOk()->assertJsonPath('data.replies.0.body', 'Hi')->assertJsonPath('data.replies.0.parent_cuid', $first);
    sessionChatCall('GET', 'member', $message, '/reactions')->assertOk()->assertJsonPath('data.0.members.0.cuid', $this->c['admin']->cuid);
    sessionChatCall('DELETE', 'host', $message)->assertOk();
    sessionChatCall('GET', 'member')->assertOk()->assertJsonPath('data.0.body', null)->assertJsonPath('data.0.author', null);
});

test('nothing says to a reader who may not join that a session is open', function (string $reader) {
    $before = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id, 'created_at' => now()->subHour()]);
    $answers = fn (?ChatMessage $message): array => array_map(static fn (array $call): array => [$call[0], ($answer = sessionChatCall($call[0], $reader, $message ?? tap(new ChatMessage)->forceFill(['cuid' => 'nothinghere']), $call[1], $call[2]))->status(), $answer->json('message')], [
        ['GET', '', []], ['GET', '/thread', []], ['GET', '/reactions', []], ['PATCH', '', ['body' => 'Changed']], ['DELETE', '', ['ground' => 'policy_spam']], ['POST', '/reactions', ['emoji' => '👍']],
    ]);
    $write = fn (): array => [($answer = sessionChatCall('POST', $reader, input: ['body' => 'Hello']))->status(), $answer->json('message')];
    $closed = [sessionChatCall('GET', $reader)->json(), $write(), sessionChatCount($reader)];

    roomOpen();
    roomEnter('host');
    $now = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id]);
    ChatMessage::factory()->replyTo($now)->create(['author_id' => $this->c['host']->id]);

    expect([sessionChatCall('GET', $reader)->json(), $write(), sessionChatCount($reader)])->toBe($closed)
        ->and($answers($now))->toBe($answers(null))
        ->and(array_column($answers($now), 1))->each->toBe(404);
    // The cursor of a hidden message is the one of no message, and nothing newer is there
    foreach (['before', 'after', 'start'] as $cursor) {
        expect(test()->getJson(sessionChatPath().'?'.$cursor.'='.$now->cuid)->json())->toBe(test()->getJson(sessionChatPath().'?'.$cursor.'=nothinghere')->json());
    }
    expect(test()->getJson(sessionChatPath().'?start=first')->json('metadata'))->toBe(['has_more' => false, 'has_newer' => false]);
    sessionChatCall('GET', $reader, $before)->assertOk();
    sessionChatCall('GET', 'admin')->assertOk()->assertJsonCount(2, 'data');

    // Everybody reads it as soon as the session is over
    roomCall('POST', '/end', 'host')->assertSuccessful();
    sessionChatCall('GET', $reader)->assertOk()->assertJsonCount(2, 'data');
})->with(['member', 'moderator']);

/**
 * What a read of the event says about its chat
 */
function sessionChatCount(string $reader): mixed
{
    app('auth')->forgetGuards();
    test()->actingAs(test()->c[$reader]->fresh(), 'web');

    return test()->getJson(Str::beforeLast(sessionChatPath(), '/'))->assertOk()->json('data.chat_count');
}

test('each message names its session, and the event counts the messages that the reader reads', function () {
    $write = fn (): ChatMessage => ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id]);
    expect(sessionChatCount('member'))->toBe(0);
    $first = roomOpen();
    $message = $write();
    ChatMessage::factory()->replyTo($message)->create();
    $write()->update(['deleted_at' => now()]);
    $this->travel(1)->minutes();
    roomCall('POST', '/end', 'host')->assertSuccessful();
    $second = roomOpen();
    $now = $write();

    // The member may not join: no session, no message and no number of now
    expect(sessionChatCount('member'))->toBe(2)->and(sessionChatCount('admin'))->toBe(3);
    expect(sessionChatCall('GET', 'member')->json('data.*.session.cuid'))->toBe([$first->cuid, $first->cuid])
        ->and(sessionChatCall('GET', 'admin')->json('data.*.session.cuid'))->toBe([$first->cuid, $first->cuid, $second->cuid])
        ->and(sessionChatCall('GET', 'member', $message, '/thread')->json('data.replies.0.session.cuid'))->toBe($first->cuid)
        ->and(sessionChatCall('GET', 'admin', $now)->json('data.session'))->toBe(['cuid' => $second->cuid, 'opened_at' => $second->opened_at->toJSON()]);
    roomCall('POST', '/end', 'host')->assertSuccessful();
    expect(sessionChatCount('member'))->toBe(3);

    // In a public space too, a person who is not a member gets no number. A token needs the ability of the chat
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Public]);
    expect(sessionChatCount('outsider'))->toBeNull()->and(SessionChat::countFor($this->c['outsider'], $this->event))->toBeNull();
    foreach ([['events:read', null], ['chat:read', 3]] as [$ability, $count]) {
        Sanctum::actingAs($this->c['member'], ['events:read', $ability]);
        expect($this->getJson(Str::beforeLast(sessionChatPath(), '/'))->assertOk()->json('data.chat_count'))->toBe($count);
    }
});

test('a visitor and a person who is not a member get no chat, also in a public space', function () {
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Public]);
    $message = ChatMessage::factory()->inSessionOf($this->event)->create();

    foreach ([['GET', null, ''], ['GET', $message, ''], ['GET', $message, '/thread'], ['GET', $message, '/reactions'], ['DELETE', $message, '']] as [$method, $item, $path]) {
        sessionChatCall($method, null, $item, $path)->assertUnauthorized();
        sessionChatCall($method, 'outsider', $item, $path)->assertNotFound();
    }
});

test('a message is found in its own event only', function () {
    $other = Event::factory()->inSpace($this->space)->create();
    $message = ChatMessage::factory()->inSessionOf($other)->create(['author_id' => $this->c['owner']->id]);
    $inSpace = ChatMessage::factory()->create();

    sessionChatCall('GET', 'owner', $message, event: $other)->assertOk();
    foreach ([$message, $inSpace] as $wrong) {
        foreach (['GET', 'DELETE'] as $method) {
            sessionChatCall($method, 'owner', $wrong)->assertNotFound();
        }
    }
    // Nor through the chat of the space
    $this->getJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MESSAGE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_MESSAGE => $message->cuid]))->assertNotFound();
});

test('the list pages back with a cursor, and a thread starts at a first-level message', function () {
    $messages = ChatMessage::factory()->inSessionOf($this->event)->count(52)->create();
    $reply = ChatMessage::factory()->replyTo($messages[0])->create();

    $newest = sessionChatCall('GET', 'member')->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('metadata.has_more', true);
    $older = test()->getJson(sessionChatPath().'?before='.$newest->json('data.0.cuid'))->assertOk();
    expect($older->json('data.*.cuid'))->toBe($messages->take(2)->pluck('cuid')->all())->and($older->json('metadata.has_more'))->toBeFalse();
    sessionChatCall('GET', 'member', $reply, '/thread')->assertUnprocessable();
});

test('the list reads on from the first message, from a message and after one', function () {
    $messages = ChatMessage::factory()->inSessionOf($this->event)->count(105)->create()->pluck('cuid');
    $read = function (string $query): array {
        $answer = sessionChatCall('GET', 'member')->assertOk() ? test()->getJson(sessionChatPath().$query)->assertOk() : null;

        return [$answer?->json('data.*.cuid'), $answer?->json('metadata.has_more'), $answer?->json('metadata.has_newer')];
    };

    expect($read('?start=first'))->toBe([$messages->take(50)->all(), false, true])
        ->and($read('?after='.$messages[49]))->toBe([$messages->slice(50, 50)->values()->all(), true, true])
        ->and($read('?after='.$messages[99]))->toBe([$messages->slice(100)->values()->all(), true, false])
        ->and($read('?start='.$messages[60]))->toBe([$messages->slice(60)->take(50)->values()->all(), true, false])
        ->and($read('?before='.$messages[55]))->toBe([$messages->slice(5, 50)->values()->all(), true, true])
        ->and($read(''))->toBe([$messages->slice(55)->values()->all(), true, false])
        ->and($read('?start=nothinghere'))->toBe([[], false, false]);
});

test('a token needs the abilities of the chat', function () {
    $message = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id]);
    $status = function (string $ability, string $method, string $path) use ($message): int {
        Sanctum::actingAs($this->c['host'], [$ability]);

        return $this->json($method, sessionChatPath($message->cuid, $path), ['emoji' => '👍', 'body' => 'Changed'])->status();
    };

    foreach ([['GET', ''], ['GET', '/thread'], ['GET', '/reactions']] as [$method, $path]) {
        expect($status('chat:read', $method, $path))->toBe(200)->and($status('chat:write', $method, $path))->toBe(403)->and($status('events:read', $method, $path))->toBe(403);
    }
    // No session is open
    foreach ([['PATCH', ''], ['POST', '/reactions']] as [$method, $path]) {
        expect($status('chat:write', $method, $path))->toBe(422)->and($status('chat:read', $method, $path))->toBe(403)->and($status('rooms:join', $method, $path))->toBe(403);
    }
});

test('a message, an edit and a reaction have the limits of a chat space', function (string $method, string $path, string $limiter) {
    $route = Route::getRoutes()->match(Request::create($path === 'list' ? sessionChatPath() : sessionChatPath('abc', $path), $method));

    expect($route->gatherMiddleware())->toContain($limiter);
})->with([
    'a message' => ['POST', 'list', 'throttle:messages'],
    'an edit' => ['PATCH', '', 'throttle:messages'],
    'a reaction' => ['POST', '/reactions', 'throttle:reactions'],
]);
