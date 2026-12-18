<?php

/*
 * The state of the map of the test impact analysis of Pest for this tree (#1740), for tools/test/affected.sh. Run it
 * from the root of the repository, where PHP runs. It reads the map as Pest 5.4 does (Storage, Graph, ChangedFiles) and
 * prints one line, "<state> <details>":
 *
 *   none         no map yet: the next run with --tia records it
 *   unrecorded   a map, but no record for this branch nor for the default branch: Pest would compare with nothing and
 *                see only the files that are not committed (a branch switch after the map was recorded)
 *   unreachable  the commit of the record is not in the history of HEAD any more (a rebase, a reset): Pest records again
 *   ok           Pest compares the tree with the commit of the record and the files of its last run
 *
 * The classes are internal to Pest: a new version of Pest changes composer.lock, so affected.sh runs the full suite, and
 * an error here makes affected.sh record the map again.
 */

declare(strict_types=1);

use Pest\Plugins\Tia;
use Pest\Plugins\Tia\ChangedFiles;
use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\Storage;

require getcwd().'/vendor/autoload.php';

$root = getcwd();
$path = Storage::tempDir($root).DIRECTORY_SEPARATOR.Tia::KEY_GRAPH;

if (! is_file($path)) {
    echo "none {$path}\n";

    exit(0);
}

$json = (string) file_get_contents($path);
$graph = Graph::decode($json, $root);

if (! $graph instanceof Graph) {
    echo "none {$path} (unreadable)\n";

    exit(0);
}

$git = new ChangedFiles($root);
$real = realpath($root);
// The names that Pest gives: the branch, or a name of its own for a detached HEAD
$branch = $git->currentBranch() ?? Graph::WORKSPACE_BRANCH_PREFIX.substr(hash('sha256', $real === false ? $root : $real), 0, 16);
$recorded = array_values(array_filter(
    Graph::branchesIn($json),
    static fn (string $name): bool => ! str_starts_with($name, Graph::WORKSPACE_BRANCH_PREFIX),
));
$fallback = $git->defaultBranch() ?? (count($recorded) === 1 ? $recorded[0] : 'main');
$graph->setFallbackBranch($fallback);

$sha = $graph->recordedAtSha($branch);
// A run without --tia keeps the results of its tests under the branch, with no commit: that is not a record
$withCommit = array_filter($recorded, static fn (string $name): bool => ($graph->recordedAtSha($name, $name) ?? '') !== '');
$known = $withCommit === [] ? 'no branch' : implode(', ', $withCommit);

if ($sha === null || $sha === '') {
    echo "unrecorded branch {$branch} (the map has a record for: {$known})\n";

    exit(0);
}

if ($git->since($sha) === null) {
    echo 'unreachable commit '.substr($sha, 0, 8)." of the record for {$branch} (or {$fallback})\n";

    exit(0);
}

echo 'ok commit '.substr($sha, 0, 8)." for {$branch} (or {$fallback})\n";
