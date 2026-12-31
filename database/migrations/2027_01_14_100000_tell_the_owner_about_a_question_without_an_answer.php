<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a question about a new owner leaves when it ends (#1910, ADR 0035).
 *
 * - `ownership_offers`: the row of a no and of a question without an answer stays for some days: `said_no`, and `told_at`, when the owner
 *   was told. `user_id` can be empty: the member deleted the account;
 * - `notifications.ownership_offer_id`: the item of the message to the owner (ADR 0014). The check "exactly one item" counts it;
 * - `communities.owner_joined_at`: when an owner who was a member joined. Empty for the person who made the community.
 *
 * The key and the check of `notifications` are added `NOT VALID`, then validated in steps of their own, as in
 * 2027_01_10_100000_tell_the_managers_about_the_members. Each step runs only when its result is missing, so a run that stopped goes on
 * from there. The kind is a literal: an enum changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string ITEMS = 'post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id, storage_alert_id, access_group_grant_id, member_alert_id';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('ownership_offers', 'told_at')) {
                Schema::table('ownership_offers', static function (Blueprint $table) {
                    $table->boolean('said_no')->default(false);
                    $table->timestamp('told_at')->nullable();
                    $table->dropForeign(['user_id']);
                    $table->unsignedBigInteger('user_id')->nullable()->change();
                    $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
                });
            }
            if (! Schema::hasColumn('communities', 'owner_joined_at')) {
                Schema::table('communities', static function (Blueprint $table) {
                    $table->timestamp('owner_joined_at')->nullable();
                });
            }
            if (! Schema::hasColumn('notifications', 'ownership_offer_id')) {
                Schema::table('notifications', static function (Blueprint $table) {
                    $table->bigInteger('ownership_offer_id')->nullable();
                });
                DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            }
            self::addConstraint('notifications_ownership_offer_id_foreign', 'FOREIGN KEY (ownership_offer_id) REFERENCES ownership_offers (id) ON DELETE CASCADE');
            self::addConstraint('notifications_one_item', 'CHECK (num_nonnulls('.self::ITEMS.', ownership_offer_id) = 1)');
        });
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_ownership_offer_id_foreign');
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS notifications_ownership_offer_unique ON notifications (ownership_offer_id) WHERE ownership_offer_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::transaction(static function () {
            // The code before this migration does not know this kind, and reads each row as a question that waits for an answer
            DB::table('notifications')->where('kind', 'ownership_unanswered')->delete();
            DB::table('ownership_offers')->whereNull('user_id')->delete();
            DB::table('ownership_offers')->where('ends_at', '<=', now())->delete();
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            // Its key and its index go with it
            DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS ownership_offer_id');
            self::addConstraint('notifications_one_item', 'CHECK (num_nonnulls('.self::ITEMS.') = 1)');
            Schema::table('communities', static fn (Blueprint $table) => $table->dropColumn('owner_joined_at'));
            Schema::table('ownership_offers', static function (Blueprint $table) {
                $table->dropColumn(['said_no', 'told_at']);
                $table->dropForeign(['user_id']);
                $table->unsignedBigInteger('user_id')->nullable(false)->change();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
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
