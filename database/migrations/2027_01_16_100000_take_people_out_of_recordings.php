<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Take me out" (#1941, ADR 0104): a yes that does not count any more, and a replay that cannot be made again without the person
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recording_people', static function (Blueprint $table) {
            // To the millisecond, as `agreed_at`: a yes from before this moment does not count, one that comes later does
            $table->timestamp('taken_out_at', 3)->nullable();
            $table->boolean('taken_out_by_team')->default(false);
        });
        Schema::table('replays', static function (Blueprint $table) {
            // The film still shows a person who was taken out at this moment, and it cannot be made again
            $table->timestamp('taken_out_at')->nullable();
        });
        DB::statement("ALTER TABLE replays ADD CONSTRAINT replays_taken_out_check CHECK (taken_out_at IS NULL OR (state = 'ready' AND published_at IS NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE replays DROP CONSTRAINT IF EXISTS replays_taken_out_check');
        Schema::table('replays', static function (Blueprint $table) {
            $table->dropColumn('taken_out_at');
        });
        Schema::table('recording_people', static function (Blueprint $table) {
            $table->dropColumn(['taken_out_at', 'taken_out_by_team']);
        });
    }
};
