<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Courses, events, resources and whole spaces as steps of a program (#1865, ADR 0085). A course is a space of the type
 * `course`: one kind for each table of targets.
 *
 * As for a page: each foreign key holds the community too, a deleted target sets its one column to null and the step stays,
 * and a mark goes with its item. `program_stage_id` of a mark is for the result of a stage.
 */
return new class extends Migration
{
    /**
     * The column of each new target, with its table and the kind of its step. Literals: a migration does not follow the code
     */
    private const array TARGETS = ['space_id' => ['spaces', 'space'], 'event_id' => ['events', 'event'], 'community_resource_id' => ['community_resources', 'resource']];

    private const string MARKED_BEFORE = 'page_id, program_step_id';

    private const string MARKED = self::MARKED_BEFORE.', space_id, event_id, community_resource_id, program_stage_id';

    public function up(): void
    {
        foreach (self::TARGETS as [$table]) {
            Schema::table($table, static function (Blueprint $table) {
                // For the foreign keys of a step and of a mark only
                $table->unique(['id', 'community_id']);
            });
        }

        Schema::table('program_steps', static function (Blueprint $table) {
            foreach (array_keys(self::TARGETS) as $column) {
                $table->unsignedBigInteger($column)->nullable();
                // A target is one step of a program at most
                $table->unique(['program_id', $column]);
                // The delete of a target looks for its steps
                $table->index($column);
            }
        });
        foreach (self::TARGETS as $column => [$table, $kind]) {
            // Only the column of the target is set to null: the community of the step stays
            DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_{$column}_community_id_foreign FOREIGN KEY ({$column}, community_id) REFERENCES {$table} (id, community_id) ON DELETE SET NULL ({$column})");
            // With the check of the page and of the address, a step has at most one target
            DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_{$column}_check CHECK ({$column} IS NULL OR kind = '{$kind}')");
        }
        self::kinds(['page', 'link', 'space', 'event', 'resource']);

        Schema::table('program_marks', static function (Blueprint $table) {
            foreach (['space_id' => 'spaces', 'event_id' => 'events', 'community_resource_id' => 'community_resources', 'program_stage_id' => 'program_stages'] as $column => $target) {
                $table->unsignedBigInteger($column)->nullable();
                $table->foreign([$column, 'community_id'])->references(['id', 'community_id'])->on($target)->cascadeOnDelete();
                $table->unique(['user_id', $column]);
                $table->index($column);
            }
        });
        self::markOneOf(self::MARKED);

        Schema::table('program_enrolments', static function (Blueprint $table) {
            // The lesson that the person opened last in a course that is a step
            $table->unsignedBigInteger('last_page_id')->nullable();
            $table->index('last_page_id');
        });
        DB::statement('ALTER TABLE program_enrolments ADD CONSTRAINT program_enrolments_last_page_id_community_id_foreign FOREIGN KEY (last_page_id, community_id) REFERENCES pages (id, community_id) ON DELETE SET NULL (last_page_id)');
    }

    public function down(): void
    {
        Schema::table('program_enrolments', static function (Blueprint $table) {
            $table->dropColumn('last_page_id');
        });

        // The checks of before refuse these rows
        DB::table('program_marks')->whereNull('page_id')->whereNull('program_step_id')->delete();
        DB::table('program_steps')->whereNotIn('kind', ['page', 'link'])->delete();

        DB::statement('ALTER TABLE program_marks DROP CONSTRAINT program_marks_item_check');
        Schema::table('program_marks', static function (Blueprint $table) {
            $table->dropColumn(['space_id', 'event_id', 'community_resource_id', 'program_stage_id']);
        });
        self::markOneOf(self::MARKED_BEFORE);

        self::kinds(['page', 'link']);
        Schema::table('program_steps', static function (Blueprint $table) {
            $table->dropColumn(array_keys(self::TARGETS));
        });
        foreach (self::TARGETS as [$table]) {
            Schema::table($table, static function (Blueprint $table) {
                $table->dropUnique(['id', 'community_id']);
            });
        }
    }

    /**
     * @param  list<string>  $kinds
     */
    private static function kinds(array $kinds): void
    {
        DB::statement('ALTER TABLE program_steps DROP CONSTRAINT program_steps_kind_check');
        DB::statement("ALTER TABLE program_steps ADD CONSTRAINT program_steps_kind_check CHECK (kind IN ('".implode("', '", $kinds)."'))");
    }

    private static function markOneOf(string $columns): void
    {
        DB::statement('ALTER TABLE program_marks DROP CONSTRAINT IF EXISTS program_marks_item_check');
        DB::statement("ALTER TABLE program_marks ADD CONSTRAINT program_marks_item_check CHECK (num_nonnulls({$columns}) = 1)");
    }
};
