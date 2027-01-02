<?php

use App\Actions\Programs\ProgramInputRules;
use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;

/*
 * What a plan can refuse has few writers, and each one asks the gate (#1910, ADR 0090). This test reads the code. It finds a new file
 * that writes such a thing with a method of Eloquent or of the query builder, and one more write in a file that asks. It does not follow
 * a relation that a file keeps in a variable first. And it cannot know whether the question comes before the write: PlanGateWritersTest
 * runs the acts and sees it.
 */

/**
 * Each thing that a plan gives or counts, with every file of the application that writes one, and what the file does with the gate:
 * `asks`, or why it never asks
 */
const PLAN_GATE_FILES = [
    'a program' => ['Program', 'programs', 'programs', [
        'app/Actions/Programs/CreateProgram.php' => 'asks',
    ]],
    'a cohort of a program' => ['Cohort', 'cohorts', 'cohorts', [
        'app/Actions/Cohorts/CreateCohort.php' => 'asks',
    ]],
    'a step of a program' => ['ProgramStep', 'steps', 'program_steps', [
        'app/Actions/Programs/SaveProgramPath.php' => 'asks',
    ]],
    'a member' => ['CommunityMember', 'users|communities|members', 'community_members', [
        'app/Actions/Communities/TransferCommunityOwnership.php' => 'asks',
        'app/Actions/CommunityMembers/AcceptCommunityInvitation.php' => 'asks',
        'app/Actions/CommunityMembers/JoinCommunity.php' => 'asks',
        'app/Actions/CommunityMembers/UpdateCommunityMemberRole.php' => 'asks',
        'app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php' => 'asks',
    ]],
    'an invitation' => ['CommunityInvitation', 'communityInvitations|invitations', 'community_invitations', [
        'app/Actions/CommunityMembers/InviteCommunityMember.php' => 'asks',
        'app/Actions/InvitationImports/ConfirmInvitationImport.php' => 'asks',
    ]],
    'a space' => ['Space', 'spaces', 'spaces', [
        'app/Actions/Cohorts/OpenCohortSpaces.php' => 'never: it opens spaces that are there',
        'app/Actions/Spaces/CreateSpace.php' => 'asks',
    ]],
    'an event' => ['Event', 'events', 'events', [
        'app/Actions/Events/CreateEvent.php' => 'asks',
        'app/Actions/Events/DuplicateEvent.php' => 'never: the copy is a draft, and its publication asks',
    ]],
    'a session of a live room' => ['RoomSession', 'roomSessions|sessions', 'room_sessions', [
        'app/Support/Rooms/RoomSessions.php' => 'asks',
    ]],
    'a recording of a live room' => ['Recording', 'recordings', 'recordings', [
        'app/Support/Rooms/Recordings.php' => 'asks',
    ]],
    'a community' => ['Community', 'ownedCommunities|communities', 'communities', [
        'app/Actions/Communities/CreateCommunity.php' => 'asks',
        'app/Actions/Fortify/CreateNewUser.php' => 'never: the personal community of a new account',
    ]],
];

/**
 * How many times a file that asks writes something of the list. One more write needs the question before it: then this number changes, and
 * the new way is one more act of PlanGateWritersTest
 */
const PLAN_GATE_WRITES = [
    'app/Actions/Cohorts/CreateCohort.php' => 1,
    'app/Actions/Communities/CreateCommunity.php' => 1,
    'app/Actions/Communities/TransferCommunityOwnership.php' => 1,
    'app/Actions/CommunityMembers/AcceptCommunityInvitation.php' => 1,
    'app/Actions/CommunityMembers/InviteCommunityMember.php' => 1,
    'app/Actions/CommunityMembers/JoinCommunity.php' => 1,
    'app/Actions/CommunityMembers/UpdateCommunityMemberRole.php' => 1,
    'app/Actions/Events/CreateEvent.php' => 1,
    'app/Actions/InvitationImports/ConfirmInvitationImport.php' => 1,
    'app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php' => 1,
    'app/Actions/Programs/CreateProgram.php' => 1,
    'app/Actions/Programs/SaveProgramPath.php' => 1,
    'app/Actions/Spaces/CreateSpace.php' => 1,
    'app/Support/Rooms/Recordings.php' => 1,
    'app/Support/Rooms/RoomSessions.php' => 1,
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
 * The files that write a new row of this model, with the number of their writes: through the model, a relation, or the table
 *
 * @return array<string, int>
 */
function planGateWritersOf(string $model, string $relations, string $table): array
{
    $write = '(create|createMany|createManyQuietly|createQuietly|createOrFirst|make|forceCreate|forceCreateQuietly|fillAndInsert|firstOrCreate|firstOrNew|updateOrCreate|updateOrInsert|save|saveMany|saveManyQuietly|saveQuietly|insert|insertGetId|insertOrIgnore|insertUsing|upsert|attach|sync|syncWithoutDetaching|toggle|updateExistingPivot)';
    $expression = "/\\b{$model}::{$write}\\(|(\\b{$model}(?=::)|->({$relations})\\(\\)|['\"]{$table}['\"]\\))[^;{}]*?->{$write}\\(|insert into [\"`]?{$table}\\b/i";

    return array_filter(array_map(static function (string $code) use ($expression, $model): int {
        // A model that is made in memory and never saved writes nothing
        $made = preg_match('/->save(Quietly|OrFail)?\(|->push(Quietly)?\(\)/', $code) === 1 ? (int) preg_match_all("/\\bnew {$model}\\b/", $code) : 0;

        return (int) preg_match_all($expression, $code) + $made;
    }, planGateCode()));
}

test('only these files write something new that a plan gives or counts', function (string $model, string $relations, string $table, array $files) {
    $writes = planGateWritersOf($model, $relations, $table);

    expect(array_keys($writes))->toBe(array_keys($files));
    foreach (array_keys($files, 'asks', true) as $file) {
        expect($writes[$file])->toBe(PLAN_GATE_WRITES[$file], $file);
    }
})->with(PLAN_GATE_FILES);

test('no file writes a row in a way that this test does not see: a copy, or a model with another name', function () {
    $that = static fn (string $expression): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($expression, $code) === 1));
    $models = implode('|', array_column(PLAN_GATE_FILES, 0));

    expect($that('/->(replicate(Quietly)?|newInstance)\(/'))->toBe([])
        // The state of a program, or the program of a step, in a statement of its own
        ->and($that('/update ["`]?program(s|_steps)\b/i'))->toBe([])
        ->and($that('/->update\(\s*\[[^\]]*[\'"]program_id[\'"]/'))->toBe([])
        // The delete of an account
        ->and($that('/->exists = false/'))->toBe(['app/Models/User.php'])
        // An email about an invitation, which has the name of the model
        ->and($that("/use App\\\\Models\\\\({$models}) as /"))->toBe(['app/Mail/CommunityInvitation.php']);
});

test('a file that asks holds the gate, and one that never asks does not', function (string $model, string $relations, string $table, array $files) {
    foreach ($files as $file => $what) {
        // The gate itself, or the one that the caller hands over. A new community has no row to lock yet
        $asks = preg_match('/\$gate->(programs|cohorts|steps|publication|member|invited|team|freeTeam|keepsTeamPlace|space|room|opening|recording)\(|\bPlanGate::forNewCommunity\(/', planGateCode()[$file]) === 1;
        expect($asks)->toBe($what === 'asks', "{$file}: {$what}");
    }
})->with(PLAN_GATE_FILES);

test('four files write the state of a program, and the one that publishes asks', function () {
    // Every write, whatever the value is: a constant, a text, a condition or a variable
    $writes = array_filter(array_map(static fn (string $code): int => preg_match('/\bPrograms?\b|[\'"]programs[\'"]\)/', $code) === 1
        ? (int) preg_match_all('/[\'"]state[\'"]\s*(=>|\]\s*=(?!=))|->state\s*=(?!=)|setAttribute\(\s*[\'"]state|compact\([^)]*[\'"]state/', $code) : 0, planGateCode()));
    // These only read it: the export, the answers of the API, an event in memory, and the cast of the model. The state of a cohort is another one,
    // and so is the part of a list of its people
    $readers = ['app/Actions/Cohorts/CreateCohort.php', 'app/Models/Cohort.php', 'app/Actions/Communities/ExportCommunity.php', 'app/Http/Controllers/API/CohortPeopleApiController.php', 'app/Http/Resources/AccessGroupResource.php', 'app/Http/Resources/NextProgramResource.php', 'app/Http/Resources/ProgramResource.php', 'app/Models/Program.php', 'app/Support/StepsOnHold.php'];

    expect($writes['app/Models/Program.php'])->toBe(1)
        ->and(array_values(array_diff(array_keys($writes), $readers)))
        ->toBe(array_map(static fn (string $act): string => "app/Actions/Programs/{$act}Program.php", ['Archive', 'Create', 'Publish', 'Unpublish']))
        ->and(planGateCode()['app/Actions/Programs/PublishProgram.php'])->toContain('$gate->publication($user)')
        // A change of the words cannot carry a state
        ->and(array_keys(ProgramInputRules::fields(false)))->not->toContain('state')
        ->and(ProgramInputRules::FIELDS)->not->toContain('state');
});

test('each file that gives an event a place in the calendar of the rooms asks for it, and so does each one that opens a room', function () {
    $that = static fn (string $expression): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($expression, $code) === 1));
    $events = ['app/Actions/Events/CreateEvent.php', 'app/Actions/Events/SetEventState.php', 'app/Actions/Events/UpdateEvent.php'];

    expect($that('/\bRoomSlots::book\(/'))->toBe($events)
        ->and($that('/\$gate\??->room\(\$user\)/'))->toBe($events)
        ->and($that('/\$gate\??->opening\(\$user, /'))->toBe(['app/Support/Rooms/RoomSessions.php']);

    // Every write of the room and of the state of an event, whatever the value is. The copy keeps the room and is always a draft
    $writes = static fn (string $field): string => "/['\"]{$field}['\"]\s*(=>|\]\s*=(?!=))|->{$field}\s*=(?!=)|setAttribute\(\s*['\"]{$field}|compact\([^)]*['\"]{$field}/";
    $ofEvents = array_filter(planGateCode(), static fn (string $code): bool => preg_match('/\bModels\\\\Event\b|\bclass Event extends\b|table\(\s*[\'"]events[\'"]/', $code) === 1);
    // These only read them: the exports, the answers of the API, a list of steps, and the casts of the model. A replay has a state of its own
    $readers = ['app/Actions/Communities/ExportCommunity.php', 'app/Actions/Events/SaveReplay.php', 'app/Actions/Users/ExportUser.php', 'app/Http/Resources/EventReplayResource.php', 'app/Http/Resources/EventResource.php',
        'app/Http/Resources/ProgramStepResource.php', 'app/Models/Event.php', 'app/Support/StepsOnHold.php',
        // The state of a recording, and of the film that is made of it
        'app/Actions/Events/TakePeopleOut.php', 'app/Actions/Films/FinishFilms.php', 'app/Support/Films/FilmMaking.php', 'app/Support/Films/FilmsThatGo.php', 'app/Http/Resources/EventRoomResource.php', 'app/Support/Rooms/Recordings.php'];
    $create = 'app/Actions/Events/CreateEvent.php';
    $copy = 'app/Actions/Events/DuplicateEvent.php';

    expect(array_values(array_diff($that($writes('has_room')), $readers)))->toBe([$create, $copy, 'app/Actions/Events/UpdateEvent.php'])
        ->and(array_values(array_diff(array_keys(array_filter($ofEvents, static fn (string $code): bool => preg_match($writes('state'), $code) === 1)), $readers)))
        ->toBe([$create, $copy, 'app/Actions/Events/SetEventState.php'])
        ->and(planGateCode()[$copy])->toContain("'state' => KnowiiEventState::Draft");
});

test('each file that writes whether a community is private, or who can join it, asks for it', function () {
    $that = static fn (string $expression): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($expression, $code) === 1));
    $ofCommunities = array_filter(planGateCode(), static fn (string $code): bool => preg_match('/\bModels\\\\Community\b|\bclass Community extends\b|table\(\s*[\'"]communities[\'"]/', $code) === 1);
    $writers = static fn (string $field): array => array_keys(array_filter($ofCommunities, static fn (string $code): bool => preg_match("/['\"]{$field}['\"]\s*(=>|\]\s*=(?!=))|->{$field}\s*=(?!=)|setAttribute\(\s*['\"]{$field}|compact\([^)]*['\"]{$field}/", $code) === 1));
    // These only read it, check it, or write the one of a space, a tag, an event or a file
    $others = static fn (array $files): array => array_values(array_filter($files, static fn (string $file): bool => preg_match('#^app/(Http/Resources|Models|Support/Plans|Actions/(MemberTags|Spaces|Events|Uploads|CourseMaterials|Resources))/|(ExportUser|ExportCommunity|NoAccessException|StepsOnHold)\.php$#', $file) !== 1));
    [$create, $change, $join] = array_map(static fn (string $act): string => "app/Actions/Communities/{$act}.php", ['CreateCommunity', 'UpdateCommunity', 'UpdateCommunityJoinPolicy']);

    // A new account gets a personal community
    expect($others($writers('visibility')))->toBe([$create, $change, 'app/Actions/Fortify/CreateNewUser.php', 'app/Support/PlanGate.php'])
        ->and($others($writers('join_policy')))->toBe([$create, $join, 'app/Support/PlanGate.php'])
        ->and($that('/\$gate->private\(\$user\)/'))->toBe([$change])
        ->and($that('/\$gate->byInvitation\(\$user\)/'))->toBe([$join])
        ->and($that('/\bPlanGate::forNewCommunity\(/'))->toBe([$create])
        ->and(planGateCode()['app/Actions/Fortify/CreateNewUser.php'])->toContain("'visibility' => KnowiiCommunityVisibility::Personal,");
});

test('each file that writes the role of a member, or who owns a community, asks or says why not', function () {
    // An array, a property, a statement of SQL, or `owner()->associate()`
    $that = static fn (string $about, string $field): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($about, $code) === 1
        && preg_match("/['\"]{$field}['\"]\s*(=>|\]\s*=(?!=))|->{$field}\s*=(?!=)|setAttribute\(\s*['\"]{$field}|compact\([^)]*['\"]{$field}|(?i:update \W?\w+\W? set\b[^;]*\b{$field}\b\W{0,3}=|insert into \W?\w+\W? \([^;]*\b{$field}\b)/", $code) === 1));
    // The answers of the API, the casts of three models and the exports only read them
    $others = static fn (array $files): array => array_values(array_filter($files, static fn (string $file): bool => preg_match('#^app/Http/Resources/|^app/Models/(CommunityInvitation|CommunityMember|InvitationImportRow)\.php$|/Export(User|Community)\.php$#', $file) !== 1));
    $members = 'app/Actions/CommunityMembers';

    expect($others($that('/\bModels\\\\(Community|CommunityMember|CommunityInvitation)\b|[\'"]community_members[\'"]/', 'role')))->toBe([
        // The owner before gets the place of the new owner in the team, or a free one, or none
        'app/Actions/Communities/TransferCommunityOwnership.php',
        "{$members}/AcceptCommunityInvitation.php", "{$members}/InviteCommunityMember.php", "{$members}/JoinCommunity.php", "{$members}/UpdateCommunityMemberRole.php",
        // "Send" writes the invitations of the file, and asks. The rows of a preview are no members
        'app/Actions/InvitationImports/ConfirmInvitationImport.php',
        'app/Actions/InvitationImports/CreateInvitationImport.php',
        'app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php',
        'app/Support/InvitationImports/InvitationImportChecks.php',
    ])// After a restore, a community can have no owner: nobody of the team pays for the place that the operator gives
        ->and($others($that('/\bModels\\\\Community\b|[\'"]communities[\'"]/', 'owner_id')))->toBe(['app/Actions/Communities/TransferCommunityOwnership.php', 'app/Actions/Fortify/CreateNewUser.php', 'app/Support/Removals/ApplyRemovals.php'])
        ->and(array_filter(planGateCode(), static fn (string $code): bool => str_contains($code, 'owner()->associate(')))->toBe([]);
});

test('one file opens a cohort and one makes it longer, and both ask', function () {
    $asks = static fn (string $gate): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => str_contains($code, "\$gate->{$gate}(\$user)")));
    $writes = array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match("/'state' => KnowiiCohortState::Open/", $code) === 1));

    expect($asks('openCohort'))->toBe(['app/Actions/Cohorts/OpenCohort.php'])->and($asks('longerCohort'))->toBe(['app/Actions/Cohorts/UpdateCohort.php'])
        ->and($writes)->toBe(['app/Actions/Cohorts/OpenCohort.php']);
});

test('the client knows the same gates and the same reasons', function () {
    $common = dirname(__DIR__, 2).'/libs/common/src/lib';
    $constants = (string) file_get_contents("{$common}/constants.ts");

    expect((string) file_get_contents("{$common}/types/plan-refusal.schema.ts"))
        ->toContain("export const PLAN_GATES = ['".implode("', '", array_column(KnowiiPlanGate::cases(), 'value'))."'] as const;")
        ->and($constants)->toContain("export const PLAN_REQUIRED_REASON = '".PlanRefusalException::PLAN_REQUIRED."';")
        ->and($constants)->toContain("export const NOT_AVAILABLE_REASON = '".PlanRefusalException::NOT_AVAILABLE."';")
        ->and($constants)->toContain("export const LIMIT_REACHED_REASON = '".PlanRefusalException::LIMIT_REACHED."';");
});

test('one class refuses, and one class has the words', function () {
    $that = static fn (string $expression): array => array_keys(array_filter(planGateCode(), static fn (string $code): bool => preg_match($expression, $code) === 1));

    expect($that('/new PlanRefusalException\(/'))->toBe(['app/Support/PlanRefusals.php'])
        ->and($that('/\bPlanRefusals::/'))->toBe(['app/Support/PlanGate.php'])
        // The actions that ask, and the pages that say it before a press
        ->and($that('/\bPlanGate::lockForPlan\(/'))->toBe(['app/Actions/Cohorts/CohortInputRules.php', 'app/Actions/CommunityMembers/InviteCommunityMember.php', 'app/Actions/CommunityMembers/JoinCommunity.php', 'app/Actions/Events/CreateEvent.php', 'app/Actions/Events/SetEventState.php', 'app/Actions/Events/UpdateEvent.php', 'app/Actions/Programs/CreateProgram.php', 'app/Actions/Programs/ProgramInputRules.php', 'app/Support/Rooms/Recordings.php', 'app/Support/Rooms/RoomSessions.php'])
        // An action that counts, or that changes the community itself, takes the lock that holds without plans too
        ->and($that('/\bPlanGate::lockToChange\(/'))->toBe(['app/Actions/Communities/PauseJoins.php', 'app/Actions/Communities/TransferCommunityOwnership.php', 'app/Actions/Communities/UpdateCommunity.php', 'app/Actions/Communities/UpdateCommunityJoinPolicy.php'])
        ->and($that('/\bPlanGate::lockToCount\(/'))->toBe(['app/Actions/CommunityMembers/AcceptCommunityInvitation.php', 'app/Actions/CommunityMembers/UpdateCommunityMemberRole.php', 'app/Actions/InvitationImports/ConfirmInvitationImport.php', 'app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php', 'app/Actions/Spaces/CreateSpace.php'])
        // The preview of a file: "Send" asks again under the lock
        ->and($that('/\bPlanGate::freeTeamNow\(/'))->toBe(['app/Actions/InvitationImports/CreateInvitationImport.php'])
        ->and($that('/\bPlanGate::closed\(/'))->toBe(['app/Http/Controllers/Inertia/CommunityController.php', 'app/Http/Controllers/Inertia/EventController.php', 'app/Http/Controllers/Inertia/InvitationImportController.php', 'app/Http/Controllers/Inertia/ProgramController.php', 'app/Http/Controllers/Inertia/SpaceController.php'])
        ->and($that('/\bPlanGate::newCommunity\(/'))->toBe(['app/Http/Controllers/Inertia/DashboardController.php'])
        // The door of a page or of an answer, and the email of an invitation
        ->and($that('/\bPlanGate::isFull\(/'))->toBe(['app/Mail/CommunityInvitation.php', 'app/Support/JoinDoor.php'])
        ->and($that('/\bJoinDoor::places\(/'))->toBe(['app/Exceptions/NoAccessException.php', 'app/Http/Controllers/API/InviteLinkJoinApiController.php', 'app/Http/Controllers/Inertia/InviteLinkController.php', 'app/Http/Resources/CommunityResource.php'])
        ->and($that('/\bPlanGate::cannotOpen\(/'))->toBe(['app/Traits/AnswersWithRoom.php'])
        ->and($that('/\bPlanGate::cannotRecord\(/'))->toBe(['app/Support/Rooms/Recordings.php']);
});

test('no rule about who reads or acts asks the gate', function () {
    $asks = array_keys(array_filter(planGateCode(), static fn (string $code): bool => str_contains($code, 'PlanGate')));

    expect(array_values(array_filter($asks, static fn (string $file): bool => preg_match('#^app/(Policies|Http/Middleware|Http/Resources|Models|Rules)/#', $file) === 1)))->toBe([]);
});

test('a full community has the same words before a press and after it', function () {
    $ofTheServer = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/PlanRefusals.php');
    $ofThePage = (string) file_get_contents(dirname(__DIR__, 2).'/apps/knowii/src/Components/Communities/membership-texts.ts');

    foreach ([' is full at the moment', '. You can join when there is a place.', ' Ask the person who sent you this link.'] as $words) {
        expect($ofTheServer)->toContain($words)->and($ofThePage)->toContain($words);
    }
});

test('the page takes the way to more places out of a message where the server puts it', function () {
    $words = dirname(__DIR__, 2).'/apps/knowii/src/Components/Communities/plan-refusal-words.ts';

    expect((string) file_get_contents(dirname(__DIR__, 2).'/app/Support/PlanRefusals.php'))->toContain(' For more, ')
        ->and((string) file_get_contents($words))->toContain("const FOR_MORE = ' For more, ';");
});

test('the page "Plan" and a refusal say the same thing to do', function () {
    $ofTheServer = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/PlanRefusals.php');
    $ofThePage = (string) file_get_contents(dirname(__DIR__, 2).'/apps/knowii/src/Components/Communities/plan-words.ts');

    foreach (['you need a larger plan.', 'rite to the team of this site.', 'he owner can ', 'They stay as they are.', 'It stays as it is.', 'For one more, ',
        'New spaces are in the plan ', 'No plan of this site has a place for one more space. ', 'Every space that you have stays as it is.',
        'New admins and moderators are in the plan ', 'No plan of this site has a place for one more admin or moderator. ', 'Everybody who has a role keeps it.'] as $words) {
        expect($ofTheServer)->toContain($words)->and($ofThePage)->toContain($words);
    }
});
