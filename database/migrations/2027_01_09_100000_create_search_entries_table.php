<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The words of the posts, the lessons, the pages and the comments of a community (#123, ADR 0099): one row for each of them, made from
 * its text by App\Support\Search\SearchIndex. The table can be emptied at any moment: `search:build` makes it again.
 *
 * - `kind`: 1 a post, 2 a lesson or a page, 3 a comment (App\Enums\KnowiiSearchKind);
 * - `lesson_id`: the lesson of a comment on a lesson, for the rule of the quiz;
 * - `written_at`: the date of creation of the item;
 * - `words`: the words of the title and of the text. `fastupdate` is off, so no write has to empty the waiting list of the index;
 * - `version`: the number of the rules that made the words. 0: the text changed since, and `search:build` makes them again.
 *
 * A row goes with its item, and an item goes with its lesson, its space and its community. So the item is the only foreign key: a write of
 * an entry needs no lock on the other three, and only the delete of the item takes the entry away. The database looks for the entry of a
 * deleted item by the column of the foreign key, so each of these columns has an index whose only condition is that it is not null.
 *
 * The row `texts` of `search_builds` says that every text has its words. A new instance has no text, so it is complete from the start.
 * The version is a literal: a migration does not change with the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_entries', static function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('space_id');
            $table->smallInteger('kind');
            $table->foreignId('post_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('page_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->timestamp('written_at');
            $table->smallInteger('version');
            $table->rawColumn('words', 'tsvector');
        });

        DB::statement('ALTER TABLE search_entries ADD CONSTRAINT search_entries_kind_check CHECK (
            (kind = 1 AND post_id IS NOT NULL AND page_id IS NULL AND comment_id IS NULL AND lesson_id IS NULL)
            OR (kind = 2 AND page_id IS NOT NULL AND post_id IS NULL AND comment_id IS NULL AND lesson_id IS NULL)
            OR (kind = 3 AND comment_id IS NOT NULL AND post_id IS NULL AND page_id IS NULL))');
        // The words of a text are thousands of different ones: the database looks at more of them before it chooses its way
        DB::statement('ALTER TABLE search_entries ALTER COLUMN words SET STATISTICS 1000');

        DB::statement('CREATE UNIQUE INDEX search_entries_post_id_unique ON search_entries (post_id) WHERE post_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX search_entries_comment_id_unique ON search_entries (comment_id) WHERE comment_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX search_entries_page_id_unique ON search_entries (page_id) WHERE page_id IS NOT NULL');
        DB::statement('CREATE INDEX search_entries_newest_index ON search_entries (community_id, kind, written_at DESC, id DESC)');
        DB::statement('CREATE INDEX search_entries_words_index ON search_entries USING gin (words) WITH (fastupdate = off)');

        $hasTexts = DB::table('posts')->exists() || DB::table('pages')->exists() || DB::table('comments')->exists();
        if (! $hasTexts) {
            DB::table('search_builds')->insert(['part' => 'texts', 'version' => 1, 'completed_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('search_entries');
        DB::table('search_builds')->where('part', 'texts')->delete();
    }
};
