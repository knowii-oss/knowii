<?php

use App\Constants;

/*
 * One place says who reads a free lesson (#1881, ADR 0086): `PagePolicy::preview`, with the same rule for the database in
 * PreviewAccess. Every other file that names the column writes it, shows the mark to the people who manage the pages, says for
 * them which steps of a program are open (ProgramCheck), or says of an open step that only its free preview opens it
 * (ProgramStepResource).
 */

test('only these files name the mark of a free preview', function () {
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'routes', 'bootstrap/app.php'] as $place) {
        $found = is_file($root.'/'.$place)
            ? [new SplFileInfo($root.'/'.$place)]
            : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$place, FilesystemIterator::SKIP_DOTS));
        foreach ($found as $file) {
            if ($file->getExtension() === 'php' && preg_match('/\bfree_preview\b/', (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }
    sort($files);

    expect($files)->toBe([
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Pages/SetFreePreview.php',
        'app/Actions/Spaces/UpdateSpace.php',
        'app/Http/Controllers/API/FreePreviewApiController.php',
        'app/Http/Controllers/API/ProgramApiController.php',
        'app/Http/Resources/PageResource.php',
        'app/Http/Resources/ProgramStepResource.php',
        'app/Models/Page.php',
        'app/Policies/PagePolicy.php',
        'app/Support/PreviewAccess.php',
        'app/Support/ProgramCheck.php',
    ]);
});

test('the client and the server hold the same limit of free previews', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/constants.ts');

    expect(preg_match('/^export const MAX_FREE_PREVIEWS_PER_SPACE = (\d+);$/m', $source, $match))->toBe(1)
        ->and((int) $match[1])->toBe(Constants::MAX_FREE_PREVIEWS_PER_SPACE);
});
