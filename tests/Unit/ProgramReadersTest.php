<?php

/*
 * A program opens nothing (#1861, ADR 0085, point 2). Two rules of the code hold it: no policy but its own names a program,
 * and only a few classes read the steps.
 */

/**
 * The files of app/ and routes/ that name this class, from the root of the application
 *
 * @return list<string>
 */
function programFilesThatName(string $class): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'routes'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/\b'.$class.'\b/', (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }
    sort($files);

    return $files;
}

test('no policy but the one of the programs names a program', function () {
    $names = array_merge(...array_map(programFilesThatName(...), ['Program', 'ProgramStage', 'ProgramStep', 'ProgramPaths', 'ProgramAccess']));

    expect(array_values(array_unique(array_filter($names, static fn (string $file): bool => str_starts_with($file, 'app/Policies/')))))->toBe(['app/Policies/ProgramPolicy.php']);
});

test('only these classes read the steps of a program', function () {
    // A new class here reads the steps for a person through ProgramPaths, or it writes them
    expect(programFilesThatName('ProgramStep'))->toBe([
        'app/Actions/Programs/ProgramPublication.php',
        'app/Actions/Programs/SaveProgramPath.php',
        'app/Http/Resources/ProgramStepResource.php',
        'app/Models/ProgramStage.php',
        'app/Models/ProgramStep.php',
        'app/Support/ProgramPaths.php',
    ]);
});
