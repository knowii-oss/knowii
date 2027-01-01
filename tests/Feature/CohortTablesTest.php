<?php

use App\Models\AccessGroup;
use App\Models\Cohort;
use App\Models\Program;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What the database holds true of the cohorts (#2062, ADR 0108), whatever the code does, and the migration up and down.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
    $this->cohort = Cohort::factory()->of($this->program)->hostedBy($this->c['member'])->create();
    $this->other = communityWithMembers();
    $this->club = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Club']);
});

test('the database refuses what a cohort cannot be', function (string $constraint, Closure $write) {
    expect(fn () => DB::transaction(fn () => $write($this)))->toThrow(QueryException::class, $constraint);
})->with([
    'another state' => ['cohorts_state_check', fn ($t) => DB::table('cohorts')->update(['state' => 'over'])],
    'another entry' => ['cohorts_entry_check', fn ($t) => DB::table('cohorts')->update(['entry' => 'paid'])],
    'an end before the start' => ['cohorts_ends_on_check', fn ($t) => DB::table('cohorts')->update(['ends_on' => '2020-01-01'])],
    '501 places' => ['cohorts_places_check', fn ($t) => DB::table('cohorts')->update(['places' => 501])],
    'the program of another community' => ['cohorts_program_id_community_id_foreign', fn ($t) => DB::table('cohorts')->insert([...array_diff_key((array) DB::table('cohorts')->sole(), ['id' => 1]), 'cuid' => 'another', 'slug' => 'another', 'community_id' => $t->other['community']->id])],
    'no program any more' => ['cohorts_program_id_community_id_foreign', fn ($t) => DB::table('programs')->delete()],
    'a host of another community' => ['cohort_hosts_cohort_id_community_id_foreign', fn ($t) => DB::table('cohort_hosts')->update(['community_id' => $t->other['community']->id])],
    'a host two times' => ['cohort_hosts_pkey', fn ($t) => DB::table('cohort_hosts')->insert(['cohort_id' => $t->cohort->id, 'community_id' => $t->cohort->community_id, 'user_id' => $t->c['member']->id])],
    'two groups of one cohort' => ['access_groups_cohort_id_unique', fn ($t) => DB::table('access_groups')->where('id', $t->club->id)->update(['cohort_id' => $t->cohort->id])],
    'a reason of a cohort without the cohort' => ['access_group_grants_cohort_check', fn ($t) => DB::table('access_group_grants')->update(['cohort_id' => null])],
    'a cohort with another reason' => ['access_group_grants_cohort_check', fn ($t) => DB::table('access_group_grants')->update(['kind' => 'manual'])],
    'two open reasons of one cohort' => ['access_group_grants_cohort_open_unique', fn ($t) => DB::table('access_group_grants')->insert([...array_diff_key((array) DB::table('access_group_grants')->sole(), ['id' => 1]), 'cuid' => 'another'])],
]);

test('the migration goes back and comes again: the groups and the reasons of the people stay, the ones of the cohorts go', function () {
    inGroup($this->club, $this->c['member']);
    $migration = require database_path('migrations/2027_01_21_100000_create_the_cohorts_of_a_program.php');
    $migration->down();
    expect(Schema::hasTable('cohorts') || Schema::hasTable('cohort_hosts') || Schema::hasColumn('access_groups', 'cohort_id') || Schema::hasColumn('access_group_grants', 'cohort_id'))->toBeFalse()
        ->and(DB::table('access_groups')->pluck('name')->all())->toBe(['Club'])
        ->and(DB::table('access_group_grants')->pluck('kind')->all())->toBe(['manual'])
        ->and(DB::table('access_group_members')->count())->toBe(1);

    // A second run of a step that is there changes nothing
    $migration->up();
    $migration->up();
    $invalid = DB::table('pg_constraint')->whereRaw("conrelid = 'access_group_grants'::regclass AND NOT convalidated")->count();
    expect($invalid)->toBe(0)->and(Cohort::factory()->of($this->program)->hostedBy($this->c['member'])->create()->accessGroup->members()->count())->toBe(1);
});
