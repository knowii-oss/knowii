<?php

use Symfony\Component\Process\Process;

/*
 * The script that fetches a new image on a server (deploy/server/knowii-update.sh, #1172, ADR 0046). Each test runs
 * the real script with bash, with a fake docker and a fake curl first on the PATH (tests/Fixtures/server-update): they
 * answer from the files that the test writes, and they write every call to a file. No network, no Docker.
 */

const SERVER_UPDATE_REPOSITORY = 'ghcr.io/example/knowii';
const SERVER_UPDATE_SOURCE = 'example/knowii';
const SERVER_UPDATE_LEGAL_DIR = 'deploy/example/legal';
const SERVER_UPDATE_OLD_COMPOSE = "name: old\nservices: {}\n";
const SERVER_UPDATE_NEW_COMPOSE = "name: new\nservices: {}\n";

function serverUpdateDigest(string $character): string
{
    return 'sha256:'.str_repeat($character, 64);
}

function serverUpdateImage(string $character): string
{
    return SERVER_UPDATE_REPOSITORY.'@'.serverUpdateDigest($character);
}

function serverUpdateRevision(string $character): string
{
    return str_repeat($character, 40);
}

/**
 * A temporary folder with the fakes, the folder of the stack and the path of the state folder (not made)
 *
 * @return array{root: string, fake: string, stack: string, state: string}
 */
function serverUpdateFolders(): array
{
    $root = sys_get_temp_dir().'/knowii-update-test-'.bin2hex(random_bytes(6));
    $folders = ['root' => $root, 'fake' => $root.'/fake', 'stack' => $root.'/stack', 'state' => $root.'/state'];
    foreach ([$root.'/bin', $folders['fake'].'/labels', $folders['fake'].'/empty', $folders['stack']] as $folder) {
        mkdir($folder, 0777, true);
    }
    foreach (['docker', 'curl'] as $fake) {
        copy(dirname(__DIR__).'/Fixtures/server-update/'.$fake, $root.'/bin/'.$fake);
        chmod($root.'/bin/'.$fake, 0755);
    }
    file_put_contents($folders['fake'].'/repository', SERVER_UPDATE_REPOSITORY);
    file_put_contents($folders['stack'].'/compose.production.yaml', SERVER_UPDATE_OLD_COMPOSE);
    file_put_contents($folders['stack'].'/.env', "COMPOSE_PROJECT_NAME=example\n");

    return $folders;
}

/**
 * Makes the state folder as systemd does (mode 700) and writes the given files in it
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 * @param  array<string, string>  $files
 */
function serverUpdateState(array $folders, array $files = []): void
{
    if (! is_dir($folders['state'])) {
        mkdir($folders['state']);
    }
    chmod($folders['state'], 0700);
    foreach ($files as $name => $content) {
        file_put_contents($folders['state'].'/'.$name, $content);
    }
}

/**
 * The image $running runs in the app container, and the registry gives $remote for the followed tag
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 */
function serverUpdateImages(array $folders, string $running, string $remote): void
{
    file_put_contents($folders['fake'].'/running-app', "c-app\n");
    file_put_contents($folders['fake'].'/container-image', serverUpdateImage($running)."\n");
    file_put_contents($folders['fake'].'/remote', serverUpdateDigest($remote));
}

/**
 * The commit label of the image $image and the archive of its commit, with a Compose file and the legal texts.
 * $links: 'compose' makes the Compose file a link, 'legal' adds a link to the folder of the legal texts.
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 */
function serverUpdateCommit(array $folders, string $image, string $compose = SERVER_UPDATE_NEW_COMPOSE, bool $withLegalTexts = true, string $links = ''): void
{
    $digest = serverUpdateDigest($image);
    $revision = serverUpdateRevision($image);
    file_put_contents($folders['fake']."/labels/{$digest}.revision", $revision."\n");

    $source = $folders['root'].'/source-'.$image;
    $top = $source."/knowii-{$revision}";
    mkdir($top, 0777, true);
    if ($links === 'compose') {
        symlink('/etc/hostname', $top.'/compose.production.yaml');
    } else {
        file_put_contents($top.'/compose.production.yaml', $compose);
    }
    if ($withLegalTexts) {
        mkdir($top.'/'.SERVER_UPDATE_LEGAL_DIR, 0777, true);
        file_put_contents($top.'/'.SERVER_UPDATE_LEGAL_DIR.'/policy.md', "# Policy\n");
        file_put_contents($top.'/'.SERVER_UPDATE_LEGAL_DIR.'/subprocessors.json', "[]\n");
        if ($links === 'legal') {
            symlink('/etc/hostname', $top.'/'.SERVER_UPDATE_LEGAL_DIR.'/imprint.md');
        }
    }
    (new Process(['tar', '-c', '-z', '-f', $folders['fake'].'/archive.tar.gz', '-C', $source, "knowii-{$revision}"]))->mustRun();
}

/**
 * Runs the script with the fakes first on the PATH. The settings default to a plain run: no legal texts, no renewal of
 * the containers.
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 * @param  array<string, string>  $settings
 */
function serverUpdateRun(array $folders, array $settings = []): Process
{
    $process = new Process(['bash', dirname(__DIR__, 2).'/deploy/server/knowii-update.sh'], $folders['root'], [
        'PATH' => $folders['root'].'/bin:'.(string) getenv('PATH'),
        'FAKE' => $folders['fake'],
        'TZ' => 'UTC',
        'STATE_DIRECTORY' => '',
        'KNOWII_DIR' => $folders['stack'],
        'KNOWII_STATE_DIR' => $folders['state'],
        'KNOWII_COMPOSE_FILE' => 'compose.production.yaml',
        'KNOWII_COMPOSE_OVERRIDE_FILE' => '',
        'KNOWII_IMAGE_REPOSITORY' => SERVER_UPDATE_REPOSITORY,
        'KNOWII_FOLLOW_TAG' => 'main',
        'KNOWII_SOURCE_REPOSITORY' => SERVER_UPDATE_SOURCE,
        'KNOWII_LEGAL_DIR' => '',
        'KNOWII_BACKUP' => '',
        'KNOWII_WAIT_TIMEOUT' => '300',
        'KNOWII_RENEW_CONTAINERS' => 'false',
        'KNOWII_RENEW_HOUR' => '04',
        'KNOWII_NOW' => '',
        ...$settings,
    ]);
    $process->setTimeout(60);
    $process->run();

    return $process;
}

/**
 * The calls of the fakes, one line each: "KNOWII_IMAGE=<value> docker <arguments>" or "curl <arguments>"
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 * @return list<string>
 */
function serverUpdateCalls(array $folders): array
{
    $file = $folders['fake'].'/calls';

    return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
}

/**
 * The calls that contain each of the given parts
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 * @return list<string>
 */
function serverUpdateCallsWith(array $folders, string ...$parts): array
{
    return array_values(array_filter(serverUpdateCalls($folders), static function (string $call) use ($parts): bool {
        foreach ($parts as $part) {
            if (! str_contains($call, $part)) {
                return false;
            }
        }

        return true;
    }));
}

/**
 * The images that the given calls start (the KNOWII_IMAGE of each call)
 *
 * @param  list<string>  $calls
 * @return list<string>
 */
function serverUpdateStartedImages(array $calls): array
{
    return array_map(static fn (string $call): string => substr((string) strtok($call, ' '), strlen('KNOWII_IMAGE=')), $calls);
}

/**
 * The names of the files in a tar archive
 *
 * @return list<string>
 */
function serverUpdateTarNames(string $archive): array
{
    $process = new Process(['tar', '-t', '-f', $archive]);
    $process->mustRun();

    return array_values(array_filter(explode("\n", trim($process->getOutput())), static fn (string $name): bool => $name !== '' && $name !== './'));
}

/**
 * A tar archive of the given files, as the legal texts in the volume
 *
 * @param  array<string, string>  $files
 */
function serverUpdateTar(string $root, string $archive, array $files): void
{
    $folder = $root.'/tar-'.bin2hex(random_bytes(4));
    mkdir($folder);
    foreach ($files as $name => $content) {
        file_put_contents($folder.'/'.$name, $content);
    }
    (new Process(['tar', '-c', '-f', $archive, '-C', $folder, '.']))->mustRun();
}

function serverUpdateMode(string $path): string
{
    return substr(sprintf('%o', fileperms($path)), -3);
}

beforeEach(function () {
    $this->folders = serverUpdateFolders();
});

afterEach(function () {
    (new Process(['rm', '-rf', '--', $this->folders['root']]))->run();
});

// --- Nothing new -------------------------------------------------------------------------------------------------------

test('the same digest in the registry and in the app container: nothing is pulled or started, and the image is recorded (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' pull '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'buildx imagetools inspect '.SERVER_UPDATE_REPOSITORY.':main'))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('a')."\n")
        ->and(serverUpdateMode($this->folders['state']))->toBe('700')
        ->and(serverUpdateMode($this->folders['state'].'/deployed'))->toBe('600');
});

test('an app container started with the tag is noted by the digest of its image (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    file_put_contents($this->folders['fake'].'/container-image', SERVER_UPDATE_REPOSITORY.":main\n");
    file_put_contents($this->folders['fake'].'/container-image-id', 'image-'.serverUpdateDigest('a')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('a')."\n");
});

// --- A new image -------------------------------------------------------------------------------------------------------

test('a new digest: the legal texts of the same commit, the start, the deep check, then the record and the clean-up (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', SERVER_UPDATE_OLD_COMPOSE);
    serverUpdateTar($this->folders['root'], $this->folders['fake'].'/legal-volume.tar', ['policy.md' => "# Old\n"]);

    $run = serverUpdateRun($this->folders, ['KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    $calls = serverUpdateCalls($this->folders);
    $position = static function (string ...$parts) use ($calls): int {
        foreach ($calls as $index => $call) {
            if (array_filter($parts, static fn (string $part): bool => ! str_contains($call, $part)) === []) {
                return $index;
            }
        }

        return -1;
    };

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('deployed '.serverUpdateImage('b').' (commit '.serverUpdateRevision('b').')')
        // The order: pull, download, copy of the texts of before, copy of the new texts, start, deep check
        ->and($position(' pull --quiet '.serverUpdateImage('b')))->toBeGreaterThan(-1)
        ->and($position('curl ', 'https://github.com/'.SERVER_UPDATE_SOURCE.'/archive/'.serverUpdateRevision('b').'.tar.gz'))->toBeGreaterThan($position(' pull --quiet '.serverUpdateImage('b')))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('a'), ' run ', 'tar -c '))->toBeGreaterThan($position('curl '))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), ' run ', 'tar -x '))->toBeGreaterThan($position(' run ', 'tar -c '))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), ' up --detach --remove-orphans --wait --wait-timeout 300'))->toBeGreaterThan($position(' run ', 'tar -x '))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), 'exec -T app php artisan app:health'))->toBeGreaterThan($position(' up '))
        // The Compose file of the server and its .env stay as they are
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_get_contents($this->folders['stack'].'/.env'))->toBe("COMPOSE_PROJECT_NAME=example\n")
        ->and($run->getOutput())->not->toContain('differs')
        ->and(serverUpdateTarNames($this->folders['fake'].'/legal-copied.tar'))->toEqualCanonicalizing(['./policy.md', './subprocessors.json'])
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('b')."\n")
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse()
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse();
});

test('an update makes a snapshot first, and does not begin when that fails (#1182)', function (string $name, int $exitCode, int $started) {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    file_put_contents($this->folders['root'].'/bin/knowii-backup', "#!/bin/sh\necho \"knowii-backup \$*\" >>\"\$FAKE/calls\"\nexit {$exitCode}\n");
    chmod($this->folders['root'].'/bin/knowii-backup', 0755);

    $run = serverUpdateRun($this->folders, ['KNOWII_BACKUP' => $name]);

    $calls = implode("\n", serverUpdateCalls($this->folders));
    expect($run->getExitCode())->toBe($exitCode)
        ->and(serverUpdateCallsWith($this->folders, 'knowii-backup'))->toBe($name === '' ? [] : ['knowii-backup run --before-update example'])
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('b'), ' up '))->toHaveCount($started)
        // Before the first change, and with no record: the next run tries the same image again
        ->and($name === '' || $started === 0 || strpos($calls, 'knowii-backup run') < strpos($calls, ' up '))->toBeTrue()
        ->and(is_file($this->folders['state'].'/failed') || is_file($this->folders['state'].'/deploying'))->toBeFalse();

    // A backup is long: after a failure, the timer of 5 minutes waits for an hour
    if ($exitCode === 1) {
        $later = fn (): Process => serverUpdateRun($this->folders, ['KNOWII_BACKUP' => $name]);
        expect($later()->getErrorOutput())->toContain('failed in the last hour')->and(serverUpdateCallsWith($this->folders, 'knowii-backup'))->toHaveCount(1);
        touch($this->folders['state'].'/backup-failed', time() - 3700);
        $later();
        expect(serverUpdateCallsWith($this->folders, 'knowii-backup'))->toHaveCount(2);
    }
})->with(['no backups' => ['', 0, 1], 'a snapshot' => ['example', 0, 1], 'a snapshot that fails' => ['example', 1, 0]]);

test('no update begins while a restore is not finished (#1182)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    mkdir($this->folders['root'].'/backups/example', 0700, true);
    touch($this->folders['root'].'/backups/example/restoring');

    $run = serverUpdateRun($this->folders, ['KNOWII_BACKUP' => 'example', 'KNOWII_BACKUP_STATE' => $this->folders['root'].'/backups']);

    expect($run->getExitCode())->toBe(0)->and($run->getOutput())->toContain('a restore of example is not finished')->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('a name of backups that is a path is refused (#1182)', function () {
    $run = serverUpdateRun($this->folders, ['KNOWII_BACKUP' => '../example']);

    expect($run->getExitCode())->toBe(1)->and($run->getErrorOutput())->toContain('KNOWII_BACKUP');
});

test('the archive comes from the source repository of the settings, over https only, with limits (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');

    $run = serverUpdateRun($this->folders);

    $curl = serverUpdateCallsWith($this->folders, 'curl ');
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($curl)->toHaveCount(1)
        ->and($curl[0])->toContain('--proto =https --proto-redir =https --connect-timeout 30 --max-time 300 --max-filesize 209715200 --output ')
        ->and($curl[0])->toEndWith(' https://github.com/'.SERVER_UPDATE_SOURCE.'/archive/'.serverUpdateRevision('b').'.tar.gz')
        // The source repository is never read from the image
        ->and(serverUpdateCallsWith($this->folders, 'org.opencontainers.image.source'))->toBe([]);
});

test('without the buildx plugin, or when it gives no answer, a pull of the followed tag gives the digest (#1172)', function (string $fault) {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    touch($this->folders['fake'].'/'.$fault);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' pull --quiet '.SERVER_UPDATE_REPOSITORY.':main'))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('b'), ' up '))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('b')."\n");
})->with(['no-buildx', 'imagetools-fails']);

test('without the buildx plugin and the same digest, nothing starts (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    touch($this->folders['fake'].'/no-buildx');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('the clean-up removes only the images that this instance pulled, and keeps the one that runs, the one before and the ones in use (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    serverUpdateState($this->folders, ['pulled' => implode("\n", [serverUpdateDigest('a'), serverUpdateDigest('c'), serverUpdateDigest('d')])."\n"]);
    file_put_contents($this->folders['fake'].'/in-use', serverUpdateImage('d')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' image rm '))->toBe([
            'KNOWII_IMAGE= docker image rm '.serverUpdateImage('c'),
            'KNOWII_IMAGE= docker image rm '.serverUpdateImage('d'),
        ])
        ->and(file_get_contents($this->folders['state'].'/pulled'))->toBe(implode("\n", [serverUpdateDigest('a'), serverUpdateDigest('d'), serverUpdateDigest('b')])."\n");
});

// --- A failed check ----------------------------------------------------------------------------------------------------

test('a failed deep check: the legal texts and the image of before come back, and the digest is recorded (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    serverUpdateTar($this->folders['root'], $this->folders['fake'].'/legal-volume.tar', ['policy.md' => "# Old\n", 'imprint.md' => "# Old\n"]);
    file_put_contents($this->folders['fake'].'/health-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('the new image failed at php artisan app:health')
        ->and($run->getErrorOutput())->toContain('rolled back: '.serverUpdateImage('a').' runs again')
        ->and($run->getErrorOutput())->toContain('delete '.$this->folders['state'].'/failed')
        ->and(serverUpdateStartedImages(serverUpdateCallsWith($this->folders, ' up ')))->toBe([serverUpdateImage('b'), serverUpdateImage('a')])
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), 'app:health'))->toHaveCount(1)
        // The texts of before, exactly, with the image of before
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), ' run ', '-delete'))->toHaveCount(1)
        ->and(file_get_contents($this->folders['fake'].'/legal-restored.tar'))->toBe(file_get_contents($this->folders['fake'].'/legal-volume.tar'))
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n")
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('a')."\n")
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse()
        ->and(serverUpdateCallsWith($this->folders, ' image rm '))->toBe([]);
});

test('a failed copy of the legal texts: the texts and the image of before come back (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    serverUpdateTar($this->folders['root'], $this->folders['fake'].'/legal-volume.tar', ['policy.md' => "# Old\n"]);
    file_put_contents($this->folders['fake'].'/legal-copy-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('the new image failed at the copy of the legal texts')
        ->and(serverUpdateStartedImages(serverUpdateCallsWith($this->folders, ' up ')))->toBe([serverUpdateImage('a')])
        ->and(file_get_contents($this->folders['fake'].'/legal-restored.tar'))->toBe(file_get_contents($this->folders['fake'].'/legal-volume.tar'))
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
});

test('a service that does not become healthy: the image of before comes back (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    file_put_contents($this->folders['fake'].'/up-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('the new image failed at the start')
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), ' up '))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
});

test('the last lines of a container that did not start are in the journal before the way back removes it (#1943)', function (bool $logs) {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    $fake = $this->folders['fake'];
    file_put_contents($fake.'/up-fails', serverUpdateImage('b')."\n");
    file_put_contents($fake.'/containers', "c-app\nc-queue\nc-postgres\nc-reverb\nc-gone\n");
    foreach (['c-app' => 'app restarting unhealthy', 'c-queue' => 'queue created ', 'c-postgres' => 'postgres running healthy', 'c-reverb' => 'reverb running '] as $container => $state) {
        file_put_contents($fake.'/state-'.$container, $state."\n");
    }
    file_put_contents($fake.'/logs-c-app', "STORAGE: the reason of the start that failed\n");
    if (! $logs) {
        touch($fake.'/logs-fail');
    }

    $run = serverUpdateRun($this->folders);

    $calls = serverUpdateCalls($this->folders);
    $position = static fn (string ...$parts): int|false => array_find_key($calls, static fn (string $call): bool => array_all($parts, static fn (string $part): bool => str_contains($call, $part))) ?? false;
    // Without the lines, the way back is the same
    expect($run->getExitCode())->toBe(3)->and($run->getErrorOutput())->toContain('the last lines of app (restarting unhealthy):')
        ->and(str_contains($run->getErrorOutput(), 'STORAGE: the reason of the start that failed'))->toBe($logs)->and(str_contains($run->getErrorOutput(), 'the end of c-app'))->toBe($logs)
        ->and(serverUpdateCallsWith($this->folders, 'docker logs'))->toBe(['KNOWII_IMAGE= docker logs --tail 20 c-app'])
        // The settings of a container have its passwords: the script asks for its state, and never for them
        ->and(array_filter($calls, static fn (string $call): bool => str_contains($call, 'docker inspect') && preg_match('/Env|--format \{\{json \.(Config)?\}\}/', $call) === 1))->toBe([])
        ->and($position('docker logs'))->toBeLessThan($position('KNOWII_IMAGE='.serverUpdateImage('a'), ' up '));
})->with(['with its lines' => true, 'with a Docker that gives none' => false]);

test('a record of the failed digest that cannot be written never stops the roll back (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    serverUpdateState($this->folders);
    mkdir($this->folders['state'].'/failed.new');
    file_put_contents($this->folders['fake'].'/health-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('the record of the digest that failed could not be written')
        ->and(serverUpdateStartedImages(serverUpdateCallsWith($this->folders, ' up ')))->toBe([serverUpdateImage('b'), serverUpdateImage('a')]);
});

test('the next runs skip the digest that failed, name it and say how to clear the record (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateState($this->folders, ['failed' => serverUpdateDigest('b')."\n"]);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('skipped '.serverUpdateImage('b').': this image failed before, and '.serverUpdateImage('a').' runs')
        ->and($run->getErrorOutput())->toContain('To try it again, delete '.$this->folders['state'].'/failed')
        ->and(serverUpdateCallsWith($this->folders, ' pull '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('a newer digest after one that failed is tried, and its success clears the record (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'c');
    serverUpdateCommit($this->folders, 'c');
    serverUpdateState($this->folders, ['failed' => serverUpdateDigest('b')."\n"]);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse()
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('c')."\n");
});

test('a roll back that fails too: exit code 4, and the next runs do nothing until the record is cleared (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    file_put_contents($this->folders['fake'].'/health-fails', serverUpdateImage('b')."\n".serverUpdateImage('a')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(4)
        ->and($run->getErrorOutput())->toContain('the roll back failed at php artisan app:health')
        ->and($run->getErrorOutput())->toContain('documentation/runbooks/deploy-and-roll-back-acceptance.md')
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n")
        ->and(file_exists($this->folders['state'].'/blocked'))->toBeTrue()
        ->and(file_get_contents($this->folders['state'].'/deployed'))->not->toContain(serverUpdateDigest('b'));

    // The next run: the new image may run in the app container, and it is never taken for a success
    file_put_contents($this->folders['fake'].'/container-image', serverUpdateImage('b')."\n");
    unlink($this->folders['fake'].'/calls');
    $next = serverUpdateRun($this->folders);

    expect($next->getExitCode())->toBe(4)
        ->and($next->getErrorOutput())->toContain('a roll back failed before: the script does nothing until a person acts')
        ->and($next->getErrorOutput())->toContain('delete '.$this->folders['state'].'/blocked')
        ->and(serverUpdateCalls($this->folders))->toBe([])
        ->and(file_get_contents($this->folders['state'].'/deployed'))->not->toContain(serverUpdateDigest('b'));
});

test('the image that runs is the one that failed: exit code 4, never recorded as deployed (#1172)', function () {
    serverUpdateImages($this->folders, 'b', 'b');
    serverUpdateState($this->folders, ['failed' => serverUpdateDigest('b')."\n", 'deployed' => serverUpdateImage('a')."\n"]);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(4)
        ->and($run->getErrorOutput())->toContain('the image that runs, '.serverUpdateImage('b').', is the one that failed. Act by hand')
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('a')."\n")
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('a run that stopped before its end: the next run puts the legal texts and the image of before back (#1172)', function () {
    // The stopped run had started the new image b
    serverUpdateImages($this->folders, 'b', 'b');
    serverUpdateTar($this->folders['root'], $this->folders['root'].'/legal.previous.tar', ['policy.md' => "# Old\n"]);
    serverUpdateState($this->folders, [
        'deploying' => implode("\n", [
            'target='.serverUpdateImage('b'),
            'previous='.serverUpdateImage('a'),
            'legal='.$this->folders['state'].'/legal.previous.tar',
        ])."\n",
        'legal.previous.tar' => (string) file_get_contents($this->folders['root'].'/legal.previous.tar'),
        'deployed' => serverUpdateImage('a')."\n",
    ]);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('a run stopped before its end while it started '.serverUpdateImage('b'))
        ->and($run->getErrorOutput())->toContain('rolled back: '.serverUpdateImage('a').' runs again')
        ->and(serverUpdateStartedImages(serverUpdateCallsWith($this->folders, ' up ')))->toBe([serverUpdateImage('a')])
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_get_contents($this->folders['fake'].'/legal-restored.tar'))->toBe(file_get_contents($this->folders['root'].'/legal.previous.tar'))
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n")
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('a')."\n")
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse()
        ->and(serverUpdateCallsWith($this->folders, 'buildx'))->toBe([]);
});

test('a record of a stopped run that cannot be read stops the runs (#1172)', function () {
    serverUpdateImages($this->folders, 'b', 'b');
    serverUpdateState($this->folders, ['deploying' => "target=somewhere\nprevious=".serverUpdateImage('a')."\nlegal=/etc/passwd\n"]);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(4)
        ->and($run->getErrorOutput())->toContain('cannot be read')
        ->and(file_exists($this->folders['state'].'/blocked'))->toBeTrue()
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

// --- Refused before anything stops -------------------------------------------------------------------------------------

test('an image without the commit label is refused (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('org.opencontainers.image.revision')
        ->and(serverUpdateCallsWith($this->folders, 'curl '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('an archive without the folder of the legal texts is refused (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', SERVER_UPDATE_NEW_COMPOSE, false);

    $run = serverUpdateRun($this->folders, ['KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('does not hold the files that the settings name')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('a link in the archive is refused: as the Compose file, or in the folder of the legal texts (#1172)', function (string $link, array $settings, string $message) {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', SERVER_UPDATE_NEW_COMPOSE, true, $link);

    $run = serverUpdateRun($this->folders, $settings);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain($message)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' run '))->toBe([])
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
})->with([
    'the Compose file' => ['compose', [], 'compose.production.yaml of the commit '.serverUpdateRevision('b').' is not a file'],
    'a legal text' => ['legal', ['KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR], 'holds something else than files'],
]);

test('a failed download, an archive that cannot be read, or a failed pull changes nothing and records nothing (#1172)', function (string $fault) {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    match ($fault) {
        'download' => touch($this->folders['fake'].'/download-fails'),
        'archive' => file_put_contents($this->folders['fake'].'/archive.tar.gz', "<html>a page, not an archive</html>\n"),
        default => file_put_contents($this->folders['fake'].'/pull-fails', serverUpdateImage('b')."\n"),
    };

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('the next run tries again')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse();
})->with(['download', 'archive', 'pull']);

test('a registry that does not answer: exit code 1, nothing recorded (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    touch($this->folders['fake'].'/registry-down');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('the registry gave no digest for '.SERVER_UPDATE_REPOSITORY.':main')
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse();
});

test('no image runs and none was started before: the first start is by hand (#1172)', function () {
    file_put_contents($this->folders['fake'].'/remote', serverUpdateDigest('b'));

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('start the stack by hand first')
        ->and(serverUpdateCallsWith($this->folders, ' pull '))->toBe([]);
});

// --- The Compose file of the server ------------------------------------------------------------------------------------

test('a Compose file of the commit that differs: the file of the server stays byte for byte, and a line asks to update it at each run (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', SERVER_UPDATE_NEW_COMPOSE);
    $installed = "# the file of this server\r\nname: old\nservices: {}\n\n";
    file_put_contents($this->folders['stack'].'/compose.production.yaml', $installed);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('the Compose file of the commit '.serverUpdateRevision('b').' differs from '.$this->folders['stack'].'/compose.production.yaml: the new image starts with the file of this server. Update it by hand')
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe($installed)
        // The downloaded file is never beside the installed one: the folder holds the files of the operator only
        ->and(array_values(array_diff(scandir($this->folders['stack']) ?: [], ['.', '..'])))->toBe(['.env', 'compose.production.yaml'])
        ->and(serverUpdateCallsWith($this->folders, ' config'))->toBe([])
        ->and(serverUpdateMode($this->folders['state'].'/commit-compose'))->toBe('600');

    // The next run, with nothing new: the same line, the same file
    serverUpdateImages($this->folders, 'b', 'b');
    $next = serverUpdateRun($this->folders);

    expect($next->getExitCode())->toBe(0, $next->getErrorOutput())
        ->and($next->getOutput())->toContain('the Compose file of the commit '.serverUpdateRevision('b').' of the image that runs differs from '.$this->folders['stack'].'/compose.production.yaml. Update it by hand')
        ->and($next->getOutput())->toContain('the script never changes it')
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe($installed);

    // The operator updates the file: no line any more
    file_put_contents($this->folders['stack'].'/compose.production.yaml', SERVER_UPDATE_NEW_COMPOSE);
    $updated = serverUpdateRun($this->folders);

    expect($updated->getExitCode())->toBe(0, $updated->getErrorOutput())
        ->and($updated->getOutput())->not->toContain('differs');
});

test('the override file of the server is passed after the Compose file, and never written (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    file_put_contents($this->folders['stack'].'/compose.override.yaml', "services: {}\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_COMPOSE_OVERRIDE_FILE' => 'compose.override.yaml']);

    $stack = $this->folders['stack'];
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, "-f {$stack}/compose.production.yaml -f {$stack}/compose.override.yaml up "))->toHaveCount(1)
        ->and(file_get_contents($stack.'/compose.override.yaml'))->toBe("services: {}\n");
});

test('a deployment writes its record before the first change of the stack, and removes it after the deep check (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');

    $run = serverUpdateRun($this->folders, ['KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    $record = 'target='.serverUpdateImage('b')."\nprevious=".serverUpdateImage('a')."\nlegal=".$this->folders['state']."/legal.previous.tar\n";
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        // The fake docker keeps the record as it is at the copy of the legal texts (the first change) and at the start
        ->and(file_exists($this->folders['fake'].'/deploying-at-legal-copy'))->toBeTrue()
        ->and((string) @file_get_contents($this->folders['fake'].'/deploying-at-legal-copy'))->toBe($record)
        ->and((string) @file_get_contents($this->folders['fake'].'/deploying-at-up'))->toBe($record)
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse();
});

// --- Settings, the state folder and the lock ---------------------------------------------------------------------------

test('a wrong setting stops the script before any call (#1172)', function (array $settings, string $message) {
    $run = serverUpdateRun($this->folders, $settings);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain($message)
        ->and(serverUpdateCalls($this->folders))->toBe([]);
})->with([
    'no folder' => [['KNOWII_DIR' => ''], 'KNOWII_DIR is not set'],
    'a relative folder' => [['KNOWII_DIR' => 'stack'], 'KNOWII_DIR must be the absolute path'],
    'a Compose file that is not there' => [['KNOWII_COMPOSE_FILE' => 'compose.yaml'], 'KNOWII_COMPOSE_FILE must be the name of a file'],
    'a Compose file with a path' => [['KNOWII_COMPOSE_FILE' => '../compose.yaml'], 'KNOWII_COMPOSE_FILE must be the name of a file'],
    'a tag with a command' => [['KNOWII_FOLLOW_TAG' => 'main;true'], 'KNOWII_FOLLOW_TAG is not an image tag'],
    'a repository with upper case' => [['KNOWII_IMAGE_REPOSITORY' => 'ghcr.io/Example/knowii'], 'KNOWII_IMAGE_REPOSITORY is not an image name'],
    'a source that is an address' => [['KNOWII_SOURCE_REPOSITORY' => 'https://example.com/x'], 'KNOWII_SOURCE_REPOSITORY must be <owner>/<repository>'],
    'a source with ..' => [['KNOWII_SOURCE_REPOSITORY' => '../x'], 'KNOWII_SOURCE_REPOSITORY must be <owner>/<repository>'],
    'a legal folder outside the repository' => [['KNOWII_LEGAL_DIR' => 'deploy/../../etc'], 'KNOWII_LEGAL_DIR must be a folder of the repository'],
    'an absolute legal folder' => [['KNOWII_LEGAL_DIR' => '/etc'], 'KNOWII_LEGAL_DIR must be a folder of the repository'],
    'a switch that is not true or false' => [['KNOWII_RENEW_CONTAINERS' => 'yes'], 'KNOWII_RENEW_CONTAINERS must be true or false'],
    'an hour with one digit' => [['KNOWII_RENEW_HOUR' => '4'], 'KNOWII_RENEW_HOUR must be an hour with two digits'],
    'no state folder' => [['KNOWII_STATE_DIR' => ''], 'the state folder must be an absolute path'],
]);

test('a state folder of another mode is refused and keeps its mode (#1172)', function () {
    mkdir($this->folders['state']);
    chmod($this->folders['state'], 0755);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('the state folder must be a folder of this user with the mode 700')
        ->and(serverUpdateMode($this->folders['state']))->toBe('755')
        ->and(serverUpdateCalls($this->folders))->toBe([]);
});

test('a LOG_DAILY_DAYS of the .env that is not a number of days stops the script (#1172)', function () {
    file_put_contents($this->folders['stack'].'/.env', "COMPOSE_PROJECT_NAME=example\nLOG_DAILY_DAYS=1\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('LOG_DAILY_DAYS of '.$this->folders['stack'].'/.env must be a number of days, 2 or more')
        ->and(serverUpdateCalls($this->folders))->toBe([]);
});

test('one run at a time: a second run while the lock is held does nothing (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateState($this->folders);
    $lock = fopen($this->folders['state'].'/lock', 'c');
    expect($lock)->not->toBeFalse();
    if ($lock === false) {
        return;
    }
    flock($lock, LOCK_EX);

    $run = serverUpdateRun($this->folders);

    flock($lock, LOCK_UN);
    fclose($lock);
    expect($run->getExitCode())->toBe(0)
        ->and($run->getOutput())->toContain('another run is busy')
        ->and(serverUpdateCalls($this->folders))->toBe([]);
});

// --- The age of the container logs -------------------------------------------------------------------------------------

test('at the renewal hour, containers older than LOG_DAILY_DAYS - 1 days are recreated with the same image, and the volumes stay (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    file_put_contents($this->folders['fake'].'/containers', "c-app\nc-postgres\n");
    file_put_contents($this->folders['fake'].'/created-c-app', "2026-12-19T10:00:00.123456789Z\n");
    file_put_contents($this->folders['fake'].'/created-c-postgres', "2026-12-06T04:05:00.5Z\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true', 'KNOWII_NOW' => (string) strtotime('2026-12-20T04:10:00Z')]);

    $up = serverUpdateCallsWith($this->folders, ' up ');
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('older than 13 days, and no log line stays longer than 14 days. The application stops for up to a minute or two.')
        ->and($up)->toHaveCount(1)
        ->and($up[0])->toStartWith('KNOWII_IMAGE='.serverUpdateImage('a').' ')
        ->and($up[0])->toContain('up --detach --force-recreate --wait')
        ->and($up[0])->not->toContain(' -v')
        ->and(serverUpdateCallsWith($this->folders, ' down'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'volume'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), 'app:health'))->toHaveCount(1);
});

test('the days of the renewal come from LOG_DAILY_DAYS of the .env, the number of the privacy policy (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    file_put_contents($this->folders['stack'].'/.env', "COMPOSE_PROJECT_NAME=example\nLOG_DAILY_DAYS=\"7\" # the policy\n");
    file_put_contents($this->folders['fake'].'/containers', "c-app\n");
    file_put_contents($this->folders['fake'].'/created-c-app', "2026-12-13T04:30:00Z\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true', 'KNOWII_NOW' => (string) strtotime('2026-12-20T04:10:00Z')]);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('older than 6 days, and no log line stays longer than 7 days')
        ->and(serverUpdateCallsWith($this->folders, ' up --detach --force-recreate'))->toHaveCount(1);
});

test('the default days of the script are the default of LOG_DAILY_DAYS in the configuration (#1172)', function () {
    $root = dirname(__DIR__, 2);
    preg_match('/^readonly DEFAULT_LOG_DAYS=(\d+)$/m', (string) file_get_contents($root.'/deploy/server/knowii-update.sh'), $script);
    preg_match("/env\\('LOG_DAILY_DAYS', (\\d+)\\)/", (string) file_get_contents($root.'/config/logging.php'), $config);

    expect($script[1] ?? null)->not->toBeNull()
        ->and($script[1] ?? null)->toBe($config[1] ?? 'missing');
});

test('at any hour, containers older than LOG_DAILY_DAYS days minus 12 hours are recreated (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    file_put_contents($this->folders['fake'].'/containers', "c-app\n");
    file_put_contents($this->folders['fake'].'/created-c-app', "2026-12-06T21:00:00Z\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true', 'KNOWII_NOW' => (string) strtotime('2026-12-20T10:00:00Z')]);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up --detach --force-recreate'))->toHaveCount(1);
});

test('the renewal does not wait for the registry (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    touch($this->folders['fake'].'/registry-down');
    file_put_contents($this->folders['fake'].'/containers', "c-app\n");
    file_put_contents($this->folders['fake'].'/created-c-app', "2026-12-01T04:00:00Z\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true', 'KNOWII_NOW' => (string) strtotime('2026-12-20T04:10:00Z')]);

    expect($run->getExitCode())->toBe(1)
        ->and(serverUpdateCallsWith($this->folders, ' up --detach --force-recreate'))->toHaveCount(1);
});

test('no renewal for younger containers, at another hour, or when the setting is off (#1172)', function (string $created, string $now, string $renew) {
    serverUpdateImages($this->folders, 'a', 'a');
    file_put_contents($this->folders['fake'].'/containers', "c-app\n");
    file_put_contents($this->folders['fake'].'/created-c-app', $created."\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => $renew, 'KNOWII_NOW' => (string) strtotime($now)]);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
})->with([
    'younger than 13 days' => ['2026-12-07T05:00:00Z', '2026-12-20T04:10:00Z', 'true'],
    'another hour, younger than 13 days and a half' => ['2026-12-07T04:00:00Z', '2026-12-20T10:00:00Z', 'true'],
    'the setting is off' => ['2026-12-01T04:00:00Z', '2026-12-20T04:10:00Z', 'false'],
]);

// --- The media services (KNOWII_KIND=media, #1930) --------------------------------------------------------------------

/**
 * A media project beside the application, whose container runs what its files say ($running: the hash of the container)
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 */
function serverUpdateMedia(array $folders, string $running = 'h1', string $wanted = 'h1'): void
{
    mkdir($folders['root'].'/media');
    foreach ([
        'root/media/compose.media.yaml' => "name: example-media\n",
        'fake/media-config' => "name: example-media\nservices: {}\n",
        'fake/app-config' => "name: example\nservices: {}\n",
        'fake/media-hashes' => "livekit {$wanted}\n",
        'fake/containers' => "c-livekit\n",
        'fake/hash-c-livekit' => $running."\n",
        'fake/state-c-livekit' => "running healthy\n",
        'fake/created-c-livekit' => "2026-12-19T04:00:00Z\n",
        'fake/idle' => "0\n",
    ] as $file => $content) {
        [$folder, $name] = explode('/', $file, 2);
        file_put_contents($folders[$folder].'/'.$name, $content);
    }
}

/**
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 * @param  array<string, string>  $settings
 */
function serverUpdateMediaRun(array $folders, array $settings = []): Process
{
    return serverUpdateRun($folders, [
        'KNOWII_KIND' => 'media',
        'KNOWII_DIR' => $folders['root'].'/media',
        'KNOWII_COMPOSE_FILE' => '',
        'KNOWII_COMPOSE_PROFILES' => 'rooms',
        'KNOWII_APP_DIR' => $folders['stack'],
        'KNOWII_RETRY_SECONDS' => '0',
        'KNOWII_NOW' => (string) strtotime('2026-12-20T10:00:00Z'),
        ...$settings,
    ]);
}

test('media: files that a person started are checked once, kept, and never started again (#1930)', function () {
    serverUpdateMedia($this->folders);

    foreach ([1, 2] as $time) {
        $run = serverUpdateMediaRun($this->folders);
        expect($run->getExitCode())->toBe(0, $run->getErrorOutput());
    }

    expect(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' pull '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'rooms:idle'))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, '--project-directory '.$this->folders['stack'].' ', 'exec -T app php artisan app:health --only=rooms'))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/passed.yaml'))->toContain('name: example-media')
        ->and(serverUpdateMode($this->folders['state'].'/passed.yaml'))->toBe('600');
});

test('media: new files are fetched, then start when no room is open, and the application stays as it is (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');

    $run = serverUpdateMediaRun($this->folders);

    $calls = implode("\n", serverUpdateCalls($this->folders));
    $up = serverUpdateCallsWith($this->folders, ' up ');
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($up)->toHaveCount(1)
        ->and($up[0])->toContain('--project-directory '.$this->folders['root'].'/media ', '/media/compose.media.yaml --profile rooms up --detach --wait --wait-timeout 300')
        ->and($up[0])->not->toContain('--remove-orphans')
        ->and(strpos($calls, ' pull --quiet'))->toBeLessThan(strpos($calls, 'php artisan rooms:idle'))
        ->and(strpos($calls, 'php artisan rooms:idle'))->toBeLessThan(strpos($calls, ' up '))
        ->and(strpos($calls, ' up '))->toBeLessThan(strpos($calls, 'app:health --only=rooms'))
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe('livekit h2')
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse();
});

test('media: nothing stops while a room is open, not for new files and not for the age of the logs (#1930)', function (string $wanted, array $settings, string $state = 'running healthy') {
    serverUpdateMedia($this->folders, 'h1', $wanted);
    file_put_contents($this->folders['fake'].'/state-c-livekit', $state."\n");
    serverUpdateState($this->folders, ['passed' => "livekit h1\n"]);
    file_put_contents($this->folders['fake'].'/idle', "3\n");
    file_put_contents($this->folders['fake'].'/created-c-livekit', "2026-12-01T04:00:00Z\n");

    $run = serverUpdateMediaRun($this->folders, $settings);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('a live room is open, so a later run does it')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
})->with([
    'new files' => ['h2', []],
    'new files, and a busy server that fails its health check' => ['h2', [], 'running unhealthy'],
    'old logs' => ['h1', ['KNOWII_RENEW_CONTAINERS' => 'true']],
]);

test('media: old logs renew the containers with the days of the application (#1930)', function () {
    serverUpdateMedia($this->folders);
    serverUpdateState($this->folders, ['passed' => "livekit h1\n"]);
    file_put_contents($this->folders['stack'].'/.env', "LOG_DAILY_DAYS=3\n");
    file_put_contents($this->folders['fake'].'/created-c-livekit', "2026-12-17T04:00:00Z\n");

    $run = serverUpdateMediaRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true']);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('no log line stays longer than 3 days')
        ->and(serverUpdateCallsWith($this->folders, '--profile rooms up ', ' --force-recreate'))->toHaveCount(1);
});

test('media: without an answer about the rooms nothing changes, unless the media server does not work (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    file_put_contents($this->folders['fake'].'/idle', "1\n");

    $run = serverUpdateMediaRun($this->folders);
    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('could not say if a live room is open, so nothing changed')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);

    // Docker does not give the list, then nothing about the container
    file_put_contents($this->folders['fake'].'/ps-fails', '');
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(1)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
    unlink($this->folders['fake'].'/ps-fails');
    unlink($this->folders['fake'].'/state-c-livekit');
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(1)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);

    file_put_contents($this->folders['fake'].'/state-c-livekit', "running unhealthy\n");
    file_put_contents($this->folders['fake'].'/idle-after-start', "0\n");
    $run = serverUpdateMediaRun($this->folders);
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(1);
});

test('media: new files that fail give way to the ones that passed last, and are not tried again (#1930)', function (string $fault) {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateState($this->folders, ['passed' => "livekit h1\n", 'passed.yaml' => "name: example-media\n"]);
    file_put_contents($this->folders['fake'].'/passed-hashes', "livekit h1\n");
    file_put_contents($this->folders['fake'].'/'.$fault, "files\n");

    $run = serverUpdateMediaRun($this->folders);
    $up = serverUpdateCallsWith($this->folders, ' up ');
    expect($run->getExitCode())->toBe(3)
        ->and($up)->toHaveCount(2)
        ->and($up[1])->toContain($this->folders['state'].'/passed.yaml')
        // Before the start, after it, and for the way back. A start gets six tries: the application can start again at the same moment
        ->and(serverUpdateCallsWith($this->folders, 'rooms:idle'))->toHaveCount($fault === 'media-no-answer' ? 8 : 3)
        ->and(serverUpdateCallsWith($this->folders, 'app:health --only=rooms'))->toHaveCount(1)
        ->and(trim((string) file_get_contents($this->folders['state'].'/failed')))->toBe('livekit h2')
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe('livekit h1')
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse();

    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(2)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(2);

    // The age of the logs still counts, with the files that passed last
    $run = serverUpdateMediaRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true', 'KNOWII_NOW' => (string) strtotime('2027-01-04T10:00:00Z')]);
    $up = serverUpdateCallsWith($this->folders, ' up ');
    expect($run->getExitCode())->toBe(2)
        ->and($up)->toHaveCount(3)
        ->and($up[2])->toContain($this->folders['state'].'/passed.yaml', '--force-recreate');

    // A person starts the files that failed, and they work now
    unlink($this->folders['fake'].'/'.$fault);
    file_put_contents($this->folders['fake'].'/hash-c-livekit', "h2\n");
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(0)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(3)
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse()
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe('livekit h2');
})->with(['media-up-fails', 'media-no-answer']);

test('media: a problem outside the new files is a warning, and it ends without a person (#1930)', function (array $faults, string $text, array $settings) {
    serverUpdateMedia($this->folders, 'h1', $settings === [] ? 'h2' : 'h1');
    serverUpdateState($this->folders, ['passed' => "livekit h1\n", 'passed.yaml' => "name: example-media\nservices: {}\n"]);
    foreach ($faults as $name => $content) {
        file_put_contents($this->folders['fake'].'/'.$name, $content."\n");
    }

    // As long as the problem lasts, each run says so, and what runs stays
    foreach ([1, 2, 3] as $time) {
        $run = serverUpdateMediaRun($this->folders, $time === 1 ? $settings : []);
        expect($run->getExitCode())->toBe(1)
            ->and($run->getErrorOutput())->toContain('warning: ')->toContain($text)->toContain('The next run checks again')
            ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse()
            ->and(file_exists($this->folders['state'].'/blocked'))->toBeFalse()
            ->and(file_exists($this->folders['state'].'/passed'))->toBeFalse()
            ->and(trim((string) file_get_contents($this->folders['fake'].'/hash-c-livekit')))->toBe($settings === [] ? 'h2' : 'h1');
    }
    expect(serverUpdateCallsWith($this->folders, ' up ', '/passed.yaml'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' --force-recreate'))->toHaveCount($settings === [] ? 0 : 1);

    foreach (array_keys($faults) as $name) {
        unlink($this->folders['fake'].'/'.$name);
    }
    $run = serverUpdateMediaRun($this->folders);
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('they passed every check')
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe($settings === [] ? 'livekit h2' : 'livekit h1')
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse();
    $calls = count(serverUpdateCallsWith($this->folders, ' exec '));
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(0)
        ->and(serverUpdateCallsWith($this->folders, ' exec '))->toHaveCount($calls);
})->with([
    'a certificate that ended' => [['media-problem' => 'ROOMS_URL does not lead to the media server: the certificate of the name is not valid.'], 'a problem elsewhere, and people may not come in: ROOMS_URL does not lead to the media server: the certificate', []],
    'a check without a word' => [['media-problem' => ''], 'app:health --only=rooms gave no answer', []],
    'the application is away for more than a minute' => [['idle-after-start' => '1'], 'the application does not answer or cannot check the media server', []],
    'the application is away, and with it the network' => [['idle-after-start' => '1', 'media-up-fails' => 'files'], 'did not become healthy, and the application does not answer', []],
])->with([
    'new files' => [[]],
    'the renewal for the logs' => [['KNOWII_NOW' => (string) strtotime('2027-01-04T10:00:00Z')]],
]);

test('media: new files that fail their health check while a room is open give way when the room ends (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateState($this->folders, ['passed' => "livekit h1\n", 'passed.yaml' => "name: example-media\n"]);
    file_put_contents($this->folders['fake'].'/passed-hashes', "livekit h1\n");
    file_put_contents($this->folders['fake'].'/media-up-fails', "files\n");
    file_put_contents($this->folders['fake'].'/idle-after-start', "3\n");

    foreach ([1, 2] as $time) {
        $run = serverUpdateMediaRun($this->folders);
        expect($run->getExitCode())->toBe(1)
            ->and($run->getErrorOutput())->toContain('did not become healthy, but a live room is open. The next run checks again')
            ->and(serverUpdateCallsWith($this->folders, ' up ', '/passed.yaml'))->toBe([])
            ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse();
    }

    file_put_contents($this->folders['fake'].'/idle-after-start', "0\n");
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(3)
        ->and(serverUpdateCallsWith($this->folders, ' up ', '/passed.yaml'))->toHaveCount(1);
});

test('media: a way back that did not come to its end goes on, and never while a room is open (#1930)', function () {
    serverUpdateMedia($this->folders, 'h2', 'h2');
    serverUpdateState($this->folders, ['deploying' => "livekit h2\n", 'failed' => "livekit h2\n", 'passed.yaml' => "name: example-media\n"]);
    file_put_contents($this->folders['fake'].'/passed-hashes', "livekit h1\n");
    file_put_contents($this->folders['fake'].'/idle', "3\n");

    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(2)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);

    file_put_contents($this->folders['fake'].'/idle', "0\n");
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(2)
        ->and(serverUpdateCallsWith($this->folders, ' up ', '/passed.yaml'))->toHaveCount(1)
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe('livekit h1')
        ->and(trim((string) file_get_contents($this->folders['state'].'/failed')))->toBe('livekit h2');
});

test('media: a way back during which the application goes away is started and checked again (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateState($this->folders, ['passed' => "livekit h1\n", 'passed.yaml' => "name: example-media\n"]);
    file_put_contents($this->folders['fake'].'/passed-hashes', "livekit h1\n");
    file_put_contents($this->folders['fake'].'/media-no-answer', "files\n");
    file_put_contents($this->folders['fake'].'/idle-after-start', "1\n");

    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(3)
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeTrue();

    unlink($this->folders['fake'].'/idle-after-start');
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(2)
        ->and(serverUpdateCallsWith($this->folders, ' up ', '/passed.yaml'))->toHaveCount(2)
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse()
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe('livekit h1');
});

test('media: files with a problem elsewhere are the way back of the next ones (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateState($this->folders, ['passed' => "livekit h1\n", 'passed.yaml' => "name: example-media\n"]);
    file_put_contents($this->folders['fake'].'/media-problem', "the certificate of the name is not valid.\n");

    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(1)
        ->and(file_get_contents($this->folders['state'].'/passed.yaml'))->toBe("name: example-media\nservices: {}\n");
});

test('media: when the way back does not answer the application either, the application is the cause (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateState($this->folders, ['passed' => "livekit h1\n", 'passed.yaml' => "name: example-media\n"]);
    file_put_contents($this->folders['fake'].'/passed-hashes', "livekit h1\n");
    file_put_contents($this->folders['fake'].'/media-no-answer', "files\npassed\n");

    $run = serverUpdateMediaRun($this->folders);
    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('look at the settings of the application')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(2);

    // Nothing starts again until the application can say that no room is open
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(1)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(2);

    unlink($this->folders['fake'].'/media-no-answer');
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(0)
        ->and(trim((string) file_get_contents($this->folders['state'].'/passed')))->toBe('livekit h2');
});

test('media: files that worked before stay when their media server does not answer (#1930)', function (array $state) {
    serverUpdateMedia($this->folders);
    serverUpdateState($this->folders, $state);
    file_put_contents($this->folders['fake'].'/idle', "4\n");

    $run = serverUpdateMediaRun($this->folders);
    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('so they stay')
        ->and(glob($this->folders['state'].'/{failed,blocked}', GLOB_BRACE))->toBe([]);

    file_put_contents($this->folders['fake'].'/idle', "0\n");
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(0);
})->with([
    'a person started them' => [[]],
    'they passed, and a renewal stopped before its end' => [['deploying' => "livekit h1\n", 'passed.yaml' => "name: example-media\nservices: {}\n"]],
]);

test('media: when nothing starts, the next runs wait for a person (#1930)', function (array $state, string $faults) {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateState($this->folders, $state);
    file_put_contents($this->folders['fake'].'/media-up-fails', $faults);

    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(4)
        ->and(file_exists($this->folders['state'].'/blocked'))->toBeTrue();
    $calls = count(serverUpdateCalls($this->folders));
    expect(serverUpdateMediaRun($this->folders)->getExitCode())->toBe(4)
        ->and(serverUpdateCalls($this->folders))->toHaveCount($calls);
})->with([
    'the files that passed last fail too' => [['passed.yaml' => "name: example-media\n"], "files\npassed\n"],
    'no files passed before' => [[], "files\n"],
]);

test('media: a run that stopped before its end is done again, with its check (#1930)', function () {
    serverUpdateMedia($this->folders, 'h2', 'h2');
    serverUpdateState($this->folders, ['deploying' => "livekit h2\n"]);

    $run = serverUpdateMediaRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(1)
        ->and(file_exists($this->folders['state'].'/deploying'))->toBeFalse();
});

test('media: a wrong project or a wrong setting changes nothing (#1930)', function (Closure $change, array $settings, string $text) {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    $change($this->folders);

    $run = serverUpdateMediaRun($this->folders, array_map(fn (string $value): string => str_replace('MEDIA', $this->folders['root'].'/media', $value), $settings));

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain($text)
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
})->with([
    'the name of the application' => [fn (array $folders) => file_put_contents($folders['fake'].'/media-config', "name: example\n"), [], 'the media services need a project of their own'],
    'files that Compose refuses' => [fn (array $folders) => unlink($folders['fake'].'/media-config'), [], 'cannot be read'],
    'never started' => [fn (array $folders) => unlink($folders['fake'].'/containers'), [], 'start it by hand first'],
    'no profile' => [fn () => null, ['KNOWII_COMPOSE_PROFILES' => ''], 'KNOWII_COMPOSE_PROFILES must be'],
    'no folder of the application' => [fn () => null, ['KNOWII_APP_DIR' => ''], 'KNOWII_APP_DIR must be'],
    'one folder for both' => [fn () => null, ['KNOWII_APP_DIR' => 'MEDIA'], 'KNOWII_APP_DIR must be'],
    'no file of the application' => [fn () => null, ['KNOWII_APP_COMPOSE_FILE' => 'other.yaml'], 'must be names of files in KNOWII_APP_DIR: other.yaml'],
    'another kind' => [fn () => null, ['KNOWII_KIND' => 'video'], 'KNOWII_KIND must be application or media: video'],
    'the registry is down' => [fn (array $folders) => touch($folders['fake'].'/registry-down'), [], 'the pull failed: the next run tries again'],
]);

test('media: the example of the settings is complete but for the two folders (#1930)', function () {
    $example = (string) file_get_contents(dirname(__DIR__, 2).'/deploy/server/knowii-update-media.env.example');
    preg_match_all('/^([A-Z_]+)=(.*)$/m', $example, $lines);
    $settings = array_combine($lines[1], $lines[2]);
    serverUpdateMedia($this->folders);

    $run = serverUpdateMediaRun($this->folders, [...$settings, 'KNOWII_DIR' => $this->folders['root'].'/media', 'KNOWII_APP_DIR' => $this->folders['stack']]);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        // One of the two needs the other for its check, so they do not start again in the same hour
        ->and($settings['KNOWII_RENEW_HOUR'])->toBe('05')
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/deploy/server/knowii-update.env.example'))->toContain("\nKNOWII_RENEW_HOUR=04\n")
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/deploy/server/knowii-update.sh'))->toContain('default_hour=04')->toContain('default_hour=05')
        ->and(array_keys($settings, '', true))->toBe(['KNOWII_DIR', 'KNOWII_APP_DIR', 'KNOWII_COMPOSE_OVERRIDE_FILE', 'KNOWII_APP_COMPOSE_OVERRIDE_FILE']);
});

test('an update of the application never names the media project beside it (#1930)', function () {
    serverUpdateMedia($this->folders, 'h1', 'h2');
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, '/media'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, '--profile'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'livekit'))->toBe([]);
});

// --- What the script needs from the repository -------------------------------------------------------------------------

test('the published image carries the labels of the metadata action, with the commit that the script reads (#1172)', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/image.yml');

    // docker/metadata-action writes org.opencontainers.image.revision, the full commit
    expect($workflow)->toContain('uses: docker/metadata-action@')
        ->and($workflow)->toContain('labels: ${{ steps.meta.outputs.labels }}');
});

// --- The files hold nothing of one server ------------------------------------------------------------------------------

test('the server files and the runbook hold no address, folder or name of one server (#1172)', function () {
    $root = dirname(__DIR__, 2);
    $files = [...(glob($root.'/deploy/server/*') ?: []), $root.'/documentation/runbooks/deploy-and-roll-back-acceptance.md'];
    $patterns = [
        // The loopback address of the published ports is the same on every server
        'an IPv4 address' => '/\b(?!127\.0\.0\.1\b)\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/',
        'an IPv6 address' => '/\b[0-9a-f]{1,4}(:[0-9a-f]{0,4}){3,7}\b/i',
        'a folder of one server' => '#/(srv|home|root)/#',
        'a host of one instance' => '/knowii\.net/i',
        'a name of the hosted instance' => '/staging|develo\s*passion/i',
    ];

    expect(count($files))->toBeGreaterThanOrEqual(6);
    foreach ($files as $file) {
        $text = (string) file_get_contents($file);
        foreach ($patterns as $name => $pattern) {
            expect(preg_match($pattern, $text))->toBe(0, basename($file).' holds '.$name);
        }
    }
});
