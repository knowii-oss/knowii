<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of level 0 about a decision on a report (#1480, ADR 0081): the author of the content reads the statement of the
 * decision, and a reporter reads the result. Their item is the moderation case, and they go with it (ADR 0014).
 *
 * - `notifications.moderation_case_id`: the case. The check "exactly one item" counts it;
 * - one line per person, kind and case: a job that runs again writes nothing twice. The index also serves the cascade.
 *
 * The check is added `NOT VALID`, then validated in a step of its own, as in 2026_12_18_100100_add_notice_to_chat_messages.
 * Each step runs only when its result is missing, so a run that stopped half way goes on from there. The value list is a
 * literal: the enum changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array KINDS = ['moderation_decision', 'report_result'];

    public function up(): void
    {
        DB::transaction(static function () {
            if (Schema::hasColumn('notifications', 'moderation_case_id')) {
                return;
            }
            Schema::table('notifications', static function (Blueprint $table) {
                $table->foreignId('moderation_case_id')->nullable()->constrained()->cascadeOnDelete();
            });
            DB::statement('CREATE UNIQUE INDEX notifications_moderation_case_unique ON notifications (moderation_case_id, user_id, kind) WHERE moderation_case_id IS NOT NULL');
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT notifications_one_item');
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_one_item CHECK (num_nonnulls(post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id) = 1) NOT VALID');
        });

        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');
    }

    public function down(): void
    {
        DB::transaction(static function () {
            // The code before this migration does not know these kinds
            DB::table('notifications')->whereIn('kind', self::KINDS)->delete();
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            Schema::table('notifications', static function (Blueprint $table) {
                $table->dropConstrainedForeignId('moderation_case_id');
            });
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_one_item CHECK (num_nonnulls(post_id, comment_id, chat_message_id, page_id, event_id) = 1)');
        });
    }
};
