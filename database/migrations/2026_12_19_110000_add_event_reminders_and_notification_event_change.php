<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of an event for the members who answered it (#1482, ADR 0080):
 *
 * - events.reminded_24h_at, events.reminded_1h_at: each reminder is sent once. Set means sent or skipped (its time passed
 *   before the event was published, moved or published again); a move of the start sets them to null again;
 * - events.replay_notified_at: the replay is told once, when the link is added the first time;
 * - notifications.event_change: what a line of the kind `event_changed` says (moved, new place or meeting address,
 *   cancelled, back on). A code, not a text of content (ADR 0042 point 9). Null for the other kinds.
 *
 * The check is added `NOT VALID`, then validated in a step of its own, as in 2026_12_18_100100_add_notice_to_chat_messages:
 * the add takes the lock of the table for a moment only, and the validation reads the rows under a lock that lets the reads
 * and the writes of the table go on. Each step runs only when its result is missing, so a run that stopped half way goes
 * on from there.
 *
 * The events that exist send nothing late: one statement closes the open guard of a reminder whose time passed, and sets
 * `replay_notified_at` for an event that has a replay link. The value list is a literal: the enum changes over time, a
 * migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array EVENT_CHANGES = ['moved', 'details', 'cancelled', 'restored'];

    private const array KINDS = ['event_changed', 'event_reminder_24h', 'event_reminder_1h', 'event_replay', 'event_replay_yes'];

    private const array GUARDS = ['reminded_24h_at', 'reminded_1h_at', 'replay_notified_at'];

    public function up(): void
    {
        DB::transaction(static function () {
            foreach (self::GUARDS as $guard) {
                if (! Schema::hasColumn('events', $guard)) {
                    Schema::table('events', static function (Blueprint $table) use ($guard) {
                        $table->timestampTz($guard)->nullable();
                    });
                }
            }

            if (! Schema::hasColumn('notifications', 'event_change')) {
                Schema::table('notifications', static function (Blueprint $table) {
                    $table->string('event_change')->nullable();
                });
            }

            if (! DB::table('pg_constraint')->whereRaw("conrelid = 'notifications'::regclass")->where('conname', 'notifications_event_change_check')->exists()) {
                $pdo = DB::getPdo();
                $values = implode(', ', array_map(static fn (string $value) => $pdo->quote($value), self::EVENT_CHANGES));
                DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_event_change_check CHECK (event_change IS NULL OR event_change IN ({$values})) NOT VALID");
            }
        });

        // Every row holds a null code: the validation finds no row against the check
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_event_change_check');

        // One statement, only for the guards that are still open
        $now = now();
        DB::update(
            'UPDATE events SET
                reminded_24h_at = CASE WHEN reminded_24h_at IS NULL AND starts_at <= ? THEN ? ELSE reminded_24h_at END,
                reminded_1h_at = CASE WHEN reminded_1h_at IS NULL AND starts_at <= ? THEN ? ELSE reminded_1h_at END,
                replay_notified_at = CASE WHEN replay_notified_at IS NULL AND replay_url IS NOT NULL THEN ? ELSE replay_notified_at END
            WHERE (reminded_24h_at IS NULL AND starts_at <= ?) OR (reminded_1h_at IS NULL AND starts_at <= ?) OR (replay_notified_at IS NULL AND replay_url IS NOT NULL)',
            [$now->copy()->addHours(24), $now, $now->copy()->addHour(), $now, $now, $now->copy()->addHours(24), $now->copy()->addHour()],
        );
    }

    public function down(): void
    {
        // The code before this migration does not know these kinds
        DB::table('notifications')->whereIn('kind', self::KINDS)->delete();
        DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_event_change_check');
        if (Schema::hasColumn('notifications', 'event_change')) {
            Schema::table('notifications', static function (Blueprint $table) {
                $table->dropColumn('event_change');
            });
        }

        Schema::table('events', static function (Blueprint $table) {
            $table->dropColumn(self::GUARDS);
        });
    }
};
