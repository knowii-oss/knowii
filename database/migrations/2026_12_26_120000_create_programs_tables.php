<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Programs (#1861, ADR 0085): a path of a community to one outcome. A program has stages, and a stage has steps. A step
 * points at something that exists: a page (a lesson is a page of a course) or a web address.
 *
 * Each foreign key holds the community or the program too, so the database checks that a step, its stage and its page are
 * of one community. The keys need a unique index on both columns of the row that they name: `pages` gets one here.
 *
 * A deleted page sets `page_id` to null and the step stays (ADR 0085, point 5): the managers repair it. So a step has at
 * most one target, and a step of the kind `page` without a page has lost it.
 *
 * The value lists are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', static function (Blueprint $table) {
            // For the foreign key of a step only
            $table->unique(['id', 'community_id']);
        });

        Schema::create('programs', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->string('title', 100);
            // Unique in the community; it stays after a change of the title
            $table->string('slug', 128);
            $table->string('emoji', 16)->nullable();
            // Null in a draft only
            $table->string('outcome', 200)->nullable();
            $table->string('description', 1000)->nullable();
            $table->string('state', 16)->default('draft');
            // The order of the list of programs
            $table->integer('position');
            // One more at each change of the program or of its path
            $table->integer('version')->default(1);
            // Null while the program was never published
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'community_id']);
            $table->unique(['community_id', 'slug']);
            $table->index(['community_id', 'position']);
        });
        DB::statement("ALTER TABLE programs ADD CONSTRAINT programs_state_check CHECK (state IN ('draft', 'published', 'archived'))");
        DB::statement("ALTER TABLE programs ADD CONSTRAINT programs_published_check CHECK (state = 'draft' OR (outcome IS NOT NULL AND published_at IS NOT NULL))");

        Schema::create('program_stages', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('program_id');
            $table->integer('position');
            // Null while the program has one stage
            $table->string('title', 100)->nullable();
            // Why this stage
            $table->string('text', 500)->nullable();
            // What the person has when the stage is done
            $table->string('result', 200)->nullable();
            $table->timestamps();

            $table->foreign(['program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->cascadeOnDelete();
            $table->unique(['id', 'program_id']);
            $table->unique(['id', 'community_id']);
            $table->index(['program_id', 'position']);
        });

        Schema::create('program_steps', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('program_stage_id');
            // The place in the stage
            $table->integer('position');
            // It never changes: another target is another row
            $table->string('kind', 16);
            $table->unsignedBigInteger('page_id')->nullable();
            $table->string('url', 2048)->nullable();
            // Null: the title of the target
            $table->string('title', 120)->nullable();
            $table->smallInteger('minutes')->nullable();
            $table->boolean('required')->default(true);
            // The line of an optional step
            $table->string('only_if', 160)->nullable();
            $table->timestamps();

            $table->foreign(['program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->cascadeOnDelete();
            $table->foreign(['program_stage_id', 'program_id'])->references(['id', 'program_id'])->on('program_stages')->cascadeOnDelete();
            $table->unique(['id', 'program_id']);
            $table->unique(['id', 'community_id']);
            // A page is one step of a program at most
            $table->unique(['program_id', 'page_id']);
            $table->index(['program_stage_id', 'position']);
            // The delete of a page looks for its steps
            $table->index('page_id');
        });
        // Only the column of the page is set to null: the community of the step stays
        DB::statement('ALTER TABLE program_steps ADD CONSTRAINT program_steps_page_id_community_id_foreign FOREIGN KEY (page_id, community_id) REFERENCES pages (id, community_id) ON DELETE SET NULL (page_id)');
        DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_kind_check CHECK (kind IN ('page', 'link'))");
        DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_page_check CHECK (page_id IS NULL OR kind = 'page')");
        DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_url_check CHECK ((url IS NOT NULL) = (kind = 'link'))");
        DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_link_title_check CHECK (kind <> 'link' OR title IS NOT NULL)");
        DB::statement('ALTER TABLE program_steps ADD CONSTRAINT program_steps_minutes_check CHECK (minutes IS NULL OR minutes BETWEEN 1 AND 1440)');
        DB::statement('ALTER TABLE program_steps ADD CONSTRAINT program_steps_only_if_check CHECK (only_if IS NULL OR NOT required)');
    }

    public function down(): void
    {
        Schema::dropIfExists('program_steps');
        Schema::dropIfExists('program_stages');
        Schema::dropIfExists('programs');
        Schema::table('pages', static function (Blueprint $table) {
            $table->dropUnique(['id', 'community_id']);
        });
    }
};
