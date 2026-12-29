<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The list of the lesson comments that wait for an answer (#1440, ADR 0097): when somebody of the team said that a thread needs
 * no answer, and the index of the first comments of the threads of a page.
 *
 * A null column without a default changes no row. The index is built while the reads and the writes go on, as in
 * add_page_comments: outside a transaction, and one that a stopped run left half built goes first.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'comments_page_threads_index';

    public function up(): void
    {
        if (! Schema::hasColumn('comments', 'settled_at')) {
            Schema::table('comments', static function (Blueprint $table) {
                $table->timestamp('settled_at')->nullable();
            });
        }

        $isHalfBuilt = DB::table('pg_index')->whereRaw('indexrelid = to_regclass(?)', [self::INDEX])->where('indisvalid', false)->exists();
        if ($isHalfBuilt) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        // A test runs the steps inside its own transaction, where PostgreSQL refuses this way
        $way = DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
        DB::statement('CREATE INDEX '.$way.'IF NOT EXISTS '.self::INDEX.' ON comments (page_id, id) WHERE page_id IS NOT NULL AND parent_id IS NULL AND deleted_at IS NULL');
    }

    public function down(): void
    {
        $way = DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
        DB::statement('DROP INDEX '.$way.'IF EXISTS '.self::INDEX);
        DB::statement('ALTER TABLE comments DROP COLUMN IF EXISTS settled_at');
    }
};
