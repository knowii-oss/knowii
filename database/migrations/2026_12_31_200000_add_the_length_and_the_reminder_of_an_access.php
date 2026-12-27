<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The dates of an access (#1452, ADR 0088). The dates themselves are in `access_group_grants` since
 * 2026_12_30_100000_keep_the_reasons_of_an_access. No row changes here.
 *
 * - `access_days` of an invitation and of an invite link: how long the access groups that they give last. Null: no end.
 * - `access_days` of a reason: it came with a length. A person gets one length for each group, so the reason keeps it when its
 *   end moves, and after its end. The index finds such a reason of a person and a group.
 * - `waits_for_start` of a reason: its start did not come yet. The index of the starts holds only these, so the task that
 *   opens them each minute reads no other reason.
 * - `ends_set_at` of a reason: when somebody chose its end. The reminder of a new end waits for some minutes.
 * - `notifications.access_group_grant_id`: the reason of a line about the end of an access. The check "exactly one item"
 *   counts it. One line for each person, kind and reason: a run that starts again writes nothing twice. The index also serves
 *   the cascade.
 *
 * The checks of the two large tables are added `NOT VALID`, then validated in steps of their own, as in
 * 2026_12_26_100000_add_moderation_cases_to_notifications. Each step runs only when its result is missing, so a run that
 * stopped half way goes on from there. The values are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array KINDS = ['access_ends_soon', 'access_ended'];

    public function up(): void
    {
        foreach (['community_invitations', 'invite_links', 'access_group_grants'] as $name) {
            DB::transaction(static function () use ($name) {
                if (Schema::hasColumn($name, 'access_days')) {
                    return;
                }
                Schema::table($name, static function (Blueprint $table) {
                    $table->smallInteger('access_days')->nullable();
                });
                DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_access_days_check CHECK (access_days BETWEEN 1 AND 365) NOT VALID");
            });
            DB::statement("ALTER TABLE {$name} VALIDATE CONSTRAINT {$name}_access_days_check");
        }
        DB::transaction(static function () {
            if (Schema::hasColumn('access_group_grants', 'waits_for_start')) {
                return;
            }
            // A default that is a constant: no row is written again
            Schema::table('access_group_grants', static function (Blueprint $table) {
                $table->boolean('waits_for_start')->default(false);
                $table->timestamp('ends_set_at')->nullable();
            });
            DB::statement('DROP INDEX IF EXISTS access_group_grants_starts_at_index');
            DB::statement('CREATE INDEX access_group_grants_starts_at_index ON access_group_grants (starts_at) WHERE waits_for_start AND ended_at IS NULL');
        });
        DB::statement('CREATE INDEX IF NOT EXISTS access_group_grants_access_days_index ON access_group_grants (user_id, access_group_id) WHERE access_days IS NOT NULL');

        DB::transaction(static function () {
            if (Schema::hasColumn('notifications', 'access_group_grant_id')) {
                return;
            }
            Schema::table('notifications', static function (Blueprint $table) {
                $table->foreignId('access_group_grant_id')->nullable()->constrained()->cascadeOnDelete();
            });
            DB::statement('CREATE UNIQUE INDEX notifications_access_group_grant_unique ON notifications (access_group_grant_id, user_id, kind) WHERE access_group_grant_id IS NOT NULL');
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT notifications_one_item');
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_one_item CHECK (num_nonnulls(post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id, storage_alert_id, access_group_grant_id) = 1) NOT VALID');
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
                $table->dropConstrainedForeignId('access_group_grant_id');
            });
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_one_item CHECK (num_nonnulls(post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id, storage_alert_id) = 1)');
            // The checks and the index of a column go with it
            foreach (['community_invitations', 'invite_links', 'access_group_grants'] as $name) {
                Schema::table($name, static function (Blueprint $table) {
                    $table->dropColumn('access_days');
                });
            }
            Schema::table('access_group_grants', static function (Blueprint $table) {
                // The index of the starts goes with its column
                $table->dropColumn(['waits_for_start', 'ends_set_at']);
            });
            DB::statement('CREATE INDEX access_group_grants_starts_at_index ON access_group_grants (starts_at) WHERE ended_at IS NULL');
        });
    }
};
