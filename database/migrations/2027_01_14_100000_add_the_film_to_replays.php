<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the film of a recorded session is, from the end of the session until it is stored (#1939): App\Support\Films\FilmMaking writes it.
 * And where each recording begins in the film, and when a no came in while it ran
 */
return new class extends Migration
{
    private const array CHECKS = [
        'progress' => "progress IS NULL OR (state = 'making' AND progress <= 100)",
        // WARNING: aligned with App\Enums\KnowiiFilmProblem
        'reason' => "failed_reason IS NULL OR (state IN ('waiting', 'making', 'failed') AND failed_reason IN ('no_space', 'no_answer', 'no_place', 'broken', 'empty', 'expired'))",
        'work' => "state = 'making' OR num_nonnulls(work_path, work_sum) = 0",
    ];

    public function up(): void
    {
        Schema::table('replays', static function (Blueprint $table) {
            $table->unsignedSmallInteger('progress')->nullable();
            $table->string('failed_reason', 16)->nullable();
            // What the film is made from, and the sum of the order as the film maker counts it
            $table->string('work_order', 64)->nullable();
            $table->string('work_sum', 64)->nullable();
            $table->string('work_path')->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->timestamp('waiting_since')->nullable();
            $table->timestamp('next_try_at')->nullable();
            $table->unsignedBigInteger('missing_ms')->nullable();
        });
        foreach (self::CHECKS as $name => $check) {
            DB::statement("ALTER TABLE replays ADD CONSTRAINT replays_{$name}_check CHECK ({$check})");
        }
        Schema::table('recordings', static function (Blueprint $table) {
            $table->unsignedBigInteger('film_from_ms')->nullable();
            // When each no came in and when the recorder had it, until the files are checked. No name
            $table->jsonb('noes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recordings', static function (Blueprint $table) {
            $table->dropColumn(['film_from_ms', 'noes']);
        });
        foreach (array_keys(self::CHECKS) as $name) {
            DB::statement("ALTER TABLE replays DROP CONSTRAINT replays_{$name}_check");
        }
        Schema::table('replays', static function (Blueprint $table) {
            $table->dropColumn(['progress', 'failed_reason', 'work_order', 'work_sum', 'work_path', 'tries', 'waiting_since', 'next_try_at', 'missing_ms']);
        });
    }
};
