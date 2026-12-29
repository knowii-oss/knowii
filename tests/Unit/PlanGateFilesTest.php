<?php

use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;

/*
 * What a plan can refuse has few writers, and each one asks the gate (#1910, ADR 0090). This test reads the code, so it finds a new
 * FILE that writes such a thing. PlanGateWritersTest finds a new way inside a file.
 */

/**
 * Each thing that a plan gives or counts, with every file of the application that writes one, and what the file does with the gate:
 * `asks`, `later` (the gate of this thing is not built yet: the slice that builds it moves the file), or why it never asks
 */
const PLAN_GATE_FILES = [
    'a program' => ['Program', 'programs', 'programs', [
        'app/Actions/Programs/CreateProgram.php' => 'asks',
    ]],
    'a step of a program' => ['ProgramStep', 'steps', 'program_steps', [
        'app/Actions/Programs/SaveProgramPath.php' => 'asks',
    ]],
    'a member' => ['CommunityMember', 'users|communities|members', 'community_members', [
        'app/Actions/Communities/TransferCommunityOwnership.php' => 'never: the owner and an admin change places',
        'app/Actions/CommunityMembers/AcceptCommunityInvitation.php' => 'later',
        'app/Actions/CommunityMembers/JoinCommunity.php' => 'later',
        'app/Actions/CommunityMembers/UpdateCommunityMemberRole.php' => 'later',
        'app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php' => 'later',
    ]],
    'an invitation' => ['CommunityInvitation', 'communityInvitations|invitations', 'community_invitations', [
        'app/Actions/CommunityMembers/InviteCommunityMember.php' => 'later',
        'app/Actions/InvitationImports/ConfirmInvitationImport.php' => 'later',
    ]],
    'a space' => ['Space', 'spaces', 'spaces', [
        'app/Actions/Spaces/CreateSpace.php' => 'later',
    ]],
    'an event' => ['Event', 'events', 'events', [
        'app/Actions/Events/CreateEvent.php' => 'later',
        'app/Actions/Events/DuplicateEvent.php' => 'never: the copy is a draft, and its publication asks',
    ]],
    'a session of a live room' => ['RoomSession', 'roomSessions|sessions', 'room_sessions', [
        'app/Support/Rooms/RoomSessions.php' => 'later',
    ]],
    'a community' => ['Community', 'ownedCommunities|communities', 'communities', [
        'app/Actions/Communities/CreateCommunity.php' => 'later',
        'app/Actions/Fortify/CreateNewUser.php' => 'never: the personal community of a new account',
    ]],
];

/**
 * The code of each file of the application, in one line and without the comments
 *
 * @return array<string, string> By the path from the root
 */
function planGateCode(): array
{
    static $code = null;
    if ($code !== null) {
        return $code;
    }
    $code = [];
    foreach (applicationPhpFiles(dirname(__DIR__, 2).'/app') as $path) {
        $text = implode('', array_map(
            static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token->text,
            PhpToken::tokenize((string) file_get_contents($path)),
        ));
        $code['app/'.substr($path, (int) strpos($path, '/app/') + 5)] = (string) preg_replace('/\s+/', ' ', $text);
    }
    ksort($code);

    return $code;
}

/**
 * The files that write a new row of this model: through the model, a relation, or the table
 *
 * @return list<string>
 */
function planGateWritersOf(string $model, string $relations, string $table): array
{
    $write = '(create|createMany|createQuietly|make|forceCreate|firstOrCreate|firstOrNew|updateOrCreate|save|saveMany|insert|insertGetId|insertOrIgnore|insertUsing|upsert|attach|sync|syncWithoutDetaching|toggle|updateExistingPivot)';
    $expression = "/\\b{$model}::{$write}\\(|(\\b{$model}(?=::)|->({$relations})\\(\\)|['\"]{$table}['\"]\\))[^;{}]*?->{$write}\\(|insert into {$table}\\b/i";

    // A model that is made in memory and never saved writes nothing
    return array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($expression, $code) === 1 || (preg_match("/\\bnew {$model}\\b/", $code) === 1 && str_contains($code, '->save('))));
}

test('only these files write something new that a plan gives or counts', function (string $model, string $relations, string $table, array $files) {
    expect(planGateWritersOf($model, $relations, $table))->toBe(array_keys($files));
})->with(PLAN_GATE_FILES);

test('a file that asks holds the gate, and one that does not ask yet does not', function (string $model, string $relations, string $table, array $files) {
    foreach ($files as $file => $what) {
        // The gate itself, or the one that the caller hands over
        $asks = preg_match('/\$gate->(programs|steps)\(/', planGateCode()[$file]) === 1;
        expect($asks)->toBe($what === 'asks', "{$file}: {$what}");
    }
})->with(PLAN_GATE_FILES);

test('only one file publishes a program, and it asks', function () {
    $publishes = array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match('/([\'"]state[\'"]\s*=>|->state =) KnowiiProgramState::Published\b/', $code) === 1));

    expect($publishes)->toBe(['app/Actions/Programs/PublishProgram.php'])
        ->and(planGateCode()['app/Actions/Programs/PublishProgram.php'])->toContain('$gate->programs($user)');
});

test('the client knows the same gates and the same reasons', function () {
    $common = dirname(__DIR__, 2).'/libs/common/src/lib';
    $constants = (string) file_get_contents("{$common}/constants.ts");

    expect((string) file_get_contents("{$common}/types/plan-refusal.schema.ts"))
        ->toContain("export const PLAN_GATES = ['".implode("', '", array_column(KnowiiPlanGate::cases(), 'value'))."'] as const;")
        ->and($constants)->toContain("export const PLAN_REQUIRED_REASON = '".PlanRefusalException::PLAN_REQUIRED."';")
        ->and($constants)->toContain("export const NOT_AVAILABLE_REASON = '".PlanRefusalException::NOT_AVAILABLE."';");
});

test('one class refuses, and one class has the words', function () {
    $that = static fn (string $expression): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($expression, $code) === 1));

    expect($that('/new PlanRefusalException\(/'))->toBe(['app/Support/PlanRefusals.php'])
        ->and($that('/\bPlanRefusals::/'))->toBe(['app/Support/PlanGate.php'])
        // The actions that ask, and the pages that say it before a press
        ->and($that('/\bPlanGate::lockForPlan\(/'))->toBe(['app/Actions/Programs/CreateProgram.php', 'app/Actions/Programs/ProgramInputRules.php'])
        ->and($that('/\bPlanGate::closed\(/'))->toBe(['app/Http/Controllers/Inertia/ProgramController.php', 'app/Http/Controllers/Inertia/SpaceController.php']);
});

test('no rule about who reads or acts asks the gate', function () {
    $asks = array_keys(array_filter(planGateCode(), static fn (string $code): bool => str_contains($code, 'PlanGate')));

    expect(array_values(array_filter($asks, static fn (string $file): bool => preg_match('#^app/(Policies|Http/Middleware|Http/Resources|Models|Rules)/#', $file) === 1)))->toBe([]);
});
