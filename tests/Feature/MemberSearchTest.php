<?php

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Search\BuildSearch;
use App\ApiRoutes;
use App\Contracts\Search\BuildsSearch;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiMemberSort;
use App\Models\Community;
use App\Models\User;
use App\Support\AdvisoryLocks;
use App\Support\CommunityMemberQuery;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchText;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/*
 * The search of the members (#123, ADR 0099): `users.name_words` holds the words of the username and of the name, without capitals and
 * accents, and CommunityMemberQuery reads them for every list of members. The rules of the words are in SearchTextTest, and the rest
 * of the lists in MemberDirectoryTest and MemberListVisibilityTest.
 */

beforeEach(function () {
    $this->owner = memberSearchPerson('ms-owner', 'Olive Zimmer');
    $this->community = Community::factory()->create(['owner_id' => $this->owner->id]);
});

/**
 * A person, in the community of the test when a role is given
 */
function memberSearchPerson(string $username, string $name, ?KnowiiCommunityMemberRole $role = null, bool $isListed = true): User
{
    $user = User::factory()->withUserProfile()->create(['username' => $username, 'name' => $name, 'show_in_member_list' => $isListed]);
    if ($role !== null) {
        test()->community->users()->attach($user, ['role' => $role]);
    }

    return $user;
}

/**
 * The usernames that a reader finds, by username. The owner reads when no one is named
 *
 * @return list<string>
 */
function memberSearch(string $text, ?User $reader = null): array
{
    return CommunityMemberQuery::for(test()->community, ($reader ?? test()->owner)->fresh(), $text, KnowiiMemberSort::Name)
        ->get()->pluck('username')->sort()->values()->all();
}

/**
 * Accounts of before: without words, and the build did not run
 */
function memberSearchBefore(User ...$users): void
{
    DB::table('users')->when($users !== [], static fn ($query) => $query->whereIn('id', array_column($users, 'id')))->update(['name_words' => null, 'name_words_version' => null]);
    DB::table('search_builds')->delete();
}

/**
 * What `search_builds` says now, to put it back after a test without its transaction
 *
 * @return list<array<string, mixed>>
 */
function memberSearchBuilt(): array
{
    return array_values(DB::table('search_builds')->get()->map(static fn (object $row): array => (array) $row)->all());
}

/**
 * The accounts without words
 */
function memberSearchLeft(): int
{
    return DB::table('users')->whereNull('name_words')->count();
}

// ---------------------------------------------------------------------------------------------------------------------
// Who finds whom
// ---------------------------------------------------------------------------------------------------------------------

test('a list of members finds a name without its accents, a part of it, and a name with an apostrophe (#123)', function () {
    $member = KnowiiCommunityMemberRole::Member;
    memberSearchPerson('ms-1', 'Søren Øster', $member);
    memberSearchPerson('ms-2', 'Élodie Müller', $member);
    memberSearchPerson('ms-3', "Mia O'Brien", $member);
    memberSearchPerson('ms-4', 'Tom Obrien', $member);
    memberSearchPerson('soren-5', 'Anne-Marie Petit', $member);
    memberSearchPerson('ms-6', 'Soren Outside');

    // The question, and who is found, written by hand
    $expected = [
        'soren' => ['ms-1', 'soren-5'],
        'Søren' => ['ms-1', 'soren-5'],
        'SØR' => ['ms-1', 'soren-5'],
        'oren' => [],
        'elodie' => ['ms-2'],
        'mull' => ['ms-2'],
        'muller elo' => ['ms-2'],
        "O'Brien" => ['ms-3', 'ms-4'],
        'O’Brien' => ['ms-3', 'ms-4'],
        'obrien' => ['ms-3', 'ms-4'],
        'brien' => ['ms-3'],
        'annemarie' => ['soren-5'],
        'anne marie' => ['soren-5'],
        // One letter, a space at its end, an "@" before it
        'e' => ['ms-2'],
        'm' => ['ms-1', 'ms-2', 'ms-3', 'ms-4', 'ms-owner', 'soren-5'],
        ' petit ' => ['soren-5'],
        '@soren' => ['ms-1', 'soren-5'],
        // Both words, not one of them
        'soren petit' => ['soren-5'],
        'soren muller' => [],
        // Signs alone find nobody, and nothing is no search
        '%' => [],
        "'" => [],
        '" & !' => [],
        '' => ['ms-1', 'ms-2', 'ms-3', 'ms-4', 'ms-owner', 'soren-5'],
    ];
    $found = [];
    foreach (array_keys($expected) as $text) {
        $found[$text] = memberSearch((string) $text);
    }
    expect($found)->toBe($expected);
});

test('the search finds the people that the reader can find, with the hidden and the blocked ones as before (#123, #1466)', function (bool $isBuilt) {
    $member = KnowiiCommunityMemberRole::Member;
    $this->owner->forceFill(['name' => 'Søren Owner', 'show_in_member_list' => false])->save();
    $admin = memberSearchPerson('ms-admin', 'Søren Admin', KnowiiCommunityMemberRole::Admin, isListed: false);
    $moderator = memberSearchPerson('ms-moderator', 'Søren Moderator', KnowiiCommunityMemberRole::Moderator, isListed: false);
    $reader = memberSearchPerson('ms-reader', 'Søren Reader', $member);
    $hidden = memberSearchPerson('ms-hidden', 'Søren Hidden', $member, isListed: false);
    $blocked = memberSearchPerson('ms-blocked', 'Søren Blocked', $member);
    $blocks = memberSearchPerson('ms-blocks', 'Søren Blocks', $member);
    app(BlocksMembers::class)->block($reader, $blocked);
    app(BlocksMembers::class)->block($blocks, $reader);
    // A member of another community, and a person of no community
    Community::factory()->create()->users()->attach(memberSearchPerson('ms-elsewhere', 'Søren Elsewhere'), ['role' => $member]);
    memberSearchPerson('ms-nowhere', 'Søren Nowhere');
    if (! $isBuilt) {
        memberSearchBefore();
    }

    // The team is always listed, and a block changes nothing
    $listed = ['ms-admin', 'ms-blocked', 'ms-blocks', 'ms-moderator', 'ms-owner', 'ms-reader'];
    $everybody = ['ms-admin', 'ms-blocked', 'ms-blocks', 'ms-hidden', 'ms-moderator', 'ms-owner', 'ms-reader'];
    $find = fn (User $who): array => memberSearch('søren', $who);

    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_members' => false]]);
    expect($find($reader))->toBe($listed)
        ->and($find($blocked))->toBe($listed)
        ->and($find($blocks))->toBe($listed)
        ->and($find($moderator))->toBe($listed)
        ->and($find($hidden))->toBe($everybody)
        ->and($find($admin))->toBe($everybody)
        ->and($find($this->owner))->toBe($everybody)
        // The exact username does not find a hidden person either
        ->and(memberSearch('ms-hidden', $reader))->toBe([])
        ->and(memberSearch('ms-hidden', $hidden))->toBe(['ms-hidden']);

    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_members' => true]]);
    expect($find($moderator))->toBe($everybody);
})->with(['the words' => [true], 'the search of before the words' => [false]]);

test('the page, the API list and its count give the same people, and the usernames come first (#123)', function () {
    $member = KnowiiCommunityMemberRole::Member;
    memberSearchPerson('ms-a', 'Søren Aa', $member);
    memberSearchPerson('soren', 'Zed Zz', $member);
    $this->actingAs($this->owner->fresh(), 'web');

    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    $this->getJson($path.'?'.http_build_query(['query' => 'Søren']))->assertOk()
        ->assertJsonPath('data.*.username', ['soren', 'ms-a'])
        ->assertJsonPath('metadata.pagination.totalCount', 2)
        // The words stay on the server
        ->assertJsonMissingPath('data.0.name_words');
    $this->get(route('members.index', ['communitySlug' => $this->community->slug, 'query' => 'soren']))->assertOk()
        ->assertInertia(fn ($page) => $page->where('members.items.0.username', 'ms-a')->where('members.items.1.username', 'soren')->where('members.pagination.totalCount', 2));
});

// ---------------------------------------------------------------------------------------------------------------------
// Who writes the words
// ---------------------------------------------------------------------------------------------------------------------

test('a sign-up writes the words of the name (#123)', function () {
    $user = app(CreateNewUser::class)->createAccount('Søren Kjær', 'soren@example.com', null, true);
    $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);

    expect(memberSearch('kjaer'))->toBe([$user->username])
        ->and(memberSearch($user->username))->toBe([$user->username])
        ->and($user->fresh()->name_words_version)->toBe(SearchText::VERSION);
});

test('a change of the name or of the username finds the person by the new one only (#123)', function () {
    $user = memberSearchPerson('grace-old', 'Grace Hopper', KnowiiCommunityMemberRole::Member);
    $update = fn (array $input) => app(UpdatesUserProfileInformation::class)->update($user->fresh(), ['email' => $user->email, ...$input]);

    $update(['name' => 'Gràce Müller']);
    expect(memberSearch('muller'))->toBe(['grace-old'])
        ->and(memberSearch('hopper'))->toBe([])
        ->and(memberSearch('grace-old'))->toBe(['grace-old']);

    $update(['username' => 'lovelace-new']);
    expect(memberSearch('lovelace'))->toBe(['lovelace-new'])
        ->and(memberSearch('old'))->toBe([])
        ->and(memberSearch('muller'))->toBe(['lovelace-new']);

    // Both in one save
    $update(['name' => 'Ada Byron', 'username' => 'ada-byron']);
    expect(memberSearch('byron'))->toBe(['ada-byron'])
        ->and(memberSearch('muller'))->toBe([])
        ->and(memberSearch('lovelace'))->toBe([]);

    // Another change of the account leaves the words
    $words = $user->fresh()->name_words;
    $update(['name' => 'Ada Byron', 'bio' => 'Kumquat']);
    expect($user->fresh()->name_words)->toBe($words)->and(memberSearch('kumquat'))->toBe([]);
});

test('a change of the name and one of the username at the same moment both count (#123)', function () {
    withoutTestTransaction(function () {
        $user = memberSearchPerson('ms-before', 'Grace Before');
        // Each request has read the account before the other one ends
        $first = User::query()->findOrFail($user->id);
        $second = User::query()->findOrFail($user->id);

        changesAtTheSameMoment(
            static fn () => $first->forceFill(['name' => 'Grace Kjær'])->save(),
            static function () use ($second): bool {
                $again = clone $second;

                return DB::transaction(static fn (): bool => $again->setConnection(DB::getDefaultConnection())->forceFill(['username' => 'ms-after'])->save());
            },
            '/^select .* from "users" .* for no key update/',
        );

        $words = DB::table('users')->where('id', $user->id)->value('name_words');
        expect($words)->toContain("'kjaer'")->toContain("'after'")->not->toContain("'before'");
    });
});

test('the words go with the account (#123)', function () {
    $user = memberSearchPerson('ms-gone', 'Quentin Kumquat', KnowiiCommunityMemberRole::Member);
    expect(memberSearch('kumquat'))->toBe(['ms-gone']);

    app(DeletesAccounts::class)->delete($user->fresh());

    expect(memberSearch('kumquat'))->toBe([])
        ->and(DB::table('users')->whereRaw("name_words @@ 'kumquat'::tsquery")->count())->toBe(0);
});

test('the seeders write the words (#123)', function () {
    $this->seed(DatabaseSeeder::class);

    expect(memberSearchLeft())->toBe(0)
        ->and(DB::table('users')->whereRaw("name_words @@ 'lovelace'::tsquery")->pluck('username')->all())->toBe(['ada-lovelace']);
});

test('the words of a name leave the server in no answer and in no export (#123)', function () {
    $user = memberSearchPerson('ms-export', 'Quentin Kumquat')->fresh();

    expect($user->name_words)->toContain("'kumquat'")
        ->and($user->toArray())->not->toHaveKeys(['name_words', 'name_words_version'])
        ->and((string) $user->toResource()->toJson())->not->toContain('name_words');

    $path = app(ExportsUsers::class)->export($user);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = '';
    for ($number = 0; $number < $zip->numFiles; $number++) {
        $files .= $zip->getFromIndex($number);
    }
    $zip->close();
    unlink($path);
    expect($files)->toContain('Quentin Kumquat')->not->toContain('name_words');
});

// ---------------------------------------------------------------------------------------------------------------------
// The accounts of before
// ---------------------------------------------------------------------------------------------------------------------

test('`search:build` writes the words that are missing or old, and nothing else (#123)', function () {
    $old = memberSearchPerson('ms-old', 'Søren Old', KnowiiCommunityMemberRole::Member);
    $right = memberSearchPerson('ms-right', 'Søren Right', KnowiiCommunityMemberRole::Member);
    memberSearchBefore($this->owner, $old);
    // Words of older rules
    DB::table('users')->where('id', $old->id)->update(['name_words' => "'wrong':1", 'name_words_version' => SearchText::VERSION - 1, 'updated_at' => '2026-01-01 10:00:00']);
    $rightBefore = (array) DB::table('users')->where('id', $right->id)->selectRaw('*, xmin')->first();

    expect(app(BuildsSearch::class)->build())->toBe(['accounts' => 2, 'texts' => 0, 'removed' => 0, 'isComplete' => true])
        ->and(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeTrue()
        ->and(memberSearch('soren'))->toBe(['ms-old', 'ms-right'])
        ->and(memberSearch('wrong'))->toBe([])
        // The account did not change
        ->and(DB::table('users')->where('id', $old->id)->value('updated_at'))->toBe('2026-01-01 10:00:00')
        ->and((array) DB::table('users')->where('id', $right->id)->selectRaw('*, xmin')->first())->toBe($rightBefore)
        // The build gives the words that the sign-up gives
        ->and(DB::table('users')->where('id', $old->id)->value('name_words'))->toBe(DB::scalar('select ?::tsvector::text', [SearchText::nameVector('ms-old', 'Søren Old')]));

    // Nothing to do: no write at all
    DB::enableQueryLog();
    expect(app(BuildsSearch::class)->build())->toBe(['accounts' => 0, 'texts' => 0, 'removed' => 0, 'isComplete' => true])
        ->and(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([]);
});

test('without the build, every list finds a person by the name as it is written, and the build adds the name without its accents (#123)', function () {
    memberSearchPerson('ms-ada', 'Ada Lovelace', KnowiiCommunityMemberRole::Member);
    memberSearchPerson('ms-kjaer', 'Søren Kjær', KnowiiCommunityMemberRole::Member);
    memberSearchBefore();
    $this->actingAs($this->owner->fresh(), 'web');
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    $find = function (string $text) use ($path): array {
        $found = $this->getJson($path.'?'.http_build_query(['query' => $text]))->assertOk()->json('data.*.username');
        $this->get(route('members.index', ['communitySlug' => $this->community->slug, 'query' => $text]))->assertOk()
            ->assertInertia(fn ($page) => $page->where('members.pagination.totalCount', count($found)));

        return $found;
    };

    expect($find('ada'))->toBe(['ms-ada'])
        ->and($find('LOVE'))->toBe(['ms-ada'])
        ->and($find('ms-ada'))->toBe(['ms-ada'])
        ->and($find('Søren'))->toBe(['ms-kjaer'])
        ->and($find('soren'))->toBe([])
        ->and($find('%'))->toBe([]);

    app(BuildsSearch::class)->build();
    expect($find('ada'))->toBe(['ms-ada'])->and($find('soren'))->toBe(['ms-kjaer'])->and($find('%'))->toBe([]);
});

test('a build that stops keeps its parts, the lists work, and the next run goes on (#123)', function () {
    $member = KnowiiCommunityMemberRole::Member;
    $first = memberSearchPerson('ms-first', 'Søren First', $member);
    User::factory()->count(BuildSearch::PART * 2)->create(['password' => 'x']);
    $last = memberSearchPerson('ms-last', 'Søren Last', $member);
    memberSearchBefore();
    $all = DB::table('users')->count();

    // The second part does not end
    $parts = 0;
    $stops = true;
    DB::beforeExecuting(static function (string $query) use (&$parts, &$stops): void {
        if ($stops && str_starts_with($query, 'update users set name_words') && ++$parts === 2) {
            throw new RuntimeException('stopped');
        }
    });
    expect(fn () => app(BuildsSearch::class)->build())->toThrow(RuntimeException::class, 'stopped');
    $stops = false;

    // The newest accounts have their words. The lists search as before: everybody is found with the accent, old and new
    expect(memberSearchLeft())->toBe($all - BuildSearch::PART)
        ->and($last->fresh()->name_words)->not->toBeNull()
        ->and($first->fresh()->name_words)->toBeNull()
        ->and(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeFalse()
        ->and(memberSearch('søren'))->toBe(['ms-first', 'ms-last'])
        ->and(memberSearch('soren'))->toBe([]);

    expect(app(BuildsSearch::class)->build())->toBe(['accounts' => $all - BuildSearch::PART, 'texts' => 0, 'removed' => 0, 'isComplete' => true])
        ->and(memberSearchLeft())->toBe(0)
        ->and(memberSearch('soren'))->toBe(['ms-first', 'ms-last']);
});

test('the build leaves out an account that is in use, and does not wait for it (#123)', function () {
    withoutTestTransaction(function () {
        $built = memberSearchBuilt();
        try {
            $inUse = memberSearchPerson('ms-in-use', 'Søren Busy');
            memberSearchPerson('ms-free', 'Søren Free');
            memberSearchBefore();

            config(['database.connections.second_change' => config('database.connections.'.config('database.default'))]);
            $other = DB::connection('second_change');
            $other->beginTransaction();
            $other->table('users')->where('id', $inUse->id)->update(['show_online_status' => false]);
            DB::statement("SET lock_timeout = '300ms'");

            expect(app(BuildsSearch::class)->build())->toBe(['accounts' => 1, 'texts' => 0, 'removed' => 0, 'isComplete' => false])
                ->and(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeFalse();
            $this->artisan('search:build')->expectsOutput('Some accounts or texts are in use now. The next run writes their words.')->assertSuccessful();

            $other->rollBack();
            expect(app(BuildsSearch::class)->build())->toBe(['accounts' => 1, 'texts' => 0, 'removed' => 0, 'isComplete' => true]);

            // Another run is at work
            $other->select('select pg_advisory_lock(?, ?)', [AdvisoryLocks::SEARCH_BUILD, 0]);
            expect(app(BuildsSearch::class)->build())->toBeNull();
            $this->artisan('search:build')->expectsOutput('Another run is at work.')->assertSuccessful();
        } finally {
            DB::statement('RESET lock_timeout');
            DB::purge('second_change');
            DB::table('search_builds')->upsert($built, ['part'], ['version', 'completed_at']);
        }
    });
});

test('the build does not leave out a person who writes a comment at the same moment (#123)', function () {
    withoutTestTransaction(function () {
        $built = memberSearchBuilt();
        try {
            $writes = memberSearchPerson('ms-writes', 'Søren Writes');
            memberSearchBefore();
            config(['database.connections.second_change' => config('database.connections.'.config('database.default'))]);
            $other = DB::connection('second_change');
            $other->beginTransaction();
            // The lock that a new row takes on its author
            $other->select('select id from users where id = ? for key share', [$writes->id]);

            expect(app(BuildsSearch::class)->build())->toBe(['accounts' => DB::table('users')->count(), 'texts' => 0, 'removed' => 0, 'isComplete' => true]);
            $other->rollBack();
        } finally {
            DB::purge('second_change');
            DB::table('search_builds')->upsert($built, ['part'], ['version', 'completed_at']);
        }
    });
});

test('after a change of the rules, the lists search as before until the build wrote every account again (#123)', function () {
    memberSearchPerson('ms-rules', 'Søren Rules', KnowiiCommunityMemberRole::Member);
    // What the build of the rules of before left
    DB::table('search_builds')->update(['version' => SearchText::VERSION - 1]);
    DB::table('users')->update(['name_words' => "'other':1", 'name_words_version' => SearchText::VERSION - 1]);

    expect(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeFalse()
        ->and(memberSearch('søren'))->toBe(['ms-rules'])
        ->and(memberSearch('other'))->toBe([]);

    DB::enableQueryLog();
    app(BuildsSearch::class)->build();
    // The database knows the words before the lists read them
    $steps = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => preg_match('/^(update users|analyze|insert into "search_builds")/', $sql) === 1));
    DB::disableQueryLog();
    // Then the texts have their own two steps (SearchBuildTest)
    expect($steps)->toHaveCount(5)
        ->and($steps[1])->toBe('analyze (skip_locked) users (name_words)')
        ->and($steps[2])->toStartWith('insert into "search_builds"')
        ->and(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeTrue()
        ->and(DB::table('search_builds')->pluck('version', 'part')->all())->toMatchArray([SearchBuilds::MEMBERS => SearchText::VERSION])
        ->and(memberSearch('soren'))->toBe(['ms-rules']);
});

test('the migration of an instance with accounts leaves the words to the build, and it can go back and stop in the middle (#123)', function () {
    withoutTestTransaction(function () {
        $built = memberSearchBuilt();
        $migration = require database_path('migrations/2027_01_08_100000_add_the_words_of_a_name_to_users.php');
        $index = static fn (): ?object => DB::table('pg_index')->whereRaw("indexrelid = to_regclass('users_name_words_index')")
            ->selectRaw('indisvalid, pg_get_indexdef(indexrelid) as definition')->first();
        try {
            $owner = memberSearchPerson('ms-before', 'Søren Before');
            test()->community = Community::factory()->create(['owner_id' => $owner->id]);

            $migration->down();
            expect(Schema::hasTable('search_builds'))->toBeFalse()->and(Schema::hasColumn('users', 'name_words'))->toBeFalse();

            $migration->up();
            expect(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeFalse()
                ->and(memberSearch('søren', $owner))->toBe(['ms-before'])
                ->and($index()?->indisvalid)->toBeTrue()
                ->and($index()?->definition)->toContain('gin (name_words)')->toContain('fastupdate');

            // A run that stopped before the index
            DB::statement('drop index users_name_words_index');
            $migration->up();
            expect($index()?->indisvalid)->toBeTrue();

            app(BuildsSearch::class)->build();
            expect(memberSearch('soren', $owner))->toBe(['ms-before']);
        } finally {
            $migration->up();
            DB::table('search_builds')->upsert($built, ['part'], ['version', 'completed_at']);
        }
    });
});

test('it runs each hour, one run at a time, and says what it wrote (#123)', function () {
    $event = collect(app(Schedule::class)->events())->sole(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'search:build'));
    expect($event->expression)->toBe('0 * * * *')->and($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(60)->and($event->onOneServer)->toBeTrue();

    memberSearchBefore();
    $this->artisan('search:build')
        ->expectsTable(['Words written for', 'Count'], [['Accounts', DB::table('users')->count()], ['Texts', 0]])
        ->expectsOutput('Every account and every text has its words.')
        ->assertSuccessful();
});

test('a new instance searches by the words from its first account (#123)', function () {
    // The migrations of the tests ran on an empty database, and no build ran
    expect(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeTrue();
});
