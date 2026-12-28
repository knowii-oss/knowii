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
        featureFilesThatHold('/\bKnowiiFeature\b|\bFeatures::(?!limit\()|\bFeatureParts\b|\bApp.Support.Features\b/'),
        // The features of the sign-in package have a class with the same short name
        static fn (string $file): bool => preg_match('/Laravel.(Fortify|Jetstream).Features\b/', (string) file_get_contents(dirname(__DIR__, 2).'/'.$file)) !== 1,
    );

    expect(array_values($asks))->toBe([
        // The tools of an operator: whether the media server is set (#1930)
        'app/Console/Commands/HealthCheckCommand.php',
        'app/Console/Commands/RoomsIdleCommand.php',
        'app/Enums/KnowiiFeature.php',
        'app/Events/Programs/ProgramsChanged.php',
        'app/Http/Controllers/API/AccessGroupApiController.php',
        'app/Http/Controllers/API/FeatureApiController.php',
        'app/Http/Controllers/ApiTokenController.php',
        'app/Http/Middleware/EnsureFeatureExists.php',
        'app/Http/Middleware/HandleInertiaRequests.php',
        'app/Http/Resources/CommunityResource.php',
        'app/Support/AccountPlaces.php',
        'app/Support/FeatureParts.php',
        'app/Support/Features.php',
        'app/Support/GettingStarted.php',
        'app/Support/Landing.php',
        'app/Support/LegalPages.php',
        'app/Support/ProgramContext.php',
        'app/Support/RunningPrograms.php',
        'config/features.php',
    ]);
});

test('a limit is asked where the room is given and where the managers read it, and nowhere else', function () {
    // #1909: how much a community can have never decides who reads or what is deleted
    expect(featureFilesThatHold('/\bFeatures::limit\(|\bKnowiiLimit::/'))->toBe([
        'app/Support/CommunityStorage.php',
        'app/Support/Features.php',
        // The messages to the managers: none without a limit
        'app/Support/StorageAlerts.php',
        'app/Support/StorageUse.php',
    ]);
});
