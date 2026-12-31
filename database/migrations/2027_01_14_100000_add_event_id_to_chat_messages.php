<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chat of the sessions of an event (#1935, ADR 0103): an event is the third kind of place of a message, beside a chat space and a
 * conversation. A message has exactly one of the three. Threads are for a chat space and for a session, never for a conversation.
 *
 * The table can be large, so no step holds its full lock while it reads the rows: the checks and the key are added `NOT VALID`, then
 * validated in a step of their own, and the index is built while the reads and the writes go on. A step that needs the full lock waits
 * for it 5 seconds at most, because everybody else waits behind it, and then tries again after 5 seconds, for about 2 minutes in all.
 * Each step runs only when its result is missing, so a run that stopped goes on from there; an index that it left half built goes first.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string KEY = 'chat_messages_event_id_foreign';

    private const string INDEX = 'chat_messages_event_id_parent_id_id_index';

    /**
     * The new checks. The old ones go when these are valid
     */
    private const array CHECKS = [
        'chat_messages_one_owner' => 'num_nonnulls(space_id, conversation_id, event_id) = 1',
        'chat_messages_no_thread_in_conversations' => 'parent_id IS NULL OR conversation_id IS NULL',
    ];

    private const array OLD_CHECKS = [
        'chat_messages_one_place' => 'num_nonnulls(space_id, conversation_id) = 1',
        'chat_messages_threads_in_spaces' => 'parent_id IS NULL OR space_id IS NOT NULL',
    ];

    /**
     * With the waits, less than the time that the container of the application has for its start (compose.production.yaml)
     */
    private const int TRIES = 12;

    private const int REST_SECONDS = 5;

    /**
     * The answer of PostgreSQL when `lock_timeout` is over
     */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function up(): void
    {
        if (! Schema::hasColumn('chat_messages', 'event_id')) {
            self::withTheLock(static fn () => Schema::table('chat_messages', static function (Blueprint $table) {
                $table->foreignId('event_id')->nullable();
            }));
        }
        // The messages go with their event
        if (! self::hasConstraint(self::KEY)) {
            self::withTheLock(static fn () => DB::statement('ALTER TABLE chat_messages ADD CONSTRAINT '.self::KEY.' FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE NOT VALID'));
        }
        self::addChecks(self::CHECKS);
        // Every row has a space or a conversation, and no event: the validations find no row against them
        self::validate(self::KEY, ...array_keys(self::CHECKS));

        // A test runs the steps inside its own transaction, where PostgreSQL refuses this way
        $way = DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
        $isHalfBuilt = DB::table('pg_index')->whereRaw('indexrelid = to_regclass(?)', [self::INDEX])->where('indisvalid', false)->exists();
        if ($isHalfBuilt) {
            DB::statement('DROP INDEX '.$way.'IF EXISTS '.self::INDEX);
        }
        DB::statement('CREATE INDEX '.$way.'IF NOT EXISTS '.self::INDEX.' ON chat_messages (event_id, parent_id, id) WHERE event_id IS NOT NULL');
        // PostgreSQL knows nothing of a new column until its next look at the table, and would read the messages of an event without the index
        DB::statement('ANALYZE chat_messages (event_id)');

        self::dropChecks(self::OLD_CHECKS);
    }

    /**
     * Only for a table without a message of a session: the old schema has no place for one, and this deletes no words of people
     */
    public function down(): void
    {
        if (Schema::hasColumn('chat_messages', 'event_id') && DB::table('chat_messages')->whereNotNull('event_id')->exists()) {
            throw new RuntimeException('chat_messages holds messages of sessions, and the version before has no place for them. Nothing is changed.');
        }
        self::addChecks(self::OLD_CHECKS);
        self::validate(...array_keys(self::OLD_CHECKS));
        self::dropChecks(self::CHECKS);
        if (Schema::hasColumn('chat_messages', 'event_id')) {
            // Its key and its index go with it
            self::withTheLock(static fn () => Schema::table('chat_messages', static fn (Blueprint $table) => $table->dropColumn('event_id')));
        }
    }

    /**
     * @param  array<string, string>  $checks
     */
    private static function addChecks(array $checks): void
    {
        foreach ($checks as $name => $check) {
            if (! self::hasConstraint($name)) {
                self::withTheLock(static fn () => DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT {$name} CHECK ({$check}) NOT VALID"));
            }
        }
    }

    /**
     * @param  array<string, string>  $checks
     */
    private static function dropChecks(array $checks): void
    {
        foreach (array_keys($checks) as $name) {
            self::withTheLock(static fn () => DB::statement("ALTER TABLE chat_messages DROP CONSTRAINT IF EXISTS {$name}"));
        }
    }

    /**
     * The reads and the writes of the table go on meanwhile
     */
    private static function validate(string ...$names): void
    {
        foreach ($names as $name) {
            DB::statement("ALTER TABLE chat_messages VALIDATE CONSTRAINT {$name}");
        }
    }

    private static function hasConstraint(string $name): bool
    {
        return DB::table('pg_constraint')->whereRaw("conrelid = 'chat_messages'::regclass")->where('conname', $name)->exists();
    }

    /**
     * A short step under the full lock of the table, in a transaction of its own
     */
    private static function withTheLock(Closure $step): void
    {
        for ($try = 1; ; $try++) {
            try {
                DB::transaction(static function () use ($step): void {
                    DB::statement("SET LOCAL lock_timeout = '5s'");
                    $step();
                });

                return;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== self::LOCK_NOT_AVAILABLE || $try === self::TRIES) {
                    throw $exception;
                }
                sleep(self::REST_SECONDS);
            }
        }
    }
};
