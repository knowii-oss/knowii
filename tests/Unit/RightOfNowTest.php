<?php

/*
 * An act that only the owner, or the owner and the admins, can do asks for this right two times: before it reads its input, and again on
 * the community of now, under its lock (App\Support\RightOfNow)
 */

/**
 * The code of a file without its comments
 */
function rightCode(string $path): string
{
    return implode('', array_map(
        static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token->text,
        PhpToken::tokenize((string) file_get_contents(dirname(__DIR__, 2).'/'.$path)),
    ));
}

/**
 * The abilities of the policy that belong to the owner, or to the owner and the admins, and that change something
 *
 * @return list<string>
 */
function rightsOnTheWholeCommunity(): array
{
    preg_match_all('/function (\w+)\(User \$user, Community \$community\): bool\s*\{(.*?)\n    \}/s', rightCode('app/Policies/CommunityPolicy.php'), $methods, PREG_SET_ORDER);
    $abilities = [];
    foreach ($methods as [, $name, $body]) {
        $isForTheTop = preg_match('/CommunityRoles::isOwnerOrAdmin\(|\$user->ownsCommunity\(/', $body) === 1 && ! str_contains($body, '! $user->ownsCommunity(');
        if ($isForTheTop && ! str_starts_with($name, 'view')) {
            $abilities[] = $name;
        }
    }

    return $abilities;
}

test('these rights are for the owner, or for the owner and the admins', function () {
    expect(rightsOnTheWholeCommunity())->toBe([
        'update', 'manage', 'manageModeratorPermissions', 'manageJoinPolicy', 'manageInviteLinks', 'manageOnboarding', 'manageIndexing',
        'transferOwnership', 'manageAccessGroups', 'manageMemberTags', 'delete',
    ]);
});

test('each action that asks for such a right asks again under the lock of the community', function () {
    $root = dirname(__DIR__, 2);
    $asks = [];
    $asksOnce = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Actions', FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        $code = rightCode($path);
        foreach (rightsOnTheWholeCommunity() as $ability) {
            if (! str_contains($code, "authorize('{$ability}', \$community)")) {
                continue;
            }
            $asks[] = $path;
            // By the helper, or on the community of the gate of the plans, which has the lock
            if (preg_match("/RightOfNow::lock\\(\\\$user, '{$ability}', |authorize\\('{$ability}', \\\$(now|gate->community)\\)/", $code) !== 1) {
                $asksOnce[] = $path;
            }
        }
    }
    sort($asksOnce);

    expect(count($asks))->toBeGreaterThan(15)->and($asksOnce)->toBe([
        // It reads the owner of the locked row itself, and has its own answer for another owner
        'app/Actions/Communities/TransferCommunityOwnership.php',
        // The first of the two questions of DeleteCommunity, which asks again
        'app/Actions/Communities/ValidateCommunityDeletion.php',
    ])->and(rightCode('app/Actions/Communities/DeleteCommunity.php'))->toContain("RightOfNow::lock(\$user, 'delete', ")
        ->and(rightCode('app/Actions/Communities/TransferCommunityOwnership.php'))->toContain('$locked->owner_id !== $user->id');
});

/**
 * The actions of a moderator with a right, or of the people of one space or of one event. Value: what each of them asks again
 *
 * @return array<string, list<string>>
 */
function rightsInACommunity(): array
{
    $gate = "Gate::forUser(RightOfNow::person(\$user))->authorize('%s', \$gate->community)";

    return [
        "authorize('manageSpaces', " => ["RightOfNow::lock(\$user, 'manageSpaces', ", sprintf($gate, 'manageSpaces'), "\$gate->authorize('manageSpaces', \$community)"],
        "authorize('manageAccessGroupMembers', " => ["RightOfNow::lock(\$user, 'manageAccessGroupMembers', "],
        "authorize('managePages', " => ["RightOfNow::lockSpace(\$user, \$space, 'managePages')", "RightOfNow::lockSpace(\$user, \$page->space, 'managePages')", "RightOfNow::lockSpace(\$user, \$material->space, 'managePages')"],
        "authorize('manageLockScreen', " => ["RightOfNow::lockSpace(\$user, \$space, 'manageLockScreen')"],
        "authorize('manageFreePreview', " => ["\$gate->authorize('manageSpaces', \$community)"],
        "authorize('manage', [Program::class, " => [
            'ProgramInputRules::lock($user, ', 'ProgramInputRules::lockWithGate($user, ', "RightOfNow::lock(\$user, 'manageSpaces', ",
            "Gate::forUser(RightOfNow::person(\$user))->authorize('manage', [Program::class, \$gate->community])",
            "Gate::forUser(RightOfNow::person(\$user))->authorize('manage', [Program::class, \$community])",
            // The program of a course is made by CreateProgram
            'app(CreatesPrograms::class)->create($user, ',
        ],
        "authorize('update', \$event)" => ["RightOfNow::lockEvent(\$user, \$event, 'update')", 'self::assertMay(RightOfNow::person($user), $event, $target)'],
        "authorize('delete', \$event)" => ["RightOfNow::lockEvent(\$user, \$event, 'delete')"],
        "authorize('contribute', \$space)" => ["RightOfNow::lockSpace(\$user, \$space, 'contribute'"],
    ];
}

test('each action on a part of a community asks again under the lock of the community', function () {
    $root = dirname(__DIR__, 2);
    $asks = [];
    $asksOnce = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Actions', FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        $code = rightCode($path);
        foreach (rightsInACommunity() as $first => $again) {
            if (! str_contains($code, $first)) {
                continue;
            }
            $asks[] = $path;
            if (! array_any($again, static fn (string $second): bool => str_contains($code, $second))) {
                $asksOnce[] = $path;
            }
        }
    }
    sort($asksOnce);

    expect(count(array_unique($asks)))->toBeGreaterThan(38)->and($asksOnce)->toBe([
        // A post and a resource are the content of each member, as a comment and a message
        'app/Actions/Posts/CreatePost.php',
        'app/Actions/Resources/CreateCommunityResource.php',
    ])->and(rightCode('app/Actions/Programs/ProgramInputRules.php'))->toContain("Gate::forUser(RightOfNow::person(\$user))->authorize('manage', [Program::class, \$community])", 'self::assertMayManage($user, $community);', 'self::assertMayManage($user, $gate->community);')
        // The removal of the content of another person: one place for each kind
        ->and(rightCode('app/Actions/Reports/TeamRemovals.php'))->toContain('RightOfNow::hold($community)', '$user = RightOfNow::person($user);');
});
