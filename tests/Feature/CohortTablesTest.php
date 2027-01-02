<?php

use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Models\AccessGroup;
use App\Models\Cohort;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\Program;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What the database holds true of the cohorts and of their people (#2062, #2063, ADR 0108), whatever the code does, and the migration up and down.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
    $this->cohort = Cohort::factory()->of($this->program)->hostedBy($this->c['member'])->havingIn($this->c['admin'])->keepingPlacesFor($this->c['moderator'])->create();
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
    'a person in it from another community' => ['cohort_members_cohort_id_community_id_foreign', fn ($t) => DB::table('cohort_members')->update(['community_id' => $t->other['community']->id])],
    'a person in it two times' => ['cohort_members_cohort_id_user_id_unique', fn ($t) => DB::table('cohort_members')->insert(array_diff_key((array) DB::table('cohort_members')->sole(), ['id' => 1]))],
    'a yes without its date' => ['notice_at', fn ($t) => DB::table('cohort_members')->update(['notice_at' => null])],
    'a yes without the number of its text' => ['notice_version', fn ($t) => DB::table('cohort_members')->update(['notice_version' => null])],
    'a yes to no text' => ['cohort_members_notice_version_check', fn ($t) => DB::table('cohort_members')->update(['notice_version' => 0])],
    'an end without its reason' => ['cohort_members_end_check', fn ($t) => DB::table('cohort_members')->update(['ended_at' => now()])],
    'a reason without its end' => ['cohort_members_end_check', fn ($t) => DB::table('cohort_members')->update(['end_reason' => 'left'])],
    'another end' => ['cohort_members_end_reason_check', fn ($t) => DB::table('cohort_members')->update(['ended_at' => now(), 'end_reason' => 'bored'])],
    'two places for one person' => ['cohort_places_cohort_id_user_id_unique', fn ($t) => DB::table('cohort_places')->insert(array_diff_key((array) DB::table('cohort_places')->sole(), ['id' => 1]))],
    'a place in another community' => ['cohort_places_cohort_id_community_id_foreign', fn ($t) => DB::table('cohort_places')->update(['community_id' => $t->other['community']->id])],
    'two open reasons of one cohort' => ['access_group_grants_cohort_open_unique', fn ($t) => DB::table('access_group_grants')->insert([...array_diff_key((array) DB::table('access_group_grants')->where('user_id', $t->c['member']->id)->sole(), ['id' => 1]), 'cuid' => 'another'])],
]);

test('the migration goes back and comes again: the groups and the reasons of the people stay, the ones of the cohorts go', function () {
    inGroup($this->club, $this->c['member']);
    // The code before the messages cannot read their lines, their emails and their switch
    $whom = ['user_id' => $this->c['moderator']->id];
    Notification::query()->create([...$whom, 'community_id' => $this->cohort->community_id, 'kind' => KnowiiNotificationKind::CohortPlace, 'cohort_id' => $this->cohort->id, 'dedupe_key' => 'cohort_place']);
    foreach ([KnowiiNotificationEmailGroup::Cohorts, KnowiiNotificationEmailGroup::Events] as $group) {
        NotificationEmailChoice::query()->create([...$whom, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);
        MailDelivery::query()->create([...$whom, 'kind' => KnowiiMailKind::from($group->value), 'status' => KnowiiMailDeliveryStatus::Sent]);
    }
    $messages = require database_path('migrations/2027_01_25_100000_tell_the_people_of_a_cohort.php');
    $messages->down();
    expect(DB::table('notifications')->count())->toBe(0)->and(DB::table('mail_deliveries')->pluck('kind')->all())->toBe(['events'])
        ->and(DB::table('notification_email_choices')->pluck('group')->all())->toBe(['events']);
    $people = require database_path('migrations/2027_01_24_100000_create_the_people_of_a_cohort.php');
    $people->down();
    // The code of before knows hosts only in the group of a cohort
    expect(Schema::hasTable('cohort_members') || Schema::hasTable('cohort_places'))->toBeFalse()
        ->and($this->cohort->accessGroup->members()->pluck('users.id')->all())->toBe([$this->c['member']->id])
        ->and(DB::table('access_group_grants')->where('kind', 'cohort')->pluck('user_id')->all())->toBe([$this->c['member']->id]);
    $migration = require database_path('migrations/2027_01_23_100000_create_the_cohorts_of_a_program.php');
    $migration->down();
    expect(Schema::hasTable('cohorts') || Schema::hasTable('cohort_hosts') || Schema::hasColumn('access_groups', 'cohort_id') || Schema::hasColumn('access_group_grants', 'cohort_id'))->toBeFalse()
        ->and(DB::table('access_groups')->pluck('name')->all())->toBe(['Club'])
        ->and(DB::table('access_group_grants')->pluck('kind')->all())->toBe(['manual'])
        ->and(DB::table('access_group_members')->count())->toBe(1);

    // A second run of a step that is there changes nothing
    $migration->up();
    $migration->up();
    $people->up();
    $messages->up();
    $messages->up();
    $invalid = DB::table('pg_constraint')->whereRaw("conrelid IN ('access_group_grants'::regclass, 'notifications'::regclass) AND NOT convalidated")->count();
    expect($invalid)->toBe(0)->and(Cohort::factory()->of($this->program)->hostedBy($this->c['member'])->create()->accessGroup->members()->count())->toBe(1);
});
