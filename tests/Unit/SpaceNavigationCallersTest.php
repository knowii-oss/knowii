<?php

/*
 * Two lists of spaces (#1421, ADR 0082): `SpaceTree::for()` gives the spaces that the reader reads, and
 * `SpaceTree::forNavigation()` adds the spaces that the reader sees locked. Only the navigation uses the second one: the
 * `spaceGroups` prop of the community pages (not the settings page) and `GET .../space-groups?include=locked`. A new
 * caller of `forNavigation()` must be a navigation: it is added here on purpose, never by accident.
 */

/**
 * The PHP files of the application (app/, routes/ and bootstrap/) that name forNavigation, with the number of times. The
 * bare word counts: a call, a string callable and a closure route all name it
 *
 * @return array<string, int>
 */
function spaceNavigationCallers(): array
{
    $root = dirname(__DIR__, 2);
    $callers = [];

    foreach (['app', 'routes', 'bootstrap'] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($path === 'app/Support/SpaceTree.php' || str_starts_with($path, 'bootstrap/cache/')) {
                continue;
            }
            $count = preg_match_all('/\bforNavigation\b/', (string) file_get_contents($file->getPathname()));
            if ($count > 0) {
                $callers[$path] = (int) $count;
            }
        }
    }

    ksort($callers);

    return $callers;
}

test('only the navigation reads the spaces shown locked (#1421, ADR 0082)', function () {
    $allowed = [
        // The spaceGroups prop of the community pages
        'app/Http/Controllers/Inertia/CommunityController.php' => 2,
        'app/Http/Controllers/Inertia/CommunityResourceController.php' => 1,
        'app/Http/Controllers/Inertia/ConversationController.php' => 1,
        'app/Http/Controllers/Inertia/EventController.php' => 2,
        'app/Http/Controllers/Inertia/LessonCommentsController.php' => 1,
        'app/Http/Controllers/Inertia/MemberController.php' => 2,
        // The queue of reports and the page of a case (#1394, reports design 6.4)
        'app/Http/Controllers/Inertia/ModerationCasePageController.php' => 2,
        // The page of a lesson, and the one of a free lesson (#1881)
        'app/Http/Controllers/Inertia/PageController.php' => 2,
        'app/Http/Controllers/Inertia/PostController.php' => 1,
        // The catalog of the programs and the page of one (#1862, ADR 0085)
        'app/Http/Controllers/Inertia/ProgramController.php' => 1,
        'app/Http/Controllers/Inertia/SearchController.php' => 1,
        'app/Http/Controllers/Inertia/SpaceController.php' => 1,
        // The lock screen editor: a page of the space, in the community shell (design 6.4)
        'app/Http/Controllers/Inertia/SpaceLockScreenController.php' => 1,
        // The lock page
        'app/Exceptions/LockedSpaceException.php' => 1,
        // GET .../space-groups?include=locked
        'app/Http/Controllers/API/SpaceGroupApiController.php' => 1,
    ];
    ksort($allowed);

    expect(spaceNavigationCallers())->toBe($allowed);
});

test('the settings page keeps the spaces that the manager reads', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Http/Controllers/Inertia/CommunityController.php');
    $start = (int) strpos($source, 'public function settings(');
    $next = strpos($source, 'function ', $start + strlen('public function settings('));
    $settings = substr($source, $start, $next === false ? null : $next - $start);

    expect($start)->toBeGreaterThan(0)
        ->and($settings)->toContain("'spaceGroups' => SpaceTree::for(\$community, \$request->user())")
        ->not->toContain('forNavigation');
});
