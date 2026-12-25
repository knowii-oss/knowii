<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A member reports an event, with its host as the author (#1394, ADR 0081): the kind `event` and its column on the
 * moderation cases, `nullOnDelete` like the column of every kind, with the partial index that the delete of an event reads.
 *
 * The three checks that list the kinds and the item columns are replaced. They are added `NOT VALID`, then validated in a
 * transaction of their own (ADR 0081, point 9): the replacement takes the lock of the table for a moment only, and the
 * validation reads the rows under a lock that lets the reads and the writes of the table go on. The first step runs only
 * when the column is missing, so a run that stopped after it goes on from there. The value lists are literals: the enums
 * change over time, a migration must not.
 */
return new class extends Migration
{
    private const array CHECKS = [
        'moderation_cases_item_kind_check' => "item_kind IN ('post', 'comment', 'chat_message', 'direct_message', 'resource', 'event', 'profile')",
        'moderation_cases_one_item_check' => 'num_nonnulls(post_id, comment_id, chat_message_id, community_resource_id, event_id, profile_user_id) <= 1',
        'moderation_cases_item_column_check' => "(item_kind = 'post' OR post_id IS NULL)"
            ." AND (item_kind = 'comment' OR comment_id IS NULL)"
            ." AND (item_kind IN ('chat_message', 'direct_message') OR chat_message_id IS NULL)"
            ." AND (item_kind = 'resource' OR community_resource_id IS NULL)"
            ." AND (item_kind = 'event' OR event_id IS NULL)"
            ." AND (item_kind = 'profile' OR profile_user_id IS NULL)",
    ];

    // The checks of 2026_12_20_100000_create_moderation_cases_and_reports_tables.php
    private const array CHECKS_BEFORE = [
        'moderation_cases_item_kind_check' => "item_kind IN ('post', 'comment', 'chat_message', 'direct_message', 'resource', 'profile')",
        'moderation_cases_one_item_check' => 'num_nonnulls(post_id, comment_id, chat_message_id, community_resource_id, profile_user_id) <= 1',
        'moderation_cases_item_column_check' => "(item_kind = 'post' OR post_id IS NULL)"
            ." AND (item_kind = 'comment' OR comment_id IS NULL)"
            ." AND (item_kind IN ('chat_message', 'direct_message') OR chat_message_id IS NULL)"
            ." AND (item_kind = 'resource' OR community_resource_id IS NULL)"
            ." AND (item_kind = 'profile' OR profile_user_id IS NULL)",
    ];

    public $withinTransaction = false;

    public function up(): void
    {
        DB::transaction(static function (): void {
            if (Schema::hasColumn('moderation_cases', 'event_id')) {
                return;
            }
            Schema::table('moderation_cases', static function (Blueprint $table) {
                $table->foreignId('event_id')->nullable()->after('community_resource_id')->constrained()->nullOnDelete();
            });
            DB::statement('CREATE INDEX moderation_cases_event_id_index ON moderation_cases (event_id) WHERE event_id IS NOT NULL');
            self::replace(self::CHECKS);
        });

        self::validate(self::CHECKS);
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            // The table of before holds no case about an event: its reports go with it
            DB::table('moderation_cases')->where('item_kind', 'event')->delete();
            self::replace(self::CHECKS_BEFORE);
            // The index goes with its column
            Schema::table('moderation_cases', static function (Blueprint $table) {
                $table->dropConstrainedForeignId('event_id');
            });
        });

        self::validate(self::CHECKS_BEFORE);
    }

    /**
     * @param  array<string, string>  $checks
     */
    private static function replace(array $checks): void
    {
        foreach ($checks as $name => $check) {
            DB::statement("ALTER TABLE moderation_cases DROP CONSTRAINT IF EXISTS {$name}");
            DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT {$name} CHECK ({$check}) NOT VALID");
        }
    }

    /**
     * @param  array<string, string>  $checks
     */
    private static function validate(array $checks): void
    {
        foreach (array_keys($checks) as $name) {
            DB::statement("ALTER TABLE moderation_cases VALIDATE CONSTRAINT {$name}");
        }
    }
};
