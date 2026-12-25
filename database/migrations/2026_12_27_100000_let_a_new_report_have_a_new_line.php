<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The line about a new report on a case that the person may decide on (#1480, ADR 0081): one that is not read takes the next
 * report, and after a read one the next report gets a new line. So "one line per person, kind and case" holds for the lines
 * about a decision only; notifications_open_dedupe_unique keeps one line that is not read. The plain index serves the cascade
 * from a case. The kind is a literal: the enum changes over time, a migration must not.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS notifications_moderation_case_id_index ON notifications (moderation_case_id) WHERE moderation_case_id IS NOT NULL');
        DB::statement('DROP INDEX IF EXISTS notifications_moderation_case_unique');
        DB::statement("CREATE UNIQUE INDEX notifications_moderation_case_unique ON notifications (moderation_case_id, user_id, kind) WHERE moderation_case_id IS NOT NULL AND kind <> 'report_new'");
    }

    public function down(): void
    {
        // The code before this migration does not know this kind
        DB::table('notifications')->where('kind', 'report_new')->delete();
        DB::statement('DROP INDEX IF EXISTS notifications_moderation_case_unique');
        DB::statement('CREATE UNIQUE INDEX notifications_moderation_case_unique ON notifications (moderation_case_id, user_id, kind) WHERE moderation_case_id IS NOT NULL');
        DB::statement('DROP INDEX IF EXISTS notifications_moderation_case_id_index');
    }
};
