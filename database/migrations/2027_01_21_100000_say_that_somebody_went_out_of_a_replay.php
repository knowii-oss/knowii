<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The line "a person took themselves out" (#1941) stands beside the one about the film. WARNING: aligned with the keys of FilmMessages
 */
return new class extends Migration
{
    private const string BEFORE = "(dedupe_key LIKE 'event\_recording:requests:%'), (dedupe_key LIKE 'event\_recording:next:%')";

    public function up(): void
    {
        self::index(self::BEFORE.", (dedupe_key LIKE 'event\_recording:out:%')");
    }

    public function down(): void
    {
        DB::table('notifications')->where('dedupe_key', 'like', 'event\_recording:out:%')->orWhere('kind', 'replay_out')->delete();
        self::index(self::BEFORE);
    }

    private static function index(string $keys): void
    {
        DB::statement('DROP INDEX notifications_event_unique');
        DB::statement("CREATE UNIQUE INDEX notifications_event_unique ON notifications (user_id, kind, event_id, {$keys}) WHERE event_id IS NOT NULL");
    }
};
