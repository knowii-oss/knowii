<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A second film of an event (#1941): the people who run it look at the new one, while the members keep the one of now */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replays', static function (Blueprint $table) {
            $table->boolean('is_next')->default(false);
            $table->dropUnique(['event_id']);
            $table->unique(['event_id', 'is_next']);
        });
        // Nobody but the team sees it, and it says from the start what it is made from
        DB::statement("ALTER TABLE replays ADD CONSTRAINT replays_next_check CHECK (NOT is_next
            OR (source IS NOT DISTINCT FROM 'recording' AND recordings IS NOT NULL AND published_at IS NULL AND taken_out_at IS NULL))");
        // A deleted account has the same mark in both films of an event, and it says nothing about who that was (DeleteUser)
        Schema::table('replay_people', static fn (Blueprint $table) => $table->char('gone', 32)->nullable());
        // The line about a newer film is beside the one about the replay of now. WARNING: aligned with FilmMessages::KEY_OF_REQUESTS and KEY_OF_NEXT
        DB::statement('DROP INDEX notifications_event_unique');
        DB::statement("CREATE UNIQUE INDEX notifications_event_unique ON notifications (user_id, kind, event_id, (dedupe_key LIKE 'event\_recording:requests:%'), (dedupe_key LIKE 'event\_recording:next:%')) WHERE event_id IS NOT NULL");
    }

    public function down(): void
    {
        DB::table('notifications')->where('dedupe_key', 'like', 'event_recording:next:%')->delete();
        DB::statement('DROP INDEX notifications_event_unique');
        DB::statement("CREATE UNIQUE INDEX notifications_event_unique ON notifications (user_id, kind, event_id, (dedupe_key LIKE 'event\_recording:requests:%')) WHERE event_id IS NOT NULL");
        Schema::table('replay_people', static fn (Blueprint $table) => $table->dropColumn('gone'));
        DB::table('replays')->where('is_next', true)->delete();
        Schema::table('replays', static fn (Blueprint $table) => $table->dropColumn('is_next'));
        Schema::table('replays', static fn (Blueprint $table) => $table->unique('event_id'));
    }
};
