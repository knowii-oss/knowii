<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The files that no row of the members names any more, or not yet (#1943, ADR 0100): one line for one file at one place. A line has no
 * foreign key, because it outlives its community and its account.
 *
 * - `place`, `path`: where. A path that ends with "/" is a folder with all that is in it.
 * - `state`: `going`, a file that has to go. `storage:settle` takes the lines of this state only, so a release of before leaves the
 *   lines of a later one alone.
 * - `gone_at`: when the place said for the first time that the file is gone. It is asked again an hour later, then the line goes.
 * - `tries`, `next_try_at`, `problem`: the tries that failed, when the next one comes, and what the last one said.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loose_files', static function (Blueprint $table) {
            $table->id();
            $table->string('place', 64);
            // By its bytes, so the index finds what is in a folder
            $table->string('path')->collation('C');
            $table->string('state', 16);
            $table->timestamp('gone_at')->nullable();
            $table->unsignedInteger('tries')->default(0);
            $table->timestamp('next_try_at');
            $table->text('problem')->nullable();
            $table->timestamp('created_at');

            $table->unique(['place', 'path']);
            $table->index(['state', 'place', 'next_try_at']);
        });
        // Which community shares a page: `storage:settle` asks it each minute, and the delete of a page too
        Schema::table('community_resources', static fn (Blueprint $table) => $table->index('resource_id'));
    }

    public function down(): void
    {
        Schema::table('community_resources', static fn (Blueprint $table) => $table->dropIndex(['resource_id']));
        Schema::dropIfExists('loose_files');
    }
};
