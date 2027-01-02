<?php

use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\InviteLink;
use App\Models\Notification;
use App\Models\StorageAlert;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The migration of the dates of an access (#1452, ADR 0088): the length on the invitations, the links and the reasons, and a
 * reason as the item of a notification.
 */

const ACCESS_DATES_MIGRATION = 'migrations/2026_12_31_200000_add_the_length_and_the_reminder_of_an_access.php';

/** The migrations after it change the same check: they go back first, and come again last */
const AFTER_THE_ACCESS_DATES = [
    'migrations/2027_01_10_100000_tell_the_managers_about_the_members.php',
    'migrations/2027_01_14_100000_tell_the_owner_about_a_question_without_an_answer.php',
    'migrations/2027_01_25_100000_tell_the_people_of_a_cohort.php',
];

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->club = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Qxdates Club']);
    AccessGroupMemberships::give($this->club, $this->c['member'], AccessReason::manual($this->c['owner']->id));
    $this->migration = new class(array_map(static fn (string $file): object => require database_path($file), [ACCESS_DATES_MIGRATION, ...AFTER_THE_ACCESS_DATES]))
    {
        /** @param  list<object>  $migrations  The oldest one first */
        public function __construct(private readonly array $migrations) {}

        public function up(): void
        {
            foreach ($this->migrations as $migration) {
                $migration->up();
            }
        }

        public function down(): void
        {
            foreach (array_reverse($this->migrations) as $migration) {
                $migration->down();
            }
        }
    };
});

/**
 * The columns, the indexes and the valid checks of the tables that the migration changes
 *
 * @return list<string>
 */
function dateTablesShape(): array
{
    $tables = "('access_group_grants', 'community_invitations', 'invite_links', 'notifications')";

    return [
        ...DB::table('information_schema.columns')->whereRaw("table_name IN $tables")->orderBy('table_name')->orderBy('column_name')->get()
            ->map(static fn (object $column): string => "$column->table_name.$column->column_name $column->data_type $column->is_nullable $column->column_default")->all(),
        ...DB::table('pg_indexes')->whereRaw("tablename IN $tables")->orderBy('indexname')->pluck('indexdef')->all(),
        ...DB::table('pg_constraint')->whereRaw("conrelid::regclass::text IN $tables")->orderBy('conname')->selectRaw("conname || ' ' || convalidated::text || ' ' || pg_get_constraintdef(oid) as definition")->pluck('definition')->all(),
    ];
}

test('the way back and the way forward give the same tables, a second run changes nothing, and the reasons stay', function () {
    $shape = dateTablesShape();
    $reasons = AccessGroupGrant::query()->pluck('cuid')->all();
    expect($reasons)->toHaveCount(1);

    $this->migration->down();
    expect(Schema::hasColumn('access_group_grants', 'access_days'))->toBeFalse()
        ->and(Schema::hasColumn('notifications', 'access_group_grant_id'))->toBeFalse();

    $this->migration->up();
    expect(dateTablesShape())->toBe($shape);
    $this->migration->up();
    expect(dateTablesShape())->toBe($shape)
        ->and(implode("\n", $shape))->not->toContain('NOT VALID')
        ->and(AccessGroupGrant::query()->pluck('cuid')->all())->toBe($reasons);
});

test('a length is 1 to 365 days, or none', function (string $table) {
    match ($table) {
        'community_invitations' => $this->c['community']->communityInvitations()->create(['email' => 'qxdates@example.com', 'role' => 'member']),
        'invite_links' => InviteLink::factory()->create(['community_id' => $this->c['community']->id]),
        default => null,
    };
    foreach ([1, 365, null] as $days) {
        expect(DB::table($table)->update(['access_days' => $days]))->toBe(1);
    }
    foreach ([0, -1, 366] as $days) {
        expect(fn () => DB::transaction(fn () => DB::table($table)->update(['access_days' => $days])))->toThrow(QueryException::class, "{$table}_access_days_check");
    }
})->with(['community_invitations', 'invite_links', 'access_group_grants']);

test('a line about an access has the reason as its one item, comes once, and goes with the reason', function () {
    $grant = AccessGroupGrant::query()->sole();
    $line = fn (array $more = []): array => [
        'cuid' => 'cqxdates'.bin2hex(random_bytes(8)), 'user_id' => $this->c['member']->id, 'community_id' => $this->c['community']->id, 'kind' => 'access_ends_soon',
        'access_group_grant_id' => $grant->id, 'dedupe_key' => 'qxdates'.bin2hex(random_bytes(4)), 'created_at' => now(), 'updated_at' => now(), ...$more,
    ];
    $insert = fn (array $more = []) => DB::transaction(fn () => DB::table('notifications')->insert($line($more)));
    $insert();

    expect(fn () => $insert(['access_group_grant_id' => null]))->toThrow(QueryException::class, 'notifications_one_item')
        ->and(fn () => $insert())->toThrow(QueryException::class, 'notifications_access_group_grant_unique')
        ->and(Notification::query()->toBase()->count())->toBe(1);

    AccessGroupMemberships::forget($this->c['community'], $this->c['member']);
    expect(Notification::query()->toBase()->count())->toBe(0);
});

test('the check of the one item counts every column of a notification that points to an item', function () {
    // Where and for whom a line is, never what it is about
    $around = ['user_id', 'actor_id', 'cohort_host_id', 'community_id', 'space_id'];
    $keys = DB::table('pg_constraint')->join('pg_attribute', static fn ($join) => $join->on('attrelid', '=', 'conrelid')->whereRaw('attnum = ANY (conkey)'))
        ->whereRaw("conrelid = 'notifications'::regclass AND contype = 'f'")->orderBy('attname')->pluck('attname')->all();
    $check = DB::table('pg_constraint')->where('conname', 'notifications_one_item')->selectRaw('pg_get_constraintdef(oid) as definition')->value('definition');
    preg_match('/^CHECK \(\(num_nonnulls\((.*)\) = 1\)\)$/', (string) $check, $match);
    $counted = explode(', ', $match[1] ?? '');
    sort($counted);

    expect(array_values(array_diff($keys, $around)))->toBe($counted)
        ->and($counted)->toContain('storage_alert_id', 'access_group_grant_id', 'member_alert_id');
});

test('the way back and the way forward keep a line about a storage', function () {
    $alert = StorageAlert::query()->create(['community_id' => $this->c['community']->id, 'percent' => 80, 'used_bytes' => 8, 'limit_bytes' => 10]);
    $line = ['user_id' => $this->c['owner']->id, 'community_id' => $this->c['community']->id, 'created_at' => now(), 'updated_at' => now()];
    DB::table('notifications')->insert(['cuid' => 'cqxstorage', 'kind' => 'storage', 'storage_alert_id' => $alert->id, 'dedupe_key' => 'qxstorage', ...$line]);
    DB::table('notifications')->insert(['cuid' => 'cqxaccess', 'kind' => 'access_ended', 'access_group_grant_id' => AccessGroupGrant::query()->sole()->id, 'dedupe_key' => 'qxaccess', ...$line]);

    $this->migration->down();
    // The code of before does not know the line about the access
    expect(DB::table('notifications')->pluck('cuid')->all())->toBe(['cqxstorage']);
    $this->migration->up();
    expect(DB::table('notifications')->pluck('cuid')->all())->toBe(['cqxstorage']);
});
