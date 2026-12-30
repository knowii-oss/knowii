<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The messages to the managers about the number of members of a plan (#1910, ADR 0090). No row changes here.
 *
 * - `member_alerts`: one row for each message ("nearly full", "full") that a community got about the number of its plan. A row that
 *   goes takes its notifications with it;
 * - `notifications.member_alert_id`: the item of these notifications (ADR 0014). The check "exactly one item" counts it. One line for
 *   each person and message: a job that runs again writes nothing twice. The index also serves the cascade.
 *
 * The key and the check of `notifications` are added `NOT VALID`, then validated in steps of their own, as in
 * 2026_12_31_200000_add_the_length_and_the_reminder_of_an_access. Each step runs only when its result is missing, so a run that stopped
 * goes on from there. The kind is a literal: an enum changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string ITEMS = 'post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id, storage_alert_id, access_group_grant_id';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasTable('member_alerts')) {
                Schema::create('member_alerts', static function (Blueprint $table) {
                    $table->id();
                    $table->string('cuid')->unique();
                    $table->foreignId('community_id')->constrained()->cascadeOnDelete();
                    $table->smallInteger('percent');
                    $table->integer('used');
                    $table->integer('most');
                    $table->timestamp('created_at')->useCurrent();
                    $table->unique(['community_id', 'percent']);
                });
                DB::statement('ALTER TABLE member_alerts ADD CONSTRAINT member_alerts_percent_check CHECK (percent IN (80, 100))');
            }

            if (! Schema::hasColumn('notifications', 'member_alert_id')) {
                Schema::table('notifications', static function (Blueprint $table) {
                    $table->bigInteger('member_alert_id')->nullable();
                });
                DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            }
            self::addConstraint('notifications_member_alert_id_foreign', 'FOREIGN KEY (member_alert_id) REFERENCES member_alerts (id) ON DELETE CASCADE');
            self::addConstraint('notifications_one_item', 'CHECK (num_nonnulls('.self::ITEMS.', member_alert_id) = 1)');
        });
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_member_alert_id_foreign');
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS notifications_member_alert_unique ON notifications (member_alert_id, user_id) WHERE member_alert_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::transaction(static function () {
            // The code before this migration does not know this kind, its email and its switch, and cannot read a row with one of them
            DB::table('notification_email_choices')->where('group', 'member_places')->delete();
            DB::table('mail_deliveries')->where('kind', 'member_places')->delete();
            DB::table('notifications')->where('kind', 'member_places')->delete();
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            // Its key and its index go with it
            DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS member_alert_id');
            self::addConstraint('notifications_one_item', 'CHECK (num_nonnulls('.self::ITEMS.') = 1)');
            Schema::dropIfExists('member_alerts');
        });
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');
    }

    private static function addConstraint(string $name, string $rule): void
    {
        if (! DB::table('pg_constraint')->whereRaw("conrelid = 'notifications'::regclass")->where('conname', $name)->exists()) {
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT '.$name.' '.$rule.' NOT VALID');
        }
    }
};
