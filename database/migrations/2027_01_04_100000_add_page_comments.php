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
 * The check and the key are added `NOT VALID`, then validated in a step of their own, and the index is built while the reads and
 * the writes go on (the model is count_the_storage_of_a_community): no step holds the lock of the full table while it reads the
 * rows. Each table has its own transaction, so that no step holds the lock of one while it waits for another. Each step runs
 * only when its result is missing, so a run that stopped goes on from there; an index that it left half built goes first.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string CHECK = 'comments_one_item_check';

    private const string KEY = 'comments_page_id_foreign';

    private const string INDEX = 'comments_page_id_created_at_index';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('spaces', 'comments_enabled')) {
                Schema::table('spaces', static function (Blueprint $table) {
                    $table->boolean('comments_enabled')->default(false);
                });
                DB::table('spaces')->where('type', 'course')->update(['comments_enabled' => true]);
            }
        });
        if (! Schema::hasColumn('pages', 'comments_closed')) {
            Schema::table('pages', static function (Blueprint $table) {
                $table->boolean('comments_closed')->default(false);
            });
        }

        DB::transaction(static function () {
            if (! Schema::hasColumn('comments', 'page_id')) {
                Schema::table('comments', static function (Blueprint $table) {
                    $table->foreignId('page_id')->nullable();
                });
                DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS '.self::CHECK);
                DB::statement('ALTER TABLE comments ADD CONSTRAINT '.self::CHECK.' CHECK (num_nonnulls(post_id, community_resource_id, event_id, page_id) = 1) NOT VALID');
            }
        });
        // Deleting a page (or its space, or its community) deletes its comments, with their reactions, mentions, upload usages and
        // notification rows by the cascades that exist
        if (! DB::table('pg_constraint')->whereRaw("conrelid = 'comments'::regclass")->where('conname', self::KEY)->exists()) {
            DB::statement('ALTER TABLE comments ADD CONSTRAINT '.self::KEY.' FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE CASCADE NOT VALID');
        }
        // Every row holds one item already, and no page: the validations find no row against them
        DB::statement('ALTER TABLE comments VALIDATE CONSTRAINT '.self::CHECK);
        DB::statement('ALTER TABLE comments VALIDATE CONSTRAINT '.self::KEY);

        $isHalfBuilt = DB::table('pg_index')->whereRaw('indexrelid = to_regclass(?)', [self::INDEX])->where('indisvalid', false)->exists();
        if ($isHalfBuilt) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        // A test runs the steps inside its own transaction, where PostgreSQL refuses this way
        $way = DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
        DB::statement('CREATE INDEX '.$way.'IF NOT EXISTS '.self::INDEX.' ON comments (page_id, created_at)');
    }

    /**
     * Deletes the comments on pages: the old schema has no place for them. The delete comes first, on its own: it is the slow
     * step, and the other comments stay open during it.
     */
    public function down(): void
    {
        if (Schema::hasColumn('comments', 'page_id')) {
            DB::table('comments')->whereNotNull('page_id')->delete();
            DB::transaction(static function () {
                // A comment that came after the first delete. The lock comes first: no other one comes any more
                DB::statement('LOCK TABLE comments IN ACCESS EXCLUSIVE MODE');
                DB::table('comments')->whereNotNull('page_id')->delete();
                DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS '.self::CHECK);
                // Its key and its index go with it
                Schema::table('comments', static fn (Blueprint $table) => $table->dropColumn('page_id'));
                DB::statement('ALTER TABLE comments ADD CONSTRAINT '.self::CHECK.' CHECK (num_nonnulls(post_id, community_resource_id, event_id) = 1) NOT VALID');
            });
        }
        DB::statement('ALTER TABLE comments VALIDATE CONSTRAINT '.self::CHECK);
        DB::statement('ALTER TABLE pages DROP COLUMN IF EXISTS comments_closed');
        DB::statement('ALTER TABLE spaces DROP COLUMN IF EXISTS comments_enabled');
    }
};
