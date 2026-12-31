<?php

use App\Actions\Notifications\LevelTwoFanOut;
use App\ApiRoutes;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\NotificationSpaceLevel;
use App\Models\User;
use App\Support\ItemAddress;
use App\Support\NotificationAccess;
use App\Support\NotificationItem;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailItems;
use App\Support\NotificationMailWords;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * A mention in the chat of a session (#1935, ADR 0103) is its only notification: for a member who may join and is not in the room. The
 * event is for the ones who said Yes: the member and "other" did, the moderator did not.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going, 'title' => 'Weekly review']);
    foreach (['member', 'other'] as $reader) {
        EventAnswer::factory()->to($this->event)->of($this->c[$reader])->yes()->create();
    }
    roomOpen();
    foreach (['host', 'other'] as $reader) {
        roomEnter($reader);
    }
    // The host names all of them
    $this->write = fn (?ChatMessage $parent = null): ChatMessage => app(CreatesChatMessages::class)->create($this->c['host']->fresh(), $this->event->fresh(), [
        'body' => 'Come in '.implode(' ', array_map(fn (string $reader): string => '@'.$this->c[$reader]->username, ['member', 'other', 'moderator', 'admin', 'host'])), 'parent_cuid' => $parent?->cuid,
    ]);
});

/**
 * Who has a line, with its kind
 *
 * @return array<string, string>
 */
function sessionChatLines(): array
{
    $lines = [];
    foreach (Notification::query()->orderBy('id')->get() as $line) {
        $lines[array_find_key(test()->c, static fn ($account): bool => $account instanceof User && $account->id === $line->user_id)] = $line->kind->value;
    }
    ksort($lines);

    return $lines;
}

test('a mention tells the members who may join and are not in the room, and nobody else', function () {
    // An events space tells everybody about new content by default: a message is not new content
    $message = ($this->write)();
    expect(sessionChatLines())->toBe(['admin' => 'mention', 'member' => 'mention'])
        ->and($message->mentions()->count())->toBe(3);

    ($this->write)($message);
    expect(Notification::query()->where('kind', '!=', KnowiiNotificationKind::Mention)->count())->toBe(0);
});

test('without an answer of the media server, the people with a place in the session count as there', function () {
    $message = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id]);
    foreach (['member', 'other'] as $reader) {
        $message->mentions()->create(['community_id' => $message->community_id, 'user_id' => $this->c[$reader]->id]);
    }
    $this->media->fail();
    app(Notifies::class)->deliver($message);

    expect(sessionChatLines())->toBe(['member' => 'mention']);
});

test('a member who said No since, who muted the space, or who blocked the author gets no line', function (Closure $change) {
    $message = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['host']->id]);
    $message->mentions()->create(['community_id' => $message->community_id, 'user_id' => $this->c['member']->id]);
    $change->call($this);
    app(Notifies::class)->deliver($message->fresh());

    expect(sessionChatLines())->toBe([]);
})->with([
    'No' => [fn () => $this->event->answers()->where('user_id', $this->c['member']->id)->update(['answer' => 'no'])],
    'muted' => [fn () => NotificationSpaceLevel::query()->create(['space_id' => $this->space->id, 'user_id' => $this->c['member']->id, 'level' => KnowiiSpaceNotificationLevel::None])],
    'blocked' => [fn () => DB::table('user_blocks')->insert(['blocker_id' => $this->c['member']->id, 'blocked_id' => $this->c['host']->id, 'created_at' => now()])],
]);

test('the line opens the event at the message, and goes with the access to its space', function () {
    $message = ($this->write)();
    $lines = fn (): array => $this->actingAs($this->c['member']->fresh())->getJson('/'.ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');

    expect($lines())->toHaveCount(1)
        ->and($lines()[0]['title'])->toBe('Weekly review')
        ->and($lines()[0]['space']['cuid'])->toBe($this->space->cuid)
        ->and($lines()[0]['target'])->toMatchArray(['chat_message_cuid' => $message->cuid, 'thread_cuid' => null, 'event_cuid' => $this->event->cuid, 'event_slug' => $this->event->slug]);

    $this->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    expect(NotificationAccess::prune(Notification::query()->where('user_id', $this->c['member']->id)))->toBe(1);
});

test('a message of a session has a space, no thread and no line of level 2', function () {
    $first = ChatMessage::factory()->inSessionOf($this->event)->create();
    $reply = ChatMessage::factory()->replyTo($first)->create();

    foreach ([$first, $reply] as $message) {
        expect(NotificationItem::spaceOf($message)?->id)->toBe($this->space->id)
            ->and(NotificationItem::threadOf($message))->toBeNull()
            ->and(app(LevelTwoFanOut::class)->kindOf($message))->toBeNull();
    }
});

test('the email about a mention names the event, opens it at the message and asks for no answer', function () {
    $message = ($this->write)();
    $content = NotificationMailItems::choose($this->c['member']->fresh(), new NotificationMailChoices('UTC'), CarbonImmutable::now(), 0, false);

    expect($content->items)->toHaveCount(1);
    $item = $content->items[0];
    expect($item->title)->toBe('Weekly review')
        ->and($item->quoted)->toBeNull()
        ->and($item->space->id)->toBe($this->space->id)
        ->and(NotificationMailWords::answer($item))->toBeNull()
        ->and(ItemAddress::forMail($item->item, $item->community, $item->space, $item->page))
        ->toBe(route('events.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'eventSlug' => $this->event->slug]).'?message='.$message->cuid.'#message-'.$message->cuid);
});
