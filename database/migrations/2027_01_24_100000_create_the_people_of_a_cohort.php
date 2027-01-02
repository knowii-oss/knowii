<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The people of a cohort (#2063, ADR 0108): a kept place (`cohort_places`), and who said yes (`cohort_members`). No row of a person is without
 * the date of the yes and the number of the text that they read. Each row goes with the account, and holds the community of its cohort.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohort_places', static function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cohort_id');
            $table->unsignedBigInteger('community_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('given_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('given_at');
            $table->timestampTz('declined_at')->nullable();

            $table->unique(['cohort_id', 'user_id']);
            $table->index(['user_id', 'community_id']);
            $table->foreign(['cohort_id', 'community_id'])->references(['id', 'community_id'])->on('cohorts')->cascadeOnDelete();
        });
        DB::statement('CREATE INDEX cohort_places_given_by_id_index ON cohort_places (given_by_id) WHERE given_by_id IS NOT NULL');

        Schema::create('cohort_members', static function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cohort_id');
            $table->unsignedBigInteger('community_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('notice_at');
            $table->smallInteger('notice_version');
            $table->timestampTz('entered_at');
            $table->timestampTz('ended_at')->nullable();
            $table->string('end_reason', 16)->nullable();

            $table->unique(['cohort_id', 'user_id']);
            $table->index(['user_id', 'community_id']);
            $table->foreign(['cohort_id', 'community_id'])->references(['id', 'community_id'])->on('cohorts')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE cohort_members ADD CONSTRAINT cohort_members_notice_version_check CHECK (notice_version >= 1)');
        // Two checks: an `IN` with a null is neither true nor false, and a check lets that pass
        DB::statement("ALTER TABLE cohort_members ADD CONSTRAINT cohort_members_end_reason_check CHECK (end_reason IN ('left', 'taken_out'))");
        DB::statement('ALTER TABLE cohort_members ADD CONSTRAINT cohort_members_end_check CHECK ((ended_at IS NULL) = (end_reason IS NULL))');
        DB::statement('CREATE INDEX cohort_members_ended_at_index ON cohort_members (ended_at) WHERE ended_at IS NOT NULL');
    }

    public function down(): void
    {
        // The access of these people goes with them: the code before this migration has hosts only in the group of a cohort
        DB::statement('DELETE FROM access_group_members USING access_groups, cohort_members WHERE access_groups.id = access_group_members.access_group_id AND access_groups.cohort_id = cohort_members.cohort_id AND access_group_members.user_id = cohort_members.user_id AND cohort_members.ended_at IS NULL');
        DB::statement('DELETE FROM access_group_grants USING cohort_members WHERE access_group_grants.cohort_id = cohort_members.cohort_id AND access_group_grants.user_id = cohort_members.user_id AND cohort_members.ended_at IS NULL');
        Schema::drop('cohort_members');
        Schema::drop('cohort_places');
    }
};
