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
 * The events that exist send nothing late: a published event whose reminder time passed gets that guard, and an event
 * with a replay link gets `replay_notified_at`. The value list is a literal: the enum changes over time, a migration must not.
 */
return new class extends Migration
{
    private const array EVENT_CHANGES = ['moved', 'details', 'cancelled', 'restored'];

    private const array KINDS = ['event_changed', 'event_reminder_24h', 'event_reminder_1h', 'event_replay', 'event_replay_yes'];

    public function up(): void
    {
        Schema::table('events', static function (Blueprint $table) {
            $table->timestampTz('reminded_24h_at')->nullable()->after('published_notified_at');
            $table->timestampTz('reminded_1h_at')->nullable()->after('reminded_24h_at');
            $table->timestampTz('replay_notified_at')->nullable()->after('reminded_1h_at');
        });

        DB::table('events')->where('starts_at', '<=', now()->addHours(24))->update(['reminded_24h_at' => now()]);
        DB::table('events')->where('starts_at', '<=', now()->addHour())->update(['reminded_1h_at' => now()]);
        DB::table('events')->whereNotNull('replay_url')->update(['replay_notified_at' => now()]);

        Schema::table('notifications', static function (Blueprint $table) {
            $table->string('event_change')->nullable();
        });
        $pdo = DB::getPdo();
        $values = implode(', ', array_map(static fn (string $value) => $pdo->quote($value), self::EVENT_CHANGES));
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_event_change_check CHECK (event_change IS NULL OR event_change IN ({$values}))");
    }

    public function down(): void
    {
        // The code before this migration does not know these kinds
        DB::table('notifications')->whereIn('kind', self::KINDS)->delete();
        DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_event_change_check');
        Schema::table('notifications', static function (Blueprint $table) {
            $table->dropColumn('event_change');
        });

        Schema::table('events', static function (Blueprint $table) {
            $table->dropColumn(['reminded_24h_at', 'reminded_1h_at', 'replay_notified_at']);
        });
    }
};
