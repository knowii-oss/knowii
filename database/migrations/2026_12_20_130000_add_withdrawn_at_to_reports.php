<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A held moderation case stays whole until the operator releases it (#1394, section 4.1 point 4 of the reports design):
 * a report that its reporter withdraws from a held case stays with the case, with the time of the withdraw, and the
 * release deletes it. One person has one report on a case that is not withdrawn: the unique index holds those reports
 * only, so the person can report the case again.
 *
 * The table is new and holds few rows, so the change runs in the transaction of the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', static function (Blueprint $table) {
            $table->timestamp('withdrawn_at')->nullable()->after('good_faith');
            $table->dropUnique(['moderation_case_id', 'reporter_id']);
            // The reports of a case, withdrawn ones too: the release and the delete of a case (the cascade)
            $table->index('moderation_case_id');
        });

        DB::statement('CREATE UNIQUE INDEX reports_moderation_case_id_reporter_id_unique ON reports (moderation_case_id, reporter_id) WHERE withdrawn_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS reports_moderation_case_id_reporter_id_unique');

        Schema::table('reports', static function (Blueprint $table) {
            $table->dropIndex(['moderation_case_id']);
            $table->dropColumn('withdrawn_at');
            $table->unique(['moderation_case_id', 'reporter_id']);
        });
    }
};
