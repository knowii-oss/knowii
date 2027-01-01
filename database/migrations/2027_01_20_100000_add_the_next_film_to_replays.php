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
    }

    public function down(): void
    {
        DB::table('replays')->where('is_next', true)->delete();
        Schema::table('replays', static fn (Blueprint $table) => $table->dropColumn('is_next'));
        Schema::table('replays', static fn (Blueprint $table) => $table->unique('event_id'));
    }
};
