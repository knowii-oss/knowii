<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two indexes of the queue of the team (#1394, slice R2b of the reports design):
 *
 * - the closed cases of a community, the latest close first (the list "Closed" of the queue);
 * - the cases of one item, in every state: the earlier decisions on the page of a case, and the check of a new report
 *   after "Keep" (ADR 0081, point 14). The partial unique index holds the open cases only.
 *
 * The table is new and holds few rows, so a plain index in the transaction of the migration is enough.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX moderation_cases_closed_queue_index ON moderation_cases (community_id, closed_at DESC, id DESC) WHERE status <> 'open'");
        DB::statement('CREATE INDEX moderation_cases_item_index ON moderation_cases (community_id, item_kind, item_cuid)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS moderation_cases_item_index');
        DB::statement('DROP INDEX IF EXISTS moderation_cases_closed_queue_index');
    }
};
