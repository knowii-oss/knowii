<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cohorts of a program (#2062, ADR 0108): `cohorts`, `cohort_hosts`, the one access group of each cohort
 * (`access_groups.cohort_id`) and the reason `cohort` of an access (`access_group_grants.cohort_id`).
 *
 * Every key of a cohort holds its community too, so nothing of it belongs to another one. The program has no cascade: a program
 * with a cohort stays. A delete of the community takes the programs and the cohorts in one statement.
 *
 * The checks and the key of the reasons are added `NOT VALID`, then validated in steps of their own, as in
 * 2026_12_18_100100_add_notice_to_chat_messages. Each step runs only when its result is missing, so a run that stopped half way goes on
 * from there. The values are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string KINDS = "'manual', 'invitation', 'invite_link', 'new_member', 'rule'";

    public function up(): void
    {
        DB::transaction(static function () {
            if (Schema::hasTable('cohorts')) {
                return;
            }
            Schema::create('cohorts', static function (Blueprint $table) {
                $table->id();
                $table->string('cuid')->unique();
                $table->foreignId('community_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('program_id');
                $table->string('title', 100);
                $table->string('slug', 128);
                $table->string('state', 16)->default('draft');
                $table->string('entry', 16)->default('named');
                $table->date('starts_on');
                $table->date('ends_on');
                $table->date('entry_until')->nullable();
                $table->string('time_zone', 64);
                $table->integer('places')->nullable();
                $table->timestampTz('opened_at')->nullable();
                $table->timestampsTz();

                $table->unique(['id', 'community_id']);
                $table->unique(['id', 'program_id']);
                $table->unique(['program_id', 'slug']);
                $table->index(['community_id', 'ends_on']);
                $table->foreign(['program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->noActionOnDelete();
            });
            DB::statement("ALTER TABLE cohorts ADD CONSTRAINT cohorts_state_check CHECK (state IN ('draft', 'open', 'closed'))");
            DB::statement("ALTER TABLE cohorts ADD CONSTRAINT cohorts_entry_check CHECK (entry IN ('named', 'door'))");
            DB::statement('ALTER TABLE cohorts ADD CONSTRAINT cohorts_ends_on_check CHECK (ends_on >= starts_on)');
            DB::statement('ALTER TABLE cohorts ADD CONSTRAINT cohorts_places_check CHECK (places BETWEEN 1 AND 500)');
            DB::statement("CREATE INDEX cohorts_starts_on_index ON cohorts (starts_on) WHERE state <> 'draft'");

            Schema::create('cohort_hosts', static function (Blueprint $table) {
                $table->unsignedBigInteger('cohort_id');
                $table->unsignedBigInteger('community_id');
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestampTz('added_at')->useCurrent();

                $table->primary(['cohort_id', 'user_id']);
                $table->index(['user_id', 'community_id']);
                $table->foreign(['cohort_id', 'community_id'])->references(['id', 'community_id'])->on('cohorts')->cascadeOnDelete();
            });
        });

        DB::transaction(static function () {
            if (Schema::hasColumn('access_groups', 'cohort_id')) {
                return;
            }
            Schema::table('access_groups', static function (Blueprint $table) {
                $table->unsignedBigInteger('cohort_id')->nullable()->unique();
                $table->foreign(['cohort_id', 'community_id'])->references(['id', 'community_id'])->on('cohorts')->cascadeOnDelete();
            });
            // A new member never gets the group of a cohort by the join
            DB::statement('ALTER TABLE access_groups ADD CONSTRAINT access_groups_cohort_check CHECK (cohort_id IS NULL OR NOT for_new_members)');
        });

        DB::transaction(static function () {
            if (Schema::hasColumn('access_group_grants', 'cohort_id')) {
                return;
            }
            Schema::table('access_group_grants', static fn (Blueprint $table) => $table->unsignedBigInteger('cohort_id')->nullable());
            DB::statement('ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_cohort_id_foreign FOREIGN KEY (cohort_id) REFERENCES cohorts (id) ON DELETE CASCADE NOT VALID');
            DB::statement('ALTER TABLE access_group_grants DROP CONSTRAINT access_group_grants_kind_check');
            DB::statement('ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_kind_check CHECK (kind IN ('.self::KINDS.", 'cohort')) NOT VALID");
            DB::statement("ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_cohort_check CHECK ((kind = 'cohort') = (cohort_id IS NOT NULL)) NOT VALID");
        });
        foreach (['cohort_id_foreign', 'kind_check', 'cohort_check'] as $name) {
            DB::statement("ALTER TABLE access_group_grants VALIDATE CONSTRAINT access_group_grants_{$name}");
        }
        // One open reason of a cohort for a person, and the delete of a cohort
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS access_group_grants_cohort_open_unique ON access_group_grants (cohort_id, user_id) WHERE ended_at IS NULL AND cohort_id IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS access_group_grants_cohort_id_index ON access_group_grants (cohort_id) WHERE cohort_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::transaction(static function () {
            // The groups and the reasons of the cohorts go with them: the code before this migration does not know these
            DB::table('cohorts')->delete();
            // The checks, the keys and the indexes of a column go with it
            DB::statement('ALTER TABLE access_group_grants DROP CONSTRAINT access_group_grants_kind_check');
            Schema::table('access_group_grants', static fn (Blueprint $table) => $table->dropColumn('cohort_id'));
            DB::statement('ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_kind_check CHECK (kind IN ('.self::KINDS.'))');
            Schema::table('access_groups', static fn (Blueprint $table) => $table->dropColumn('cohort_id'));
            Schema::drop('cohort_hosts');
            Schema::drop('cohorts');
        });
    }
};
