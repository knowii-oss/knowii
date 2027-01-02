<?php

/*
 * One class answers which features an instance has, and no reading rule asks it (#1908, ADR 0087)
 */

/**
 * The PHP files of these folders that hold the expression, from the root of the application
 *
 * @return list<string>
 */
function featureFilesThatHold(string $expression): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'bootstrap', 'config', 'database', 'resources', 'routes'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), 'bootstrap/cache') && preg_match($expression, (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($files);

    return $files;
}

test('only one class reads the setting of the features', function () {
    expect(featureFilesThatHold('/[\'"]features(\.off)?[\'"]\s*[,)]/'))->toBe(['app/Support/Features.php'])
        ->and(featureFilesThatHold('/env\([\'"]FEATURES_OFF/'))->toBe(['config/features.php']);
});

test('a switch never decides who reads: only these files ask for one', function () {
    // An allow list. A policy, a rule about who reads a space, an export and a task that ends an access or deletes data are
    // never in it: a file that is new here needs a look
    $asks = array_filter(
        featureFilesThatHold('/\bKnowiiFeature\b|\bFeatures::(?!limit(OfPlan|CanChange)?\()|\bFeatureParts\b|\bApp.Support.Features\b/'),
        // The features of the sign-in package have a class with the same short name
        static fn (string $file): bool => preg_match('/Laravel.(Fortify|Jetstream).Features\b/', (string) file_get_contents(dirname(__DIR__, 2).'/'.$file)) !== 1,
    );

    expect(array_values($asks))->toBe([
        // Whether an event can get a live room (#1931)
        'app/Actions/Events/CreateEvent.php',
        // The acts and the commands of the plans, for an administrator of the instance (#1910)
        'app/Actions/Plans/EndCommunityPlan.php',
        'app/Actions/Plans/GiveCommunityPlan.php',
        'app/Console/Commands/CheckPlansCommand.php',
        'app/Console/Commands/EndPlanCommand.php',
        'app/Console/Commands/GivePlanCommand.php',
        // The tools of an operator: whether the media server is set (#1930)
        'app/Console/Commands/HealthCheckCommand.php',
        'app/Console/Commands/RoomsIdleCommand.php',
        'app/Console/Commands/RoomsSettleCommand.php',
        'app/Console/Commands/SettlePlansCommand.php',
        'app/Console/Commands/ShowPlansCommand.php',
        'app/Enums/KnowiiFeature.php',
        // A live update only, as the one of the programs (#2063)
        'app/Events/Cohorts/CohortChanged.php',
        'app/Events/Events/RoomEnded.php',
        'app/Events/Events/RoomGroupsChanged.php',
        'app/Events/Programs/ProgramsChanged.php',
        'app/Http/Controllers/API/AccessGroupApiController.php',
        'app/Http/Controllers/API/FeatureApiController.php',
        'app/Http/Controllers/ApiTokenController.php',
        // Whether the settings show the card "Plan" (#1910)
        'app/Http/Controllers/Inertia/CommunityController.php',
        // Which choices of "Where" the form of an event offers to a person who may edit it (#1933)
        'app/Http/Controllers/Inertia/EventController.php',
        // Whether the page of a program says that a cohort needs a larger plan (#2064)
        'app/Http/Controllers/Inertia/ProgramController.php',
        // The name of the application for its media server (#1931)
        'app/Http/Middleware/AnswerOnlyForOwnHostNames.php',
        'app/Http/Middleware/EnsureFeatureExists.php',
        'app/Http/Middleware/HandleInertiaRequests.php',
        'app/Http/Resources/CommunityResource.php',
        // The jobs of the live rooms call nobody without a media server (#1931). While the feature is off, `rooms:settle` ends every room
        'app/Jobs/CheckRoomPlaces.php',
        'app/Jobs/EndRooms.php',
        // No message about a cohort goes out while the cohorts are off (#2064)
        'app/Jobs/TellAboutCohort.php',
        // No email about a plan goes out while the plans are off (#1910)
        'app/Mail/PlanNotice.php',
        'app/Support/AccountPlaces.php',
        // No email about a cohort, and no switch of these emails, while they are off (#2064)
        'app/Support/CohortMessages.php',
        'app/Support/CohortPages.php',
        // It writes the plan of a community, only where there are plans (#1910)
        'app/Support/CommunityPlan.php',
        // What the managers read about their plan (#1910)
        'app/Support/CommunityPlanPage.php',
        'app/Support/FeatureParts.php',
        'app/Support/Features.php',
        // The two parts of the check `media`, for the operator (#1937, #1938)
        'app/Support/Films/FilmsCheck.php',
        'app/Support/GettingStarted.php',
        // Whether "About" says that a person who leaves finds a place: only on an instance with plans (#1910)
        'app/Support/JoinDoor.php',
        'app/Support/Landing.php',
        'app/Support/LegalPages.php',
        // Whether a person has the switch of the emails about the members: only on an instance with plans (#1910)
        'app/Support/MemberAlerts.php',
        // The gate of the plans, which an action asks before something new, and its words (#1910)
        'app/Support/PlanGate.php',
        'app/Support/PlanRefusals.php',
        // The file of the plans, and what each plan holds (#1910). Features asks them
        'app/Support/Plans/Plan.php',
        'app/Support/Plans/Plans.php',
        'app/Support/Plans/PlansFile.php',
        // Which features of today a new file closes, for the operator (#1910)
        'app/Support/Plans/PlansPreview.php',
        'app/Support/ProgramContext.php',
        'app/Support/Rooms/RecorderCheck.php',
        // Whether somebody can record a live room, and whether the door asks about it (#1939)
        'app/Support/Rooms/Recordings.php',
        'app/Support/Rooms/RoomPlaces.php',
        'app/Support/Rooms/RoomSessions.php',
        'app/Support/RunningPrograms.php',
        'config/features.php',
    ]);
});

test('a limit is asked where the room is given and where the managers read it, and nowhere else', function () {
    // #1909: how much a community can have never decides who reads or what is deleted
    expect(featureFilesThatHold('/\bFeatures::limit(OfPlan|CanChange)?\(|\bKnowiiLimit::/'))->toBe([
        // What an operator reads about one community (#1910)
        'app/Console/Commands/ShowPlansCommand.php',
        // What the managers read about their plan (#1910)
        'app/Support/CommunityPlanPage.php',
        'app/Support/CommunityStorage.php',
        // How much a community uses of each one (#1910)
        'app/Support/CommunityUse.php',
        'app/Support/Features.php',
        // The messages to the managers about the members: none without a limit (#1910)
        'app/Support/MemberAlerts.php',
        // The gate of a new space, and its words (#1910)
        'app/Support/PlanGate.php',
        'app/Support/PlanRefusals.php',
        // Which numbers of a new file are lower, for the operator (#1910)
        'app/Support/Plans/PlansCheck.php',
        // The file of the plans (#1910): which numbers it can name
        'app/Support/Plans/PlansFile.php',
        // Which communities a new file puts at a number, for the operator (#1910)
        'app/Support/Plans/PlansPreview.php',
        // The messages to the managers: none without a limit
        'app/Support/StorageAlerts.php',
        'app/Support/StorageUse.php',
    ]);
});
