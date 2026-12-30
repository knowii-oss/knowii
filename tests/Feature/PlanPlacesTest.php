<?php

use App\Actions\Communities\TransferCommunityOwnership;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InvitationImport;
use App\Models\InvitationImportRow;
use App\Models\InviteLink;
use App\Models\MemberAlert;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
 * The last place of a plan, and several people who want it at the same moment (#1910): real processes, each with its own connection
 * (tests/Fixtures/plans/last-place.php). One person gets the place, and each other one reads why not. Acorn has 5 places for members and 2
 * in the team here.
 */

/**
 * The acts of each round run at the same moment, one process for each person. A round has a community of its own
 *
 * @param  list<list<array{act: string, person: int, about: int}>>  $rounds  Each one with the same number of acts
 * @return list<list<string>> The answers of each round, in the order of its acts
 */
function atTheLastPlace(array $rounds, bool $hasPlans = true): array
{
    foreach (array_keys($rounds) as $round) {
        DB::select('select pg_advisory_lock(1910, ?)', [$round]);
    }
    $people = count($rounds[0]);
    $processes = array_map(static function (int $person) use ($rounds, $hasPlans): Process {
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/plans/last-place.php'), DB::connection()->getDatabaseName(), $hasPlans ? 'with' : 'without', json_encode(array_column($rounds, $person), JSON_THROW_ON_ERROR)], base_path(), timeout: 60);
        $process->start();

        return $process;
    }, range(0, $people - 1));
    try {
        foreach (array_keys($rounds) as $round) {
            // Everybody is there: they wait at the same lock, and go when it opens
            $isReady = static fn (): bool => (int) DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and classid = 1910 and objid = ? and not granted and database = (select oid from pg_database where datname = current_database())", [$round]) === $people;
            $end = microtime(true) + 40;
            while (! $isReady()) {
                $broken = array_find($processes, static fn (Process $process): bool => ! $process->isRunning());
                expect($broken?->getErrorOutput().$broken?->getOutput())->toBe('')->and(microtime(true))->toBeLessThan($end, "round {$round}");
                usleep(5_000);
            }
            DB::select('select pg_advisory_unlock(1910, ?)', [$round]);
        }
        $answers = array_map(static function (Process $process): array {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());

            return explode("\n", trim($process->getOutput()));
        }, $processes);
    } finally {
        array_walk($processes, static fn (Process $process) => $process->stop(0));
        DB::select('select pg_advisory_unlock_all()');
    }

    return array_map(static fn (int $round): array => array_column($answers, $round), array_keys($rounds));
}

/**
 * A community with four people on Acorn: its owner and three members
 *
 * @return array{Community, User, list<User>}
 */
function placesCommunity(): array
{
    $owner = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $owner->id, 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $members = User::factory()->withUserProfile()->count(3)->create()->all();
    foreach ($members as $member) {
        $community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']);

    return [$community->fresh(), $owner, $members];
}

/**
 * How each of four new people comes in: by themselves, with an invitation by hand or of a file, or through a link
 *
 * @param  list<string>  $ways
 * @return list<array{act: string, person: int, about: int}>
 */
function peopleWhoJoin(Community $community, User $owner, array $ways): array
{
    $people = User::factory()->withUserProfile()->count(4)->create()->all();
    $import = null;
    foreach ($ways as $index => $way) {
        if ($way === 'file') {
            $import ??= InvitationImport::factory()->create(['community_id' => $community->id, 'user_id' => $owner->id]);
            InvitationImportRow::factory()->create(['invitation_import_id' => $import->id, 'row_number' => $index + 2, 'email' => mb_strtolower($people[$index]->email)]);
        }
    }
    $import === null || app(ConfirmsInvitationImports::class)->confirm($owner, $import);

    return array_map(static fn (string $way, User $person): array => match ($way) {
        'themselves' => ['act' => 'join', 'person' => $person->id, 'about' => $community->id],
        'invitation' => ['act' => 'accept', 'person' => $person->id, 'about' => $community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Member])->id],
        'file' => ['act' => 'accept', 'person' => $person->id, 'about' => $community->communityInvitations()->where('email', mb_strtolower($person->email))->sole()->id],
        'link' => ['act' => 'link', 'person' => $person->id, 'about' => InviteLink::factory()->create(['community_id' => $community->id])->id],
    }, $ways, $people);
}

test('four people want the last place for a member: one gets it, and the others read that the community is full', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $mixes = [
            ['themselves', 'themselves', 'themselves', 'themselves'],
            ['themselves', 'invitation', 'themselves', 'invitation'],
            ['themselves', 'file', 'themselves', 'file'],
            ['themselves', 'link', 'themselves', 'link'],
            ['invitation', 'invitation', 'file', 'file'],
            ['invitation', 'link', 'invitation', 'link'],
            ['link', 'link', 'link', 'link'],
        ];
        $communities = array_map(static fn (): array => placesCommunity(), $mixes);
        $answers = atTheLastPlace(array_map(static fn (array $of, array $ways): array => peopleWhoJoin($of[0], $of[1], $ways), $communities, $mixes));

        foreach ($answers as $round => $words) {
            $name = implode(', ', $mixes[$round]).': '.implode(' | ', $words);
            expect(array_count_values($words)['done'] ?? 0)->toBe(1, $name)
                ->and(array_filter($words, static fn (string $answer): bool => $answer !== 'done' && ! str_contains($answer, ' is full at the moment.')))->toBe([], $name)
                ->and($communities[$round][0]->users()->count() + 1)->toBe(5, $name)
                // One message to the managers, whoever comes last: the person who got the place, or one who did not
                ->and(MemberAlert::query()->where('community_id', $communities[$round][0]->id)->orderBy('percent')->pluck('used', 'percent')->all())->toBe([80 => 5, 100 => 5], $name);
        }
    });
});

test('one person who comes in by two ways at the same moment is a member one time, with and without plans', function (bool $hasPlans) {
    withoutTestTransaction(function () use ($hasPlans): void {
        ! $hasPlans || plansConfigured();
        $rounds = [];
        foreach ([['themselves', 'invitation'], ['link', 'invitation'], ['themselves', 'link'], ['themselves', 'themselves']] as $ways) {
            [$community, $owner] = placesCommunity();
            [$first, $second] = peopleWhoJoin($community, $owner, [...$ways, 'themselves', 'themselves']);
            $person = User::query()->findOrFail($first['person']);
            $community->communityInvitations()->update(['email' => $person->email]);
            $rounds[] = [$first, [...$second, 'person' => $person->id]];
        }

        foreach (atTheLastPlace($rounds, $hasPlans) as $round => $words) {
            // A person who is a member already still uses an invitation, for what it gives
            expect($words)->toContain('done')->and(array_diff($words, ['done', 'You are already a member of this community']))->toBe([], "round {$round}");
            $rounds[$round][1]['act'] !== 'accept' || expect($words[1])->toBe('done', "round {$round}");
        }
        // Both invitations are used, whatever came first
        expect(DB::table('community_members')->selectRaw('count(*) as members')->groupBy('community_id')->pluck('members')->all())->toBe([4, 4, 4, 4])->and(CommunityInvitation::query()->count())->toBe(0);
    });
})->with(['with plans' => true, 'without plans' => false]);

/**
 * A community with one free place in the team: an owner, an admin and three members. Two people can give a role: the owner and the admin
 *
 * @return array{Community, User, User, list<User>}
 */
function placesTeam(): array
{
    [$community, $owner, $members] = placesCommunity();
    $community->users()->updateExistingPivot($members[0]->id, ['role' => KnowiiCommunityMemberRole::Admin]);
    $more = User::factory()->withUserProfile()->create();
    $community->users()->attach($more, ['role' => KnowiiCommunityMemberRole::Member]);
    // The place for a member is another question
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']);

    return [$community, $owner, $members[0], [$members[1], $members[2], $more]];
}

/**
 * The members of the community with a role of the team, without the owner
 */
function teamPlaces(Community $community): int
{
    return DB::table('community_members')->where('community_id', $community->id)->whereIn('role', ['admin', 'moderator'])->count();
}

test('two people give the last place in the team at the same moment: one member gets it, and the other one keeps the role', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $communities = array_map(static fn (): array => placesTeam(), range(1, 5));
        $rows = static fn (array $of): array => array_map(static fn (User $member): int => $of[0]->getMemberById($member->id)->id, $of[3]);
        $answers = atTheLastPlace(array_map(static fn (array $of): array => [
            ['act' => 'role', 'person' => $of[1]->id, 'about' => $rows($of)[0]],
            ['act' => 'role', 'person' => $of[2]->id, 'about' => $rows($of)[1]],
            ['act' => 'role', 'person' => $of[1]->id, 'about' => $rows($of)[2]],
        ], $communities));

        foreach ($answers as $round => $words) {
            expect(array_count_values($words)['done'] ?? 0)->toBe(1, implode(' | ', $words))
                ->and(array_filter($words, static fn (string $answer): bool => $answer !== 'done' && ! str_starts_with($answer, 'All 2 places for admins and moderators are in use.')))->toBe([])
                ->and(teamPlaces($communities[$round][0]))->toBe(2);
        }
    });
});

test('three ways to get a role at the last place in the team, at the same moment: a role, an accepted invitation and a file', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $rounds = [];
        $communities = [];
        foreach (range(1, 6) as $ignored) {
            $communities[] = [$community, $owner, , $members] = placesTeam();
            // One place for a member too: the two people with an invitation are in place of two of the members
            foreach ([$members[1], $members[2]] as $gone) {
                $community->users()->detach($gone);
            }
            $invited = static fn (User $person): int => $community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Moderator])->id;
            $import = InvitationImport::factory()->create(['community_id' => $community->id, 'user_id' => $owner->id]);
            foreach ([2, 3] as $row) {
                InvitationImportRow::factory()->create(['invitation_import_id' => $import->id, 'row_number' => $row, 'email' => "row{$row}-{$community->id}@example.com", 'role' => 'moderator']);
            }
            $rounds[] = [
                ['act' => 'role', 'person' => $owner->id, 'about' => $community->getMemberById($members[0]->id)->id],
                ['act' => 'accept', 'person' => $members[1]->id, 'about' => $invited($members[1])],
                ['act' => 'accept', 'person' => $members[2]->id, 'about' => $invited($members[2])],
                ['act' => 'send', 'person' => $owner->id, 'about' => $import->id],
            ];
        }

        foreach (atTheLastPlace($rounds) as $round => $words) {
            [$community] = $communities[$round];
            // Everybody comes in, and one of the three gets the role. A file never sends more roles than there were places
            expect(array_slice($words, 1))->toBe(['done', 'done', 'done'], implode(' | ', $words))
                ->and($words[0] === 'done' || str_starts_with($words[0], 'All 2 places for admins and moderators are in use.'))->toBeTrue($words[0])
                ->and(teamPlaces($community))->toBe(2)->and($community->users()->count() + 1)->toBe(5)
                ->and($community->communityInvitations()->count())->toBeLessThanOrEqual(1);
        }
    });
});

test('an invitation with a role never takes the last place in the team, and is refused when somebody else has it', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $communities = array_map(static fn (): array => placesTeam(), range(1, 5));
        $answers = atTheLastPlace(array_map(static fn (array $of): array => [
            ['act' => 'role', 'person' => $of[1]->id, 'about' => $of[0]->getMemberById($of[3][0]->id)->id],
            ['act' => 'invite', 'person' => $of[2]->id, 'about' => $of[0]->id],
        ], $communities));

        foreach ($answers as $round => [$role, $invitation]) {
            expect($role)->toBe('done')->and(teamPlaces($communities[$round][0]))->toBe(2)
                ->and($communities[$round][0]->communityInvitations()->count())->toBe($invitation === 'done' ? 1 : 0)
                ->and($invitation === 'done' || str_starts_with($invitation, 'All 2 places for admins and moderators are in use.'))->toBeTrue($invitation);
        }
    });
});

/**
 * What one person is in the community: its owner, a role of the member table, or nothing
 */
function placeOf(Community $community, User $person): ?string
{
    return $community->fresh()?->owner_id === $person->id ? 'owner' : DB::table('community_members')->where('community_id', $community->id)->where('user_id', $person->id)->value('role');
}

test('the owner gives the community to a member while somebody takes the last place in the team: the owner is an admin, or keeps the community, or is a member who agreed', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $acts = ['transfer', 'transfer, also as a member', 'transfer', 'transfer, also as a member', 'transfer', 'transfer, also as a member'];
        $communities = array_map(static fn (): array => placesTeam(), $acts);
        $row = static fn (Community $community, User $member): int => $community->getMemberById($member->id)->id;
        $answers = atTheLastPlace(array_map(static fn (array $of, string $act): array => [
            ['act' => $act, 'person' => $of[1]->id, 'about' => $row($of[0], $of[3][0])],
            ['act' => 'role', 'person' => $of[2]->id, 'about' => $row($of[0], $of[3][1])],
        ], $communities, $acts));

        foreach ($answers as $round => [$transfer, $role]) {
            [$community, $owner, , $members] = $communities[$round];
            $name = "{$acts[$round]}: {$transfer} | {$role}";
            // One of the two has the place, and the team is never over its number
            $isAdmin = placeOf($community, $owner) === 'admin';
            expect(teamPlaces($community))->toBe(2, $name)
                ->and([$isAdmin, placeOf($community, $members[1]) === 'moderator'])->toBe($role === 'done' ? [false, true] : [true, false], $name)
                ->and($role === 'done' || str_starts_with($role, 'All 2 places for admins and moderators are in use.'))->toBeTrue($name);
            if ($acts[$round] === 'transfer' && ! $isAdmin) {
                expect($transfer)->toBe(TransferCommunityOwnership::BECOMES_A_MEMBER)->and([placeOf($community, $owner), placeOf($community, $members[0])])->toBe(['owner', 'member'], $name);
            } else {
                expect($transfer)->toBe('done')->and([placeOf($community, $owner), placeOf($community, $members[0])])->toBe([$isAdmin ? 'admin' : 'member', 'owner'], $name);
            }
        }
    });
});

test('the owner gives the community away two times at the same moment, or to a person who leaves: it has one owner, and nobody is in twice', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $communities = array_map(static fn (): array => placesTeam(), range(1, 6));
        $row = static fn (Community $community, User $member): int => $community->getMemberById($member->id)->id;
        $answers = atTheLastPlace(array_map(static fn (array $of, int $round): array => [
            ['act' => 'transfer', 'person' => $of[1]->id, 'about' => $row($of[0], $of[3][0])],
            $round % 2 === 0
                ? ['act' => 'transfer', 'person' => $of[1]->id, 'about' => $row($of[0], $of[3][1])]
                : ['act' => 'leave', 'person' => $of[3][0]->id, 'about' => $of[0]->id],
        ], $communities, array_keys($communities)));

        foreach ($answers as $round => [$first, $second]) {
            [$community, $owner, , $members] = $communities[$round];
            $name = "round {$round}: {$first} | {$second}";
            $newOwner = $community->fresh()->owner_id;
            expect(DB::table('community_members')->where('community_id', $community->id)->where('user_id', $newOwner)->exists())->toBeFalse($name)
                ->and([$first, $second])->toContain('done');
            if ($round % 2 === 0) {
                // The other one reads the new owner, or the team that the first one filled, and changes nothing
                $refused = array_values(array_diff([$first, $second], ['done']));
                expect($refused)->toHaveCount(1)->and($refused[0])->toBeIn([TransferCommunityOwnership::OTHER_OWNER, TransferCommunityOwnership::BECOMES_A_MEMBER, 'not allowed'], $name)
                    ->and($newOwner)->toBe($first === 'done' ? $members[0]->id : $members[1]->id, $name)->and($community->users()->count())->toBe(4, $name);
            } elseif ($first === 'done') {
                // The new owner came first, and an owner cannot leave
                expect($newOwner)->toBe($members[0]->id, $name)->and($second)->not->toBe('done');
            } else {
                expect($first)->toBeIn([TransferCommunityOwnership::NOT_A_MEMBER, 'not there'], $name)->and($newOwner)->toBe($owner->id, $name)->and($community->users()->count())->toBe(3, $name);
            }
        }
    });
});
