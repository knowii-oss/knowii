<?php

use App\Http\Middleware\AnswerOnlyForOwnHostNames;
use Symfony\Component\Process\Process;

/*
 * The Compose file of the media services (#1930, ADR 0092) keeps the rules of the design: a project of its own, a weight, a log
 * without people, a fixed version, and ports where they belong. It is read as text, as in ComposeLogLimitTest
 */

function mediaCompose(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/compose.media.yaml');
}

/**
 * The text of each service, without its comments
 *
 * @return array<string, string>
 */
function mediaServices(): array
{
    return composeServices(mediaCompose());
}

/**
 * @return array<string, string>
 */
function composeServices(string $compose): array
{
    $services = explode("\nservices:\n", $compose)[1] ?? '';
    $services = (string) preg_replace('/^\s*#.*\n/m', '', explode("\nnetworks:\n", $services)[0]);
    $parts = preg_split('/^  ([a-z][a-z-]*):\n/m', $services, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $found = [];
    for ($index = 1; $index < count($parts); $index += 2) {
        $found[$parts[$index]] = $parts[$index + 1];
    }

    return $found;
}

test('the media services are a project of their own, on the network of the application (#1930)', function () {
    $compose = mediaCompose();

    expect($compose)->toMatch('/^name: \'\$\{KNOWII_PROJECT:\?[^}]+\}-media\'$/m')
        ->and($compose)->toContain("    name: \${KNOWII_NETWORK:-\${KNOWII_PROJECT}_default}\n    external: true\n")
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/compose.production.yaml'))->not->toContain('livekit');
});

test('each media service has a profile, a weight, few rights and a fixed version (#1930)', function () {
    expect(array_keys(mediaServices()))->toBe(['livekit', 'recorder', 'films']);
    foreach (mediaServices() as $name => $service) {
        preg_match('/^    mem_limit: (.+)$/m', $service, $memory);
        // Our own image is published after its commit, so the file cannot know its digest. A version is never published twice
        expect($service)->toMatch($name !== 'livekit' ? '/^    image: \S+:\d+\.\d+\.\d+$/m' : '/^    image: \S+:v?\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$/m')
            ->and($service)->toMatch('/^    profiles: \[[a-z, ]+\]$/m')
            ->and($service)->toMatch('/^    cpus: \d/m')
            ->and($service)->toMatch('/^    cpu_shares: \d+$/m')
            ->and($service)->toMatch('/^    pids_limit: \d+$/m')
            ->and($service)->toMatch('/^    healthcheck:$/m')
            ->and($service)->toMatch("/^    user: '[1-9]\d*:[1-9]\d*'$/m")
            ->and($service)->toContain(
                '    memswap_limit: '.($memory[1] ?? 'none')."\n",
                "    restart: unless-stopped\n",
                "    read_only: true\n",
                "    cap_drop: [ALL]\n",
                "    security_opt: ['no-new-privileges:true']\n",
            )
            ->and($service)->toContain('    networks: ['.($name === 'livekit' ? 'application, media' : 'media')."]\n")
            ->and($service)->not->toContain('env_file')->not->toContain('privileged: true')->not->toContain('network_mode')->not->toContain('cap_add');
    }
    expect(mediaServices()['livekit'])->not->toContain('volumes:');
});

test('the recorder has no port, one volume, one network without a way out, and only its own settings (#1938)', function () {
    $recorder = mediaServices()['recorder'];
    preg_match('/^    environment:\n((?:      .+\n)+)/m', $recorder, $settings);
    preg_match('/^    volumes:\n((?:      .+\n)+)/m', $recorder, $volumes);

    expect($recorder)->toContain('    image: ghcr.io/knowii-oss/knowii-media:'.trim((string) file_get_contents(dirname(__DIR__, 2).'/media/VERSION'))."\n", "    profiles: [recordings]\n", "    user: '1000:1000'\n")
        ->and($recorder)->not->toContain('ports:')->not->toContain('expose:')->not->toContain('extra_hosts')->not->toContain('dns:')
        // Never the secret of the media server: the application signs the place of the recorder
        ->and($settings[1] ?? '')->toBe("      MEDIA_SECRET: \${MEDIA_SECRET:-}\n      MEDIA_SERVER_URL: ws://livekit:7880\n      GOMEMLIMIT: 200MiB\n")
        ->and($volumes[1] ?? '')->toBe("      - media-work:/media-work\n")
        ->and(mediaServices()['livekit'])->toContain("          advertise_internal_ip: true\n")
        ->and(mediaCompose())->toEndWith("  media:\n    name: \${KNOWII_PROJECT}_media\n    external: true\n\nvolumes:\n  # The files of the recordings. The application makes it, reads it and empties it\n  media-work:\n    name: \${KNOWII_PROJECT}_media-work\n    external: true\n"
            ."  # The work on the films. The application makes it, reads it and empties it\n  media-films:\n    name: \${KNOWII_PROJECT}_media-films\n    external: true\n");
});

test('the film maker is the program of the recorder with other rights: it only reads the recordings, and has one secret, its own (#1939)', function () {
    $films = mediaServices()['films'];
    preg_match('/^    environment:\n((?:      .+\n)+)/m', $films, $settings);
    preg_match('/^    volumes:\n((?:      .+\n)+)/m', $films, $volumes);
    preg_match('/^    image: .+$/m', mediaServices()['recorder'], $image);

    expect($films)->toContain($image[0]."\n    entrypoint: ['/films']\n    profiles: [films]\n", "    user: '1000:1000'\n", "    cpus: 1\n    cpu_shares: 2\n    mem_limit: 1g\n", "test: ['CMD', '/films', 'health']")
        ->and($films)->not->toContain('ports:')->not->toContain('expose:')->not->toContain('extra_hosts')->not->toContain('dns:')
        ->and($settings[1] ?? '')->toBe("      FILMS_SECRET: \${FILMS_SECRET:-}\n")
        ->and($volumes[1] ?? '')->toBe("      - media-work:/media-work:ro\n      - media-films:/media-films\n");
});

test('the application makes the network and the volumes of the recorder and the film maker, and only the services that ask it have them (#1938)', function () {
    $compose = (string) file_get_contents(dirname(__DIR__, 2).'/compose.production.yaml');

    expect($compose)->toMatch('/^networks:\n(?:  #.*\n)*  media:\n    internal: true\n\nvolumes:\n  postgres-data:\n  storage:\n  media-work:\n  media-films:\n/m')
        ->and($compose)->toContain("    volumes: &with-media-work\n      - storage:/app/storage/app\n")
        // Outside storage/app, the volume that the guide for backups names
        ->and($compose)->toContain("\n      - media-work:/app/storage/media-work\n", "\n      - media-films:/app/storage/media-films\n")
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/Dockerfile'))->toContain('mkdir -p storage/app/public storage/media-work storage/media-films ');
    foreach (composeServices($compose) as $name => $service) {
        $asks = in_array($name, ['app', 'queue', 'scheduler'], true);
        expect(str_contains($service, "    networks: [default, media]\n"))->toBe($asks, $name)
            ->and(str_contains($service, 'with-media-work'))->toBe($asks, $name);
    }
});

test('the media server names nobody in its log, and lets nobody but the application decide (#1930)', function () {
    expect(mediaServices()['livekit'])->toContain(
        "          level: \${ROOMS_LOG_LEVEL:-fatal}\n          pion_level: fatal\n",
        "          use_external_ip: false\n",
        "        turn:\n          enabled: true\n",
        "        room:\n          auto_create: false\n          enable_remote_unmute: false\n",
        // Longer than the 3 minutes in which a place can open a room
        "        token_revocation:\n          enabled: true\n          ttl: 15m\n",
        // The application decides when an empty session ends (design, 3.3)
        "          empty_timeout: 300\n          departure_timeout: 300\n",
    )
        ->and(mediaServices()['livekit'])->not->toContain('development:')->not->toContain('debug_handler')->not->toContain('prometheus')->not->toContain('bind_addresses')
        // The other level is for a short time, so it is no setting to keep
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/.env.media.example'))->not->toContain('ROOMS_LOG_LEVEL');
});

test('the relay sends to no private address and to no other address of the server (#1930)', function () {
    // One fixed port for the voices and the pictures: on the server, the relay reaches nothing else
    expect(mediaServices()['livekit'])->toContain("          udp_port: \${ROOMS_UDP_PORT:-7882}\n", '          node_ip: ${ROOMS_NODE_IP:?', "          deny_peer_cidrs: [\${ROOMS_RELAY_DENY:-}]\n")
        ->not->toContain('allow_restricted_peer_cidrs')->not->toContain('port_range_start');
});

test('the media server starts only with a list of addresses that the relay can go without', function (string $deny, ?string $reason) {
    preg_match('~entrypoint:\n      - /bin/sh\n      - -c\n      - \|\n(.+?)\n    \w~s', mediaServices()['livekit'], $check);
    $script = str_replace(['$$', 'exec /livekit-server'], ['$', 'echo started'], $check[1]);
    $ran = new Process(['/bin/sh', '-c', $script], null, ['ROOMS_NODE_IP' => '203.0.113.5', 'ROOMS_RELAY_DENY' => $deny]);
    $ran->run();

    expect($check[1])->toEndWith('exec /livekit-server')
        ->and($ran->getExitCode())->toBe($reason === null ? 0 : 1)
        ->and(trim($ran->getOutput()))->toBe($reason === null ? 'started' : '')
        ->and($ran->getErrorOutput())->toContain($reason ?? '');
})->with([
    'none' => ['', null],
    'one' => ['203.0.113.6/32', null],
    'two, with a space' => ['203.0.113.6/32, 2001:db8::1/128', null],
    'an address that starts as the one of the server' => ['203.0.113.50/32', null],
    'the address of the server' => ['203.0.113.6/32,203.0.113.5/32', 'The relay needs it: take it out'],
    'a network' => ['203.0.113.0/24', 'Write each address with /32'],
    'an address without its range' => ['203.0.113.6', 'Write each address with /32'],
    'an IPv6 network' => ['203.0.113.6/32, 2001:db8::1/32', 'Write an IPv6 address with /128'],
    'an IPv4 address with the range of IPv6' => ['203.0.113.6/128', 'Write each address with /32'],
]);

test('the media server tells the application about a room, by its name in the network of the application (#1931)', function () {
    preg_match("~urls: \\['http://([a-z]+):(\d+)(/[a-z/]+)'\\]~", mediaServices()['livekit'], $address);
    $application = (string) file_get_contents(dirname(__DIR__, 2).'/compose.production.yaml');

    expect($address[3])->toBe(AnswerOnlyForOwnHostNames::ROOMS_WEBHOOK_PATH)
        ->and($address[1])->toBe(AnswerOnlyForOwnHostNames::SERVICE_NAME)
        ->and($application)->toContain("\n  {$address[1]}:\n    <<: *knowii\n    ports:\n      - '127.0.0.1:\${KNOWII_APP_PORT:-3400}:{$address[2]}'\n");
    expect(mediaServices()['livekit'])->toContain(
        "          api_key: \${ROOMS_API_KEY}\n          filter_params:\n            include_events: [participant_joined, participant_left, participant_connection_aborted, room_finished]\n",
    );
});

test('the media server answers the proxy on the server itself, and the media ports have one number inside and outside (#1930)', function () {
    preg_match("/^    ports:\n((?:      - '.*'\n)+)/m", mediaServices()['livekit'], $list);
    preg_match_all("/- '(.*)'/", $list[1] ?? '', $ports);
    $ports = $ports[1];

    expect(array_shift($ports))->toBe('127.0.0.1:${KNOWII_ROOMS_PORT:-3402}:7880')
        ->and($ports)->toHaveCount(3);
    foreach ($ports as $port) {
        expect($port)->toMatch('~^\$\{ROOMS_NODE_IP\}:(\$\{ROOMS_[A-Z]+_PORT:-\d+\}):\1(/udp)?$~');
    }
});

test('the example file and the Compose file know the same settings (#1930)', function () {
    preg_match_all('/\$\{([A-Z_]+)/', mediaCompose(), $inTheFile);
    preg_match_all('/^(?:# )?([A-Z_]+)=/m', (string) file_get_contents(dirname(__DIR__, 2).'/.env.media.example'), $inTheExample);

    expect($inTheExample[1])->toEqualCanonicalizing(array_values(array_diff(array_unique($inTheFile[1]), ['ROOMS_LOG_LEVEL'])));
});

test('the CI job of the media server looks at files that exist, and runs as a part of the job main (#1930)', function () {
    $root = dirname(__DIR__, 2);
    preg_match('/paths=\(\n(.*?)\n\s*\)/s', (string) file_get_contents($root.'/.github/workflows/rooms.yml'), $list);
    $paths = preg_split('/\s+/', trim($list[1] ?? '')) ?: [];

    expect($paths)->toContain('compose.media.yaml', 'app/Support/Rooms', 'app/Support/Films', 'apps/knowii/src/Components/Rooms');
    foreach ($paths as $path) {
        expect(file_exists($root.'/'.$path))->toBeTrue($path);
    }
    // The job reads the code and holds no secret, and a case of the real media server that does not run is a failure
    $workflow = (string) file_get_contents($root.'/.github/workflows/rooms.yml');
    expect($workflow)->toContain("\npermissions:\n  contents: read\n\njobs:\n")
        ->and($workflow)->not->toContain('write')->not->toContain('secrets.')->not->toContain('pull_request_target')
        ->and((string) file_get_contents($root.'/tools/test/rooms.sh'))->toContain('--fail-on-skipped tests/Unit/MediaServerContractTest.php')
        ->toContain('--fail-on-skipped tests/Unit/RoomWebhookSignatureTest.php')
        ->toContain('--fail-on-skipped tests/Unit/RecorderContractTest.php')
        ->toContain('--fail-on-skipped --filter "$1" tests/Unit/RecordingOfVoicesTest.php')
        ->toContain("\nvoices 'begins with the voices' ")->toContain("\nvoices 'follows each answer after a cut' ")->toContain("\nvoices 'the time of their yes' ")
        ->toContain('"${pest[@]}" --fail-on-skipped "$@" </dev/null || {', "\nfilm --filter 'the recorder stores one person the whole time' ", "\nfilm tests/Unit/FilmMakerContractTest.php\n", "\nfilm --filter 'no picture and no sound of the film' ")
        ->toContain('node tools/test/room-browser.mjs </dev/null || fail')
        ->and(substr_count((string) file_get_contents($root.'/tools/test/rooms.sh'), '--fail-on-skipped'))->toBe(7);
    expect((string) file_get_contents($root.'/.github/workflows/ci.yml'))->toContain("  rooms:\n    name: Rooms\n    uses: ./.github/workflows/rooms.yml\n");
});
