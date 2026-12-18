<?php

/*
 * The job `main` of the CI workflow is the check that the branch protection of main requires: it is green only when every
 * job in its `needs` list is green (#1760). A job that is not in the list can fail and `main` stays green. The list names
 * every other job of the file, and nothing else.
 *
 * The guard reads the file as text, without a YAML parser that the project does not declare: the names of the jobs are
 * the keys under `jobs:` with an indent of two spaces, each as `id:` on its own line (a comment may follow), and `needs`
 * is a list in brackets or a list of `- name` lines. A line under `jobs:` with the indent of a job that it cannot read in
 * that form (an anchor, a flow mapping, a tag, a space before the colon...) fails the test: it never passes it.
 */

const CI_JOB_FORM_MESSAGE = 'write the job as `id:` on its own line';

/**
 * The jobs of a workflow, in their order, the `needs` list of the job `main` (null when it has none), and the lines with
 * the indent of a job that are not a job in the form that the guard reads
 *
 * @return array{jobs: list<string>, needs: list<string>|null, unreadable: list<string>}
 */
function ciWorkflowJobsAndMainNeeds(string $workflow): array
{
    $jobs = [];
    $needs = null;
    $unreadable = [];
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
        // The indent of a job, not a comment, and not a job that the guard can read
        if (preg_match('/\A  [^\s#]/', $line) === 1) {
            $unreadable[] = trim($line);
            $job = null;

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

    return ['jobs' => $jobs, 'needs' => $needs, 'unreadable' => $unreadable];
}

/**
 * Why the `needs` list of the job `main` is not exactly the list of the other jobs, or an empty list when it is
 *
 * @return list<string>
 */
function ciMainJobNeedsProblems(string $workflow): array
{
    $read = ciWorkflowJobsAndMainNeeds($workflow);
    $problems = [];
    foreach ($read['unreadable'] as $line) {
        $problems[] = "the guard cannot read the line \"{$line}\" under jobs: ".CI_JOB_FORM_MESSAGE;
    }
    if (! in_array('main', $read['jobs'], true)) {
        $problems[] = 'no job main';
    }
    $needs = $read['needs'];
    if ($needs === null) {
        return [...$problems, 'the job main has no needs list'];
    }
    if ($needs !== array_values(array_unique($needs))) {
        $problems[] = 'the needs list of main names a job twice';
    }

    $others = array_values(array_diff($read['jobs'], ['main']));
    sort($others);
    $needs = array_values(array_unique($needs));
    sort($needs);
    if ($others === []) {
        $problems[] = 'no job other than main';
    }
    foreach (array_diff($others, $needs) as $missing) {
        $problems[] = "the needs list of main misses the job {$missing}";
    }
    foreach (array_diff($needs, $others) as $extra) {
        $problems[] = "the needs list of main names {$extra}, which is not another job of the file";
    }

    return $problems;
}

test('the job main of CI needs every other job of the workflow, and nothing else (#1760)', function () {
    expect(ciMainJobNeedsProblems((string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml')))->toBe([]);
});

test('the guard reads the jobs and the needs of main in each form (#1760)', function () {
    $workflow = static fn (string $needs, string $lint = ''): string => <<<YAML
        name: CI

        on:
          pull_request:

        jobs:
          static:
            name: Static
            runs-on: ubuntu-latest
            steps:
              - run: echo "needs: [nothing]"
          # a comment with the indent of a job
          "frontend": # the front end
            needs: static
          backend-tests:
            strategy:
              matrix:
                shard: [1, 2]
        {$lint}
        {$needs}
            if: always()

        env:
          other: value
        YAML;
    $jobs = ['static', 'frontend', 'backend-tests', 'main'];

    expect(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs: [static, frontend, backend-tests]")))
        ->toBe(['jobs' => $jobs, 'needs' => ['static', 'frontend', 'backend-tests'], 'unreadable' => []])
        ->and(ciMainJobNeedsProblems($workflow("  main:\n    needs: [static, frontend, backend-tests]")))->toBe([])
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs: [ static, 'frontend' ] # all")))
        ->toBe(['jobs' => $jobs, 'needs' => ['static', 'frontend'], 'unreadable' => []])
        ->and(ciMainJobNeedsProblems($workflow("  main:\n    needs: [ static, 'frontend' ] # all")))->toBe(['the needs list of main misses the job backend-tests'])
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs:\n      - static\n      - backend-tests")))
        ->toBe(['jobs' => $jobs, 'needs' => ['static', 'backend-tests'], 'unreadable' => []])
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    needs: static")))
        ->toBe(['jobs' => $jobs, 'needs' => ['static'], 'unreadable' => []])
        // No needs: null, and the test fails
        ->and(ciWorkflowJobsAndMainNeeds($workflow("  main:\n    runs-on: ubuntu-latest")))
        ->toBe(['jobs' => $jobs, 'needs' => null, 'unreadable' => []])
        ->and(ciMainJobNeedsProblems($workflow("  main:\n    runs-on: ubuntu-latest")))->toBe(['the job main has no needs list']);

    // A job that the guard cannot read, and that main does not need: the test fails, it never passes
    foreach (['  lint: &defaults', '  lint: { runs-on: x }', '  lint :', '  lint: !!map'] as $lint) {
        expect(ciMainJobNeedsProblems($workflow("  main:\n    needs: [static, frontend, backend-tests]", $lint."\n    runs-on: ubuntu-latest")))
            ->toBe(['the guard cannot read the line "'.trim($lint).'" under jobs: '.CI_JOB_FORM_MESSAGE], $lint);
    }
});
