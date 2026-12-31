<?php

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What the database holds true of the messages of a session (#1935, ADR 0103), whatever the code does, and the migration that gives a
 * message its third kind of place.
 */

function sessionMessageMigration(): object
{
    return require database_path('migrations/2027_01_14_100000_add_event_id_to_chat_messages.php');
}

/**
 * The checks of the table that are there and valid
 *
 * @return list<string>
 */
function sessionMessageChecks(): array
{
    return DB::table('pg_constraint')->whereRaw("conrelid = 'chat_messages'::regclass")->where('contype', 'c')->where('convalidated', true)
        ->where('conname', '!=', 'chat_messages_notice_check')->orderBy('conname')->pluck('conname')->all();
}

test('a message has exactly one place, and only a conversation has no threads', function (array $places, bool $isReply, ?string $check) {
    $event = Event::factory()->create();
    $space = Space::factory()->create();
    $conversation = Conversation::query()->create(['community_id' => $event->community_id]);
    $parent = ChatMessage::factory()->create();
    $ids = ['space_id' => $space->id, 'conversation_id' => $conversation->id, 'event_id' => $event->id];
    $row = [
        'cuid' => 'abc', 'community_id' => $event->community_id, 'body' => 'Hello', 'body_html' => '<p>Hello</p>',
        ...array_intersect_key($ids, array_flip($places)),
        ...($isReply ? ['parent_id' => $parent->id] : []),
    ];
    $write = fn () => DB::transaction(fn () => DB::table('chat_messages')->insert($row));

    if ($check === null) {
        $write();
        expect(DB::table('chat_messages')->where('cuid', 'abc')->exists())->toBeTrue();
    } else {
        expect($write)->toThrow(QueryException::class, $check);
    }
})->with([
    'a space' => [['space_id'], false, null],
    'a conversation' => [['conversation_id'], false, null],
    'an event' => [['event_id'], false, null],
    'a reply in a space' => [['space_id'], true, null],
    'a reply in a session' => [['event_id'], true, null],
    'a reply in a conversation' => [['conversation_id'], true, 'chat_messages_no_thread_in_conversations'],
    'nowhere' => [[], false, 'chat_messages_one_owner'],
    'a space and an event' => [['space_id', 'event_id'], false, 'chat_messages_one_owner'],
    'a conversation and an event' => [['conversation_id', 'event_id'], false, 'chat_messages_one_owner'],
    'a space and a conversation' => [['space_id', 'conversation_id'], false, 'chat_messages_one_owner'],
    'all three' => [['space_id', 'conversation_id', 'event_id'], false, 'chat_messages_one_owner'],
]);

test('the messages go with their event and its community, and stay without an author when the account goes', function () {
    [$one, $two] = [Event::factory()->create(), Event::factory()->create()];
    $author = User::factory()->create();
    $first = ChatMessage::factory()->inSessionOf($one)->create(['author_id' => $author->id]);
    ChatMessage::factory()->replyTo($first)->create();
    $other = ChatMessage::factory()->inSessionOf($two)->create();

    DB::table('users')->where('id', $author->id)->delete();
    expect($first->fresh()->author_id)->toBeNull()->and($first->fresh()->body)->toBe($first->body);

    DB::table('events')->where('id', $one->id)->delete();
    expect(ChatMessage::query()->pluck('id')->all())->toBe([$other->id]);
    DB::table('communities')->where('id', $two->community_id)->delete();
    expect(ChatMessage::query()->count())->toBe(0);
});

test('the space of a message is its chat space or the one of its event, and a direct message has none', function () {
    $event = Event::factory()->create();
    $inSpace = ChatMessage::factory()->create();
    $direct = ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => Conversation::query()->create(['community_id' => $event->community_id])->id, 'community_id' => $event->community_id]);

    expect(ChatMessage::factory()->inSessionOf($event)->create()->spaceOfPlace()?->id)->toBe($event->space_id)
        ->and($inSpace->spaceOfPlace()?->id)->toBe($inSpace->space_id)
        ->and($direct->spaceOfPlace())->toBeNull();
});

test('the migration goes down and up again, and keeps the messages of the spaces and of the conversations', function () {
    $message = ChatMessage::factory()->create();
    $new = ['chat_messages_no_thread_in_conversations', 'chat_messages_one_owner'];
    expect(sessionMessageChecks())->toBe($new);

    sessionMessageMigration()->down();
    expect(Schema::hasColumn('chat_messages', 'event_id'))->toBeFalse()
        ->and(sessionMessageChecks())->toBe(['chat_messages_one_place', 'chat_messages_threads_in_spaces']);

    sessionMessageMigration()->up();
    expect(sessionMessageChecks())->toBe($new)->and($message->fresh()->body)->toBe($message->body);
});

test('a run that stopped goes on from there', function (string $stoppedAfter) {
    sessionMessageMigration()->down();
    // What a run leaves behind when it stops after each of its steps
    foreach ([
        'the column' => 'ALTER TABLE chat_messages ADD COLUMN event_id bigint NULL',
        'the key' => 'ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_event_id_foreign FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE NOT VALID',
        'one check' => 'ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_one_owner CHECK (num_nonnulls(space_id, conversation_id, event_id) = 1) NOT VALID',
        'one old check gone' => 'ALTER TABLE chat_messages DROP CONSTRAINT chat_messages_one_place',
    ] as $step => $statement) {
        DB::statement($statement);
        if ($step === $stoppedAfter) {
            break;
        }
    }

    sessionMessageMigration()->up();
    sessionMessageMigration()->up();

    expect(sessionMessageChecks())->toBe(['chat_messages_no_thread_in_conversations', 'chat_messages_one_owner'])
        ->and(DB::table('pg_constraint')->where('conname', 'chat_messages_event_id_foreign')->value('convalidated'))->toBeTrue()
        ->and(DB::table('pg_index')->whereRaw("indexrelid = to_regclass('chat_messages_event_id_parent_id_id_index')")->value('indisvalid'))->toBeTrue();
})->with(['the column', 'the key', 'one check', 'one old check gone']);

test('the way back is refused while a message of a session exists, and changes nothing', function () {
    $message = ChatMessage::factory()->inSessionOf(Event::factory()->create())->create();

    expect(fn () => sessionMessageMigration()->down())->toThrow(RuntimeException::class, 'chat_messages holds messages of sessions')
        ->and($message->fresh()->event_id)->toBe($message->event_id)
        ->and(sessionMessageChecks())->toBe(['chat_messages_no_thread_in_conversations', 'chat_messages_one_owner']);
});

test('the migration makes a half built index again, waits a short time for each lock, and reads the statistics of the column', function () {
    ChatMessage::factory()->create();
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'chat_messages_event_id_parent_id_id_index'::regclass");
    sessionMessageMigration()->up();
    expect(DB::table('pg_index')->whereRaw("indexrelid = to_regclass('chat_messages_event_id_parent_id_id_index')")->value('indisvalid'))->toBeTrue();

    sessionMessageMigration()->down();
    $steps = [];
    DB::listen(static function (QueryExecuted $query) use (&$steps): void {
        if (preg_match('/^(alter table|set local lock_timeout)/i', $query->sql) === 1 && ! str_contains($query->sql, 'VALIDATE')) {
            $steps[] = stripos($query->sql, 'set') === 0 ? 'wait' : 'lock';
        }
    });
    sessionMessageMigration()->up();

    expect($steps)->toBe(array_merge(...array_fill(0, 6, ['wait', 'lock'])))
        ->and(DB::table('pg_stats')->where('tablename', 'chat_messages')->where('attname', 'event_id')->exists())->toBeTrue();
});
