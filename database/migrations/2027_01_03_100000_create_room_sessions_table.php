<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * An event can have a live room (#1931, ADR 0092): the mark on the event, one row for each session of the room, and the people whom
 * the team removed from a session.
 *
 * An event has a room or a meeting address, never both. This check is added `NOT VALID`, then validated outside of the transaction
 * of the add, as `chat_messages_notice_check` (2026_12_18_100100): the add takes the lock of the table for a moment only. Each
 * step runs only when its result is missing, so a run that stopped goes on from there.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string ROOM_OR_ADDRESS = 'events_room_or_address_check';

    private const array CHECKS = [
        // host: the host ended it. team: the owner or an admin did. event: the event has no room any more. off: the instance has
        // no rooms any more. booked: another session needs the rooms
        'end_reason' => "end_reason IN ('host', 'team', 'no_host', 'empty', 'too_long', 'booked', 'event', 'off')",
        'end' => '(ended_at IS NULL) = (end_reason IS NULL)',
    ];

    public function up(): void
    {
        DB::transaction(static function (): void {
            if (! Schema::hasColumn('events', 'has_room')) {
                Schema::table('events', static function (Blueprint $table): void {
                    $table->boolean('has_room')->default(false);
                });
            }
            if (! DB::table('pg_constraint')->whereRaw("conrelid = 'events'::regclass")->where('conname', self::ROOM_OR_ADDRESS)->exists()) {
                DB::statement('ALTER TABLE events ADD CONSTRAINT '.self::ROOM_OR_ADDRESS.' CHECK (NOT (has_room AND meeting_url IS NOT NULL)) NOT VALID');
            }
        });
        // No event has a room yet: the validation finds no row against the check
        DB::statement('ALTER TABLE events VALIDATE CONSTRAINT '.self::ROOM_OR_ADDRESS);

        DB::transaction(static function (): void {
            if (! Schema::hasTable('room_sessions')) {
                Schema::create('room_sessions', static function (Blueprint $table): void {
                    $table->id();
                    $table->string('cuid')->unique();
                    $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
                    $table->foreignId('event_id')->index()->constrained()->cascadeOnDelete();
                    // The media server knows only this name. A room that is made again gets a new one
                    $table->string('room_name', 64)->unique();
                    $table->foreignId('opened_by_id')->nullable()->index()->constrained('users')->nullOnDelete();
                    $table->timestamp('opened_at');
                    $table->timestamp('ended_at')->nullable();
                    $table->string('end_reason', 16)->nullable();
                    // Null: at the last look, somebody was there, and somebody who can run the room
                    $table->timestamp('empty_since')->nullable();
                    $table->timestamp('without_host_since')->nullable();
                    $table->timestamps();
                });
                foreach (self::CHECKS as $name => $check) {
                    DB::statement("ALTER TABLE room_sessions ADD CONSTRAINT room_sessions_{$name}_check CHECK ({$check})");
                }
                // One open session at most for an event
                DB::statement('CREATE UNIQUE INDEX room_sessions_open_unique ON room_sessions (event_id) WHERE ended_at IS NULL');
            }
            if (! Schema::hasTable('room_session_removals')) {
                // The rows go when the session ends
                Schema::create('room_session_removals', static function (Blueprint $table): void {
                    $table->id();
                    $table->string('cuid')->unique();
                    $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
                    $table->foreignId('room_session_id')->constrained()->cascadeOnDelete();
                    $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
                    $table->timestamps();
                    $table->unique(['room_session_id', 'user_id']);
                });
            }
        });
    }

    /**
     * An event with a room has no address after this: the number of them is in the log
     */
    public function down(): void
    {
        DB::transaction(static function (): void {
            Schema::dropIfExists('room_session_removals');
            Schema::dropIfExists('room_sessions');
            Log::info('The live rooms of the events are gone', ['events_with_a_room' => DB::table('events')->where('has_room', true)->count()]);
            DB::statement('ALTER TABLE events DROP CONSTRAINT IF EXISTS '.self::ROOM_OR_ADDRESS);
            Schema::table('events', static function (Blueprint $table): void {
                $table->dropColumn('has_room');
            });
        });
    }
};
