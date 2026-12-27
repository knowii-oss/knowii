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

test('a switch never decides who reads: no policy and no reading rule names a feature', function () {
    $asks = featureFilesThatHold('/\bKnowiiFeature\b|\bApp.Support.Features\b|\bFeatureParts\b/');
    $rules = array_filter($asks, static fn (string $file): bool => str_starts_with($file, 'app/Policies/')
        || in_array($file, ['app/Support/SpaceReaders.php', 'app/Support/PreviewAccess.php', 'app/Support/ReadableSpaces.php', 'app/Support/SpaceAccess.php'], true));

    expect(array_values($rules))->toBe([])
        // The search finds the ones that ask
        ->and($asks)->toContain('app/Support/Features.php');
    foreach (['SpaceReaders', 'PreviewAccess', 'ReadableSpaces', 'SpaceAccess'] as $class) {
        expect(is_file(dirname(__DIR__, 2).'/app/Support/'.$class.'.php'))->toBeTrue();
    }
});

test('the exports hold the data of a feature always: they never ask for a switch', function () {
    $asks = featureFilesThatHold('/\bKnowiiFeature\b|\bFeatureParts\b/');

    expect($asks)->not->toContain('app/Actions/Users/ExportUser.php')->not->toContain('app/Actions/Communities/ExportCommunity.php');
});
