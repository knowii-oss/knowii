<?php

use App\Constants;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\InviteLink;
use App\Models\Space;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/*
 * The migration that gives each membership of an access group its reasons (#1452, ADR 0088): nobody gains or loses an access,
 * each flag of before is one reason, and the way back gives the flags again.
 */

const ACCESS_REASONS_MIGRATION = 'migrations/2026_12_30_100000_keep_the_reasons_of_an_access.php';

/** The migrations after it that need its table, or the check of the notifications that names it: they go back first, and come again last */
const AFTER_THE_REASONS_MIGRATION = 'migrations/2026_12_31_200000_add_the_length_and_the_reminder_of_an_access.php';
const AFTER_THE_DATES_MIGRATION = 'migrations/2027_01_10_100000_tell_the_managers_about_the_members.php';
const COHORTS_MIGRATION = 'migrations/2027_01_23_100000_create_the_cohorts_of_a_program.php';
const COHORT_PEOPLE_MIGRATION = 'migrations/2027_01_24_100000_create_the_people_of_a_cohort.php';
const COHORT_MESSAGES_MIGRATION = 'migrations/2027_01_25_100000_tell_the_people_of_a_cohort.php';

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $group = fn (string $name, ?int $communityId = null): AccessGroup => AccessGroup::query()->create(['community_id' => $communityId ?? $this->community->id, 'name' => $name]);
    $this->club = $group('Qxmove Club');
    $this->cohort = $group('Qxmove Cohort');
    $this->nobody = $group('Qxmove Nobody');
    $this->other = communityWithMembers();
    $this->elsewhere = $group('Qxmove Elsewhere', $this->other['community']->id);
    $this->space = Space::factory()->create(['community_id' => $this->community->id, 'type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $this->space->accessGroups()->attach($this->club);
    $this->migration = new class(require database_path(ACCESS_REASONS_MIGRATION), require database_path(AFTER_THE_REASONS_MIGRATION), require database_path(AFTER_THE_DATES_MIGRATION), require database_path(COHORTS_MIGRATION), require database_path(COHORT_PEOPLE_MIGRATION), require database_path(COHORT_MESSAGES_MIGRATION))
    {
        public function __construct(public readonly object $reasons, public readonly object $after, public readonly object $last, public readonly object $cohorts, public readonly object $people, public readonly object $messages) {}

        public function up(): void
        {
            $this->reasons->up();
            $this->after->up();
            $this->last->up();
            $this->cohorts->up();
            $this->people->up();
            $this->messages->up();
        }

        public function down(): void
        {
            $this->messages->down();
            $this->people->down();
            $this->cohorts->down();
            $this->last->down();
            $this->after->down();
            $this->reasons->down();
        }
    };
});

/**
 * Every row of the memberships that decides on access, whole
 *
 * @return list<string>
 */
function membershipsOfNow(): array
{
    return DB::table('access_group_members')->orderBy('id')->get(['id', 'access_group_id', 'user_id', 'created_at'])
        ->map(static fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
}

/**
 * The flags as the code of before wrote them
 */
function flagged(AccessGroup $group, User $user, bool $manual, bool $byRule, string $at = '2026-12-01 08:00:00.123456+00'): void
{
    DB::table('access_group_members')->insert(['access_group_id' => $group->id, 'user_id' => $user->id, 'manual' => $manual, 'by_rule' => $byRule, 'created_at' => $at]);
}

/**
 * The columns, the indexes and the checks of the tables that the migration changes
 *
 * @return list<string>
 */
function reasonTablesShape(): array
{
    $tables = "('access_group_members', 'access_group_grants', 'community_invitations')";

    return [
        ...DB::table('information_schema.columns')->whereRaw("table_name IN $tables")->orderBy('table_name')->orderBy('column_name')->get()
            ->map(static fn (object $column): string => "$column->table_name.$column->column_name $column->data_type $column->is_nullable $column->column_default")->all(),
        ...DB::table('pg_indexes')->whereRaw("tablename IN $tables")->orderBy('indexname')->pluck('indexdef')->all(),
        ...DB::table('pg_constraint')->whereRaw("conrelid::regclass::text IN $tables")->orderBy('conname')->selectRaw("conname || ' ' || pg_get_constraintdef(oid) as definition")->pluck('definition')->all(),
    ];
}

test('every membership is the same before and after, and each flag is one reason', function () {
    [$owner, $admin, $moderator, $member] = [$this->c['owner'], $this->c['admin'], $this->c['moderator'], $this->c['member']];
    $this->migration->down();
    flagged($this->club, $member, true, false);
    flagged($this->club, $moderator, false, true);
    // One person has both flags
    flagged($this->club, $admin, true, true);
    flagged($this->cohort, $owner, true, false);
    // A row of before for a person who is not a member: the migration changes no row
    flagged($this->cohort, $this->c['outsider'], true, false);
    flagged($this->elsewhere, $this->other['member'], false, true);
    $rows = membershipsOfNow();
    $people = [...array_values(array_filter($this->c, static fn (mixed $value): bool => $value instanceof User)), $this->other['member']];
    $readers = fn (): array => array_map(fn (User $user): bool => Gate::forUser(User::query()->findOrFail($user->id))->check('view', Space::query()->findOrFail($this->space->id)), $people);
    $before = $readers();

    $this->migration->up();

    expect(membershipsOfNow())->toBe($rows)
        ->and($readers())->toBe($before)
        ->and($before)->toContain(true)->toContain(false)
        ->and(reasonsFor($this->club, $member))->toBe(['manual'])
        ->and(reasonsFor($this->club, $moderator))->toBe(['rule'])
        ->and(reasonsFor($this->club, $admin))->toBe(['manual', 'rule'])
        ->and(reasonsFor($this->cohort, $owner))->toBe(['manual'])
        ->and(reasonsFor($this->cohort, $this->c['outsider']))->toBe(['manual'])
        ->and(reasonsFor($this->elsewhere, $this->other['member']))->toBe(['rule'])
        ->and(AccessGroupGrant::query()->where('access_group_id', $this->nobody->id)->count())->toBe(0)
        ->and(AccessGroupGrant::query()->count())->toBe(7);

    // Each membership has one active reason or more, and each reason a membership, in the community of the group
    expect(DB::table('access_group_members as m')->whereNotExists(fn ($grants) => $grants->from('access_group_grants as g')->whereColumn('g.access_group_id', 'm.access_group_id')->whereColumn('g.user_id', 'm.user_id')->whereNull('g.ended_at'))->count())->toBe(0)
        ->and(DB::table('access_group_grants as g')->whereNotExists(fn ($members) => $members->from('access_group_members as m')->whereColumn('g.access_group_id', 'm.access_group_id')->whereColumn('g.user_id', 'm.user_id'))->count())->toBe(0)
        ->and(AccessGroupGrant::query()->where('community_id', $this->other['community']->id)->pluck('access_group_id')->all())->toBe([$this->elsewhere->id]);
    foreach (AccessGroupGrant::query()->get() as $grant) {
        expect($grant->cuid)->toMatch(Constants::CUID_PATTERN)
            ->and($grant->starts_at->toDateString())->toBe('2026-12-01')
            ->and($grant->starts_at->isPast())->toBeTrue()
            ->and([$grant->ends_at, $grant->ended_at, $grant->granted_by_id])->toBe([null, null, null])
            ->and($grant->note)->toBe($grant->kind->value === 'manual' ? 'Given before the reasons were kept' : null);
    }
});

test('a membership of a join through a link that gives the group has the link as its reason', function () {
    $person = fn (): User => tap(User::factory()->withUserProfile()->create(), fn (User $user) => $this->community->users()->attach($user, ['role' => 'member']));
    [$joined, $later, $byAnother] = [$person(), $person(), $person()];
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $link->accessGroups()->attach($this->club);
    $bare = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $this->migration->down();
    $use = fn (InviteLink $of, User $user) => DB::table('invite_link_uses')->insert(['invite_link_id' => $of->id, 'user_id' => $user->id, 'created_at' => '2026-12-01 08:00:00+00']);
    $use($link, $joined);
    $use($link, $later);
    $use($bare, $byAnother);
    flagged($this->club, $joined, true, true, '2026-12-01 08:00:01+00');
    // Another group on the same day, and the same group days after the join: a manager gave them
    flagged($this->cohort, $joined, true, false, '2026-12-01 08:00:01+00');
    flagged($this->club, $later, true, false, '2026-12-04 08:00:00+00');
    flagged($this->club, $byAnother, true, false, '2026-12-01 08:00:01+00');

    $this->migration->up();

    expect(reasonsFor($this->club, $joined))->toBe(['invite_link', 'rule'])
        ->and(reasonsFor($this->cohort, $joined))->toBe(['manual'])
        ->and(reasonsFor($this->club, $later))->toBe(['manual'])
        ->and(reasonsFor($this->club, $byAnother))->toBe(['manual'])
        ->and(AccessGroupGrant::query()->whereNotNull('invite_link_id')->sole()->only(['user_id', 'invite_link_id', 'note']))
        ->toBe(['user_id' => $joined->id, 'invite_link_id' => $link->id, 'note' => null]);
});

test('the memberships are locked before the copy, and the accounts, the links and the groups only after the copy and the indexes', function () {
    $this->migration->down();
    $statements = [];
    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    $this->migration->reasons->up();

    $places = static fn (string $pattern): array => array_keys(preg_grep($pattern, $statements) ?: []);
    $foreign = $places('/^alter table "access_group_grants" .*foreign key/');
    expect($statements[0])->toBe('lock table access_group_members in share row exclusive mode')
        ->and($foreign)->toHaveCount(6)
        ->and(min($foreign))->toBeGreaterThan(max($places('/^insert into access_group_grants/')))
        ->and(min($foreign))->toBeGreaterThan(max($places('/^create (unique )?index "?access_group_grants/')));
    $this->migration->after->up();
});

test('the way back gives the flags again, and the tables have the same shape after both ways', function () {
    $shape = reasonTablesShape();
    inGroup($this->club, $this->c['member']);
    foreach (['admin' => 'manual', 'moderator' => 'none'] as $role => $also) {
        AccessGroupMemberships::give($this->club, $this->c[$role], AccessReason::rule());
        if ($also === 'manual') {
            inGroup($this->club, $this->c[$role]);
        }
    }
    $rows = membershipsOfNow();

    $this->migration->down();

    expect(Schema::hasTable('access_group_grants'))->toBeFalse()
        ->and(Schema::hasColumn('community_invitations', 'invited_by_id'))->toBeFalse()
        ->and(membershipsOfNow())->toBe($rows)
        ->and(DB::table('access_group_members')->orderBy('id')->get(['manual', 'by_rule'])->map(static fn (object $row): array => [$row->manual, $row->by_rule])->all())
        ->toBe([[true, false], [true, true], [false, true]]);

    $this->migration->up();
    expect(reasonTablesShape())->toBe($shape)->and(membershipsOfNow())->toBe($rows);
});

test('the way back reads only the reasons that hold', function () {
    foreach (['member', 'moderator'] as $role) {
        inGroup($this->club, $this->c[$role]);
        AccessGroupMemberships::give($this->club, $this->c[$role], AccessReason::rule());
    }
    AccessGroupMemberships::releaseRule($this->club->id, $this->c['member']->id);
    AccessGroupMemberships::takeAway($this->club, $this->c['moderator'], $this->c['owner']);

    $this->migration->down();

    $flags = fn (string $role): array => (array) DB::table('access_group_members')->where('user_id', $this->c[$role]->id)->sole(['manual', 'by_rule']);
    expect($flags('member'))->toBe(['manual' => true, 'by_rule' => false])
        ->and($flags('moderator'))->toBe(['manual' => false, 'by_rule' => true]);
    $this->migration->up();
});
