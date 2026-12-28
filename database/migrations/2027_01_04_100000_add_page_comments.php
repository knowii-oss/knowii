<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comments on lessons and pages (#1440, ADR 0097): one more nullable foreign key per kind of item, with the check constraint
 * of ADR 0014, and the two switches of the comments: `spaces.comments_enabled` for a course or a pages space, and
 * `pages.comments_closed` for one lesson or page. A course starts with its comments on, a pages space with them off.
 *
 * The check is added `NOT VALID`, then validated in a transaction of its own, so the lock of the add does not stay until the
 * end of the validation (the model is add_notice_to_chat_messages). Each step runs only when its result is missing, so a run
 * that stopped goes on from there.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string CHECK = 'comments_one_item_check';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('comments', 'page_id')) {
                Schema::table('comments', static function (Blueprint $table) {
                    // Deleting a page (or its space, or its community) deletes its comments, with their reactions, mentions,
                    // upload usages and notification rows by the cascades that exist
                    $table->foreignId('page_id')->nullable()->after('event_id')->constrained()->cascadeOnDelete();
                    $table->index(['page_id', 'created_at']);
                });
                DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS '.self::CHECK);
                DB::statement('ALTER TABLE comments ADD CONSTRAINT '.self::CHECK.' CHECK (num_nonnulls(post_id, community_resource_id, event_id, page_id) = 1) NOT VALID');
            }

            if (! Schema::hasColumn('spaces', 'comments_enabled')) {
                Schema::table('spaces', static function (Blueprint $table) {
                    $table->boolean('comments_enabled')->default(false);
                });
                DB::table('spaces')->where('type', 'course')->update(['comments_enabled' => true]);
            }

            if (! Schema::hasColumn('pages', 'comments_closed')) {
                Schema::table('pages', static function (Blueprint $table) {
                    $table->boolean('comments_closed')->default(false);
                });
            }
        });

        // Every row holds one item already: the validation finds no row against the check
        DB::statement('ALTER TABLE comments VALIDATE CONSTRAINT '.self::CHECK);
    }

    /**
     * Deletes the comments on pages: the old schema has no place for them.
     */
    public function down(): void
    {
        DB::transaction(static function () {
            DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS '.self::CHECK);
            DB::table('comments')->whereNotNull('page_id')->delete();

            Schema::table('comments', static function (Blueprint $table) {
                $table->dropIndex(['page_id', 'created_at']);
                $table->dropConstrainedForeignId('page_id');
            });
            DB::statement('ALTER TABLE comments ADD CONSTRAINT '.self::CHECK.' CHECK (num_nonnulls(post_id, community_resource_id, event_id) = 1)');

            Schema::table('pages', static fn (Blueprint $table) => $table->dropColumn('comments_closed'));
            Schema::table('spaces', static fn (Blueprint $table) => $table->dropColumn('comments_enabled'));
        });
    }
};
