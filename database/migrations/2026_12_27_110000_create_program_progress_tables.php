<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The progress of a person in a program (#1864, ADR 0085, points 10 and 11): the programs that they started, and what they
 * marked as done. A lesson has no mark: `lesson_progress` is the one place for it.
 *
 * Each foreign key holds the community or the program too, as in the tables of the programs. Only the column of the step is
 * set to null when the step that was open last goes: the start stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', static function (Blueprint $table) {
            // For whom, in the words of the managers. Not null: the program is in the list "Start here"
            $table->string('start_here_for', 160)->nullable();
        });

        Schema::create('program_enrolments', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('program_id');
            $table->timestamp('started_at');
            // The step that the person opened last: one value, replaced each time
            $table->unsignedBigInteger('last_step_id')->nullable();
            $table->timestamp('last_activity_at');
            $table->timestamp('completed_at')->nullable();

            $table->foreign(['program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->cascadeOnDelete();
            $table->unique(['user_id', 'program_id']);
            // A member who leaves
            $table->index(['community_id', 'user_id']);
            // The program that a person used last
            $table->index(['user_id', 'last_activity_at']);
            // The delete of a program and of a step look for their rows
            $table->index('program_id');
            $table->index('last_step_id');
        });
        DB::statement('ALTER TABLE program_enrolments ADD CONSTRAINT program_enrolments_last_step_id_program_id_foreign FOREIGN KEY (last_step_id, program_id) REFERENCES program_steps (id, program_id) ON DELETE SET NULL (last_step_id)');

        Schema::create('program_marks', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('community_id');
            // Exactly one of the two: a page is done in every program that has it, a web address in its step only
            $table->unsignedBigInteger('page_id')->nullable();
            $table->unsignedBigInteger('program_step_id')->nullable();
            $table->timestamp('marked_at');

            $table->foreign(['page_id', 'community_id'])->references(['id', 'community_id'])->on('pages')->cascadeOnDelete();
            $table->foreign(['program_step_id', 'community_id'])->references(['id', 'community_id'])->on('program_steps')->cascadeOnDelete();
            $table->unique(['user_id', 'page_id']);
            $table->unique(['user_id', 'program_step_id']);
            $table->index(['community_id', 'user_id']);
            $table->index('page_id');
            $table->index('program_step_id');
        });
        DB::statement('ALTER TABLE program_marks ADD CONSTRAINT program_marks_item_check CHECK (num_nonnulls(page_id, program_step_id) = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('program_marks');
        Schema::dropIfExists('program_enrolments');
        Schema::table('programs', static function (Blueprint $table) {
            $table->dropColumn('start_here_for');
        });
    }
};
