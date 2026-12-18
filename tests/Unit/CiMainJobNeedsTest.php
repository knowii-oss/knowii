<?php

/*
 * The job `main` of the CI workflow is the check that the branch protection of main requires: it is green only when every
 * job in its `needs` list is green (#1760). A job that is not in the list can fail and `main` stays green. The list names
 * every other job of the file, and nothing else.
 *
 * The guard reads the file as text, without a YAML parser that the project does not declare: the names of the jobs are
 * the keys under `jobs:` with an indent of two spaces, and `needs` is a list in brackets or a list of `- name` lines. A
 * file that it cannot read in that form fails the test, it never passes it.
 */

/**
 * The jobs of a workflow, in their order, and the `needs` list of the job `main`, or null when it has none
 *
 * @return array{jobs: list<string>, needs: list<string>|null}
 */
function ciWorkflowJobsAndMainNeeds(string $workflow): array
{
    $jobs = [];
    $needs = null;
    $inJobs = false;
    $job = null;
    $lines = preg_split('/\R/', $workflow) ?: [];
    foreach ($lines as $index => $line) {
        // A key at the top level ends the jobs
        if (preg_match('/\A[^\s#]/', $line) === 1) {
            $inJobs = preg_match('/\Ajobs:\s*(#.*)?\z/', $line) === 1;
            $job = null;

            continue;
        }
        if (! $inJobs) {
            continue;
        }
        if (preg_match('/\A  ([^\s#:][^\s:]*):\s*(#.*)?\z/', $line, $match) === 1) {
            $job = trim($match[1], '\'"');
            $jobs[] = $job;

            continue;
        }
        if ($job !== 'main' || preg_match('/\A    needs:\s*(.*?)\s*(#.*)?\z/', $line, $match) !== 1) {
            continue;
        }

        if (preg_match('/\A\[(.*)\]\z/', $match[1], $list) === 1) {
            $needs = array_values(array_filter(array_map(static fn (string $name): string => trim($name, " \t'\""), explode(',', $list[1])), static fn (string $name): bool => $name !== ''));
        } elseif ($match[1] === '') {
            $needs = [];
            foreach (array_slice($lines, $index + 1) as $item) {
                if (preg_match('/\A      - ([^\s#]+)\s*(#.*)?\z/', $item, $name) !== 1) {
                    break;
                }
                $needs[] = trim($name[1], '\'"');
            }
        } else {
            // One job as a plain value
            $needs = [trim($match[1], '\'"')];
        }
    }

    return ['jobs' => $jobs, 'needs' => $needs];
}

test('the job main of CI needs every other job of the workflow, and nothing else (#1760)', function () {
    $read = ciWorkflowJobsAndMainNeeds((string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml'));

    $others = array_values(array_diff($read['jobs'], ['main']));
    sort($others);
    $needs = $read['needs'];
    expect($read['jobs'])->toContain('main')
        ->and($needs)->not->toBeNull()
        ->and($needs)->toBe(array_values(array_unique((array) $needs)));
    sort($needs);

    expect($others)->not->toBe([])
        ->and($needs)->toBe($others);
});

test('the guard reads the jobs and the needs of main in each form (#1760)', function () {
    $workflow = static fn (string $needs): string => <<<YAML
        name: CI

        on:
          pull_request:

        jobs:
          static:
            name: Static
            runs-on: ubuntu-latest
            steps:
              - run: echo "needs: [nothing]"
          "frontend": # the front end
            needs: static
          backend-tests:
            strategy:
              matrix:
                shard: [1, 2]
        {$needs}
            if: always()

        env:
          other: value
        YAML;

    expect(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs: [static, frontend, backend-tests]")))
        ->toBe(['jobs' => ['static', 'frontend', 'backend-tests', 'main'], 'needs' => ['static', 'frontend', 'backend-tests']])
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs: [ static, 'frontend' ] # all")))
        ->toBe(['jobs' => ['static', 'frontend', 'backend-tests', 'main'], 'needs' => ['static', 'frontend']])
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs:\n      - static\n      - backend-tests")))
        ->toBe(['jobs' => ['static', 'frontend', 'backend-tests', 'main'], 'needs' => ['static', 'backend-tests']])
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs: static")))
        ->toBe(['jobs' => ['static', 'frontend', 'backend-tests', 'main'], 'needs' => ['static']])
        // No needs: null, and the test fails
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    runs-on: ubuntu-latest")))
        ->toBe(['jobs' => ['static', 'frontend', 'backend-tests', 'main'], 'needs' => null]);
});
