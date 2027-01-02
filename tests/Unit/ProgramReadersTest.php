<?php

/*
 * A program opens nothing (#1861, ADR 0085, point 2). Two rules of the code hold it: no policy but its own names a program,
 * and only a few classes read the steps.
 */

/**
 * The files of app/ and routes/ that hold this expression, from the root of the application
 *
 * @return list<string>
 */
function programFilesThatHold(string $expression): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'routes'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match($expression, (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }
    sort($files);

    return $files;
}

test('no policy but the one of the programs, and the one of their cohorts, names a program', function () {
    $names = array_merge(...array_map(static fn (string $class): array => programFilesThatHold('/\b'.$class.'\b/'), ['Program', 'ProgramStage', 'ProgramStep', 'ProgramPaths', 'ProgramAccess']));

    expect(array_values(array_unique(array_filter($names, static fn (string $file): bool => str_starts_with($file, 'app/Policies/')))))->toBe(['app/Policies/CohortPolicy.php', 'app/Policies/ProgramPolicy.php']);
});

test('only these classes read the steps of a program', function () {
    // The model by its name, the relation of a stage (also by its name in a load), and the table. A new class here reads the
    // steps for a person through ProgramPaths, or it writes them. The export of a community is for its owner, and holds every
    // page of the community. The progress of a person (#1864) reads which item a step holds, and answers through ProgramPaths
    $files = programFilesThatHold('/\bProgramStep\b|->steps\b|[\'"]stages\.steps|([lL]oad\w*|with\w*)\(\[?[\'"]steps|\bprogram_steps\b/');

    // The steps of the card "Getting started" are other steps
    expect(array_values(array_filter($files, static fn (string $file): bool => ! str_contains($file, 'GettingStarted'))))->toBe([
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Programs/DeleteProgram.php',
        'app/Actions/Programs/FollowProgram.php',
        'app/Actions/Programs/MarkProgramSteps.php',
        'app/Actions/Programs/ProgramPublication.php',
        'app/Actions/Programs/SaveProgramPath.php',
        'app/Contracts/Programs/FollowsPrograms.php',
        // The address of the step that "Continue" opens
        'app/Http/Controllers/Inertia/ProgramController.php',
        // The steps of the program that are closed for a cohort, for who makes it (#2064)
        'app/Http/Resources/CohortCheckResource.php',
        'app/Http/Resources/ProgramStageResource.php',
        'app/Http/Resources/ProgramStepResource.php',
        'app/Http/Resources/UserProgramResource.php',
        'app/Models/ProgramEnrolment.php',
        'app/Models/ProgramMark.php',
        'app/Models/ProgramStage.php',
        'app/Models/ProgramStep.php',
        'app/Support/CohortCheck.php',
        // The spaces that the program points at (#2064)
        'app/Support/CohortSpaces.php',
        'app/Support/DoableItems.php',
        // For whom the steps of a path are closed
        'app/Support/ProgramCheck.php',
        'app/Support/ProgramContext.php',
        'app/Support/ProgramCounts.php',
        'app/Support/ProgramLocks.php',
        'app/Support/ProgramPaths.php',
        'app/Support/ProgramProgress.php',
        // The space of the first closed step that shows its lock
        'app/Support/ProgramWayIn.php',
        // The steps that nobody can do now, for the numbers of a list
        'app/Support/StepsOnHold.php',
    ]);
});
