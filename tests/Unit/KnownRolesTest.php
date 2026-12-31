<?php

/*
 * The role that `CommunityRoles` keeps for the length of a callback (ADR 0017): the callbacks only read.
 */

test('only these classes read with a known role, and none of them changes a role', function () {
    $root = dirname(__DIR__, 2);
    $callers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
        $source = (string) file_get_contents($file->getPathname());
        $path = str_replace($root.'/', '', $file->getPathname());
        if ($path !== 'app/Support/CommunityRoles.php' && preg_match('/CommunityRoles::withKnown(Admins|AdminsIn|Reader)\(/', $source) === 1) {
            $callers[] = $path;
            // An attach, a detach or a new value of the membership, and the actions that do it
            expect(preg_match('/->(attach|detach|sync\w*|updateExistingPivot|removeUser)\(|UpdatesCommunityMemberRoles|RemovesCommunityMembers|LeavesCommunities|JoinsCommunities|AcceptsCommunityInvitations|TransfersCommunityOwnership/', $source))->toBe(0, $path);
        }
    }
    sort($callers);

    // A new caller: its callback changes no role and calls no action that does
    expect($callers)->toBe([
        'app/Actions/Notifications/ChooseSpaceLevels.php',
        'app/Actions/Notifications/EventAnswerFanOut.php',
        'app/Actions/Notifications/LevelTwoFanOut.php',
        'app/Http/Controllers/Inertia/CommunityController.php',
        'app/Http/Controllers/Inertia/ProgramController.php',
        'app/Http/Resources/CommunityResource.php',
        'app/Support/EventAnswers.php',
        'app/Support/EventTeam.php',
        'app/Support/Films/FilmMessages.php',
        'app/Support/LargestFiles.php',
        'app/Support/LessonCommentAccess.php',
        'app/Support/LessonQuestions.php',
        'app/Support/MyEvents.php',
        'app/Support/NotificationAccess.php',
        'app/Support/NotificationMailItems.php',
        'app/Support/PreviewAccess.php',
        'app/Support/ProgramPaths.php',
        'app/Support/ProgramWayIn.php',
        'app/Support/ReadableSpaces.php',
        'app/Support/RunningPrograms.php',
        'app/Support/SpaceNotificationLevels.php',
        'app/Support/SpaceTree.php',
        'app/Support/StepsOnHold.php',
    ]);
});
