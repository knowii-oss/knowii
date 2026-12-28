<?php

/*
 * The logs of the containers keep the promise of the privacy policy (#1172, ADR 0030): every service of
 * compose.production.yaml and of compose.media.yaml (#1930) writes its log with the `local` driver, limited in size and in number of files. The age (14
 * days) holds because the containers are recreated within 13 days (deploy/server/knowii-update.sh).
 *
 * The guard reads the file as text, without a YAML parser that the project does not declare: the top-level keys, and the
 * services as `name:` lines with an indent of two spaces under `services:`. A line with the indent of a service that it
 * cannot read in that form fails the test.
 */

/**
 * The lines of each top-level key, and of each service
 *
 * @return array{top: array<string, list<string>>, services: array<string, list<string>>, unreadable: list<string>}
 */
function composeBlocks(string $compose): array
{
    $top = [];
    $services = [];
    $unreadable = [];
    $key = null;
    $service = null;
    foreach (preg_split('/\R/', $compose) ?: [] as $line) {
        if (trim($line) === '' || preg_match('/\A\s*#/', $line) === 1) {
            continue;
        }
        if (preg_match('/\A([A-Za-z0-9_.-]+):/', $line, $match) === 1) {
            $key = $match[1];
            $top[$key] = [$line];
            $service = null;

            continue;
        }
        if ($key === null) {
            $unreadable[] = $line;

            continue;
        }
        $top[$key][] = $line;
        if ($key !== 'services') {
            continue;
        }
        if (preg_match('/\A  ([a-z0-9][a-z0-9_-]*):\s*\z/', $line, $match) === 1) {
            $service = $match[1];
            $services[$service] = [];

            continue;
        }
        if ($service === null || preg_match('/\A {4}/', $line) !== 1) {
            $unreadable[] = $line;

            continue;
        }
        $services[$service][] = $line;
    }

    return ['top' => $top, 'services' => $services, 'unreadable' => $unreadable];
}

/**
 * Why the logs of a service are not limited, or an empty list
 *
 * @return list<string>
 */
function composeLogLimitProblems(string $compose): array
{
    ['top' => $top, 'services' => $services, 'unreadable' => $unreadable] = composeBlocks($compose);
    $problems = array_map(static fn (string $line): string => 'the guard cannot read the line "'.trim($line).'"', $unreadable);

    $logging = $top['x-logging'] ?? [];
    if (($logging[0] ?? '') !== 'x-logging: &logging') {
        $problems[] = 'no anchor x-logging: &logging';
    }
    foreach (['  driver: local', '    max-size: 10m', "    max-file: '3'"] as $expected) {
        if (! in_array($expected, $logging, true)) {
            $problems[] = "the anchor x-logging misses \"{$expected}\"";
        }
    }
    $knowiiHasLogging = in_array('  logging: *logging', $top['x-knowii'] ?? [], true);
    if (isset($top['x-knowii']) && ! $knowiiHasLogging) {
        $problems[] = 'the anchor x-knowii does not use *logging';
    }

    if ($services === []) {
        $problems[] = 'no service';
    }
    foreach ($services as $name => $lines) {
        $merged = in_array('    <<: *knowii', $lines, true) && $knowiiHasLogging;
        $own = array_values(array_filter($lines, static fn (string $line): bool => preg_match('/\A {4}logging:/', $line) === 1));
        if ($own !== [] && $own !== ['    logging: *logging']) {
            $problems[] = "the service {$name} sets another logging";
        }
        if (! $merged && $own !== ['    logging: *logging']) {
            $problems[] = "the service {$name} has no limit of its log";
        }
    }

    return $problems;
}

test('every service of the production stack limits its log with the local driver (#1172, ADR 0030)', function () {
    $compose = (string) file_get_contents(dirname(__DIR__, 2).'/compose.production.yaml');
    $services = array_keys(composeBlocks($compose)['services']);

    expect(composeLogLimitProblems($compose))->toBe([])
        // The guard really read the services, the database too
        ->and($services)->toContain('app', 'queue', 'reverb', 'scheduler', 'postgres')
        ->and(count($services))->toBeGreaterThanOrEqual(7);
});

test('every media service limits its log in the same way (#1930)', function () {
    $compose = (string) file_get_contents(dirname(__DIR__, 2).'/compose.media.yaml');

    expect(composeLogLimitProblems($compose))->toBe([])
        ->and(array_keys(composeBlocks($compose)['services']))->toContain('livekit');
});

test('the guard finds a service without a limit, another driver, and a line that it cannot read (#1172)', function () {
    $compose = static fn (string $logging, string $services): string => <<<YAML
        name: example

        x-logging: &logging
        {$logging}

        x-knowii: &knowii
          image: example
          logging: *logging

        services:
        {$services}

        volumes:
          data:
        YAML;
    $limit = "  driver: local\n  options:\n    max-size: 10m\n    max-file: '3'";

    expect(composeLogLimitProblems($compose($limit, "  app:\n    <<: *knowii\n  postgres:\n    image: postgres\n    logging: *logging")))->toBe([])
        ->and(composeLogLimitProblems($compose($limit, "  app:\n    <<: *knowii\n  postgres:\n    image: postgres")))
        ->toBe(['the service postgres has no limit of its log'])
        ->and(composeLogLimitProblems($compose($limit, "  app:\n    <<: *knowii\n    logging:\n      driver: json-file")))
        ->toBe(['the service app sets another logging'])
        ->and(composeLogLimitProblems($compose("  driver: json-file\n  options:\n    max-size: 10m", "  app:\n    <<: *knowii")))
        ->toBe(['the anchor x-logging misses "  driver: local"', "the anchor x-logging misses \"    max-file: '3'\""])
        ->and(composeLogLimitProblems($compose($limit, '  app: { image: example }')))
        ->toBe(['the guard cannot read the line "app: { image: example }"', 'no service']);
});
