<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The messages of a cohort (#2064, ADR 0108).
 *
 * - `notifications.cohort_id`: the item of these lines (ADR 0014). The check "exactly one item" counts it, and a person has one line for each
 *   thing that happened in a cohort, also after they read it;
 * - `notifications.cohort_host_id`: the host whom a line `cohort_host` is about. Empty when the account is gone: the line stays.
 *
 * The keys and the check of `notifications` are added `NOT VALID`, then validated in steps of their own, as in
 * 2027_01_14_100000_tell_the_owner_about_a_question_without_an_answer. The indexes are built while people write: each one reads the whole table.
 * Each step runs only when its result is missing, and an index that a run left half built goes first.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string ITEMS = 'post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id, storage_alert_id, access_group_grant_id, member_alert_id, ownership_offer_id';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('notifications', 'cohort_id')) {
                Schema::table('notifications', static function (Blueprint $table) {
                    $table->unsignedBigInteger('cohort_id')->nullable();
                    $table->unsignedBigInteger('cohort_host_id')->nullable();
                });
                DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            }
            self::addConstraint('notifications_cohort_id_foreign', 'FOREIGN KEY (cohort_id) REFERENCES cohorts (id) ON DELETE CASCADE');
            self::addConstraint('notifications_cohort_host_id_foreign', 'FOREIGN KEY (cohort_host_id) REFERENCES users (id) ON DELETE SET NULL');
            self::addConstraint('notifications_one_item', 'CHECK (num_nonnulls('.self::ITEMS.', cohort_id) = 1)');
        });
        foreach (['notifications_cohort_id_foreign', 'notifications_cohort_host_id_foreign', 'notifications_one_item'] as $name) {
            DB::statement("ALTER TABLE notifications VALIDATE CONSTRAINT {$name}");
        }
        self::addIndex('notifications_cohort_unique', 'UNIQUE INDEX', '(cohort_id, user_id, dedupe_key) WHERE cohort_id IS NOT NULL');
        self::addIndex('notifications_cohort_host_id_index', 'INDEX', '(cohort_host_id) WHERE cohort_host_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::transaction(static function () {
            // The code before this migration does not know these kinds, their email and its switch, and cannot read a row with one of them
            DB::table('notification_email_choices')->where('group', 'cohorts')->delete();
            DB::table('mail_deliveries')->where('kind', 'cohorts')->delete();
            DB::table('notifications')->whereNotNull('cohort_id')->delete();
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            // Their keys and their indexes go with them
            DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS cohort_id, DROP COLUMN IF EXISTS cohort_host_id');
            self::addConstraint('notifications_one_item', 'CHECK (num_nonnulls('.self::ITEMS.') = 1)');
        });
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');
    }

    private static function addConstraint(string $name, string $rule): void
    {
        if (! DB::table('pg_constraint')->whereRaw("conrelid = 'notifications'::regclass")->where('conname', $name)->exists()) {
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT '.$name.' '.$rule.' NOT VALID');
        }
    }

    private static function addIndex(string $name, string $kind, string $rule): void
    {
        // A test runs the steps inside its own transaction, where PostgreSQL refuses this way
        $way = DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
        if (DB::table('pg_index')->whereRaw('indexrelid = to_regclass(?)', [$name])->where('indisvalid', false)->exists()) {
            DB::statement('DROP INDEX '.$way.'IF EXISTS '.$name);
        }
        DB::statement('CREATE '.$kind.' '.$way.'IF NOT EXISTS '.$name.' ON notifications '.$rule);
    }
};
