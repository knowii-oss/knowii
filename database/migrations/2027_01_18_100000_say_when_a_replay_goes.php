<?php

use App\Support\Films\FilmsThatGo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A replay that cannot be made again without a person who went out has a last day (#1941, ADR 0104)
 */
return new class extends Migration
{
    // WARNING: aligned with App\Enums\KnowiiFilmProblem
    private const string REASONS = "failed_reason IS NULL OR (state IN ('waiting', 'making', 'failed') AND failed_reason IN ('no_space', 'no_answer', 'no_place', 'broken', 'empty', 'expired'))";

    public function up(): void
    {
        Schema::table('replays', static function (Blueprint $table) {
            // The film is deleted then. A date that a person read stays, whatever the number of days is later
            $table->timestamp('goes_at')->nullable();
            // How many of the two messages about it the people who run the event have
            $table->unsignedSmallInteger('goes_told')->default(0);
        });
        DB::table('replays')->whereNotNull('taken_out_at')->update(['goes_at' => now()->addDays(FilmsThatGo::DAYS)]);
        self::check('replays_taken_out_check', "(taken_out_at IS NULL) = (goes_at IS NULL) AND (taken_out_at IS NULL OR (state = 'ready' AND published_at IS NULL))");
        self::check('replays_reason_check', '('.self::REASONS.") OR (state = 'failed' AND failed_reason = 'taken_out')");
    }

    public function down(): void
    {
        DB::table('replays')->where('failed_reason', 'taken_out')->update(['failed_reason' => 'expired']);
        self::check('replays_reason_check', self::REASONS);
        self::check('replays_taken_out_check', "taken_out_at IS NULL OR (state = 'ready' AND published_at IS NULL)");
        Schema::table('replays', static function (Blueprint $table) {
            $table->dropColumn(['goes_at', 'goes_told']);
        });
    }

    private static function check(string $name, string $rule): void
    {
        DB::statement("ALTER TABLE replays DROP CONSTRAINT IF EXISTS {$name}");
        DB::statement("ALTER TABLE replays ADD CONSTRAINT {$name} CHECK ({$rule})");
    }
};
