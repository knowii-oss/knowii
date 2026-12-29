<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The words of the username and of the name of an account, for the lists of members (#123, ADR 0099).
 *
 * - `users.name_words`: the words, made by App\Support\Search\SearchText. Null: an account of before, until `search:build` writes it;
 * - `users.name_words_version`: the number of the rules that made them;
 * - `search_builds`: for each part of the search, the number of the rules for which every row is written. Until then the lists of
 *   members search as before. A new instance has no account of before, so its first part is complete from the start.
 *
 * The columns are empty, so their add takes the lock of the table for a moment only. The index is built while the reads and the
 * writes go on: each step runs only when its result is missing, so a run that stopped goes on from there. `fastupdate` is off, so
 * no write has to empty the waiting list of the index. The version is a literal: a migration does not change with the code.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'users_name_words_index';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('users', 'name_words')) {
                Schema::table('users', static function (Blueprint $table) {
                    $table->rawColumn('name_words', 'tsvector')->nullable();
                    $table->smallInteger('name_words_version')->nullable();
                });
            }

            if (! Schema::hasTable('search_builds')) {
                Schema::create('search_builds', static function (Blueprint $table) {
                    $table->string('part', 20)->primary();
                    $table->smallInteger('version');
                    $table->timestamp('completed_at');
                });
                if (! DB::table('users')->exists()) {
                    DB::table('search_builds')->insert(['part' => 'members', 'version' => 1, 'completed_at' => now()]);
                }
            }
        });

        $isHalfBuilt = DB::table('pg_index')->whereRaw('indexrelid = to_regclass(?)', [self::INDEX])->where('indisvalid', false)->exists();
        if ($isHalfBuilt) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON users USING gin (name_words) WITH (fastupdate = off)');
    }

    public function down(): void
    {
        Schema::dropIfExists('search_builds');
        // Its index goes with it
        Schema::table('users', static function (Blueprint $table) {
            $table->dropColumn(['name_words', 'name_words_version']);
        });
    }
};
