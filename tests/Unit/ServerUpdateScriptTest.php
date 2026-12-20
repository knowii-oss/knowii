<?php

use Symfony\Component\Process\Process;

/*
 * The script that fetches a new image on a server (deploy/server/knowii-update.sh, #1172, ADR 0046). Each test runs
 * the real script with bash, with a fake docker and a fake curl first on the PATH (tests/Fixtures/server-update): they
 * answer from the files that the test writes, and they write every call to a file. No network, no Docker. The tests of
 * the copy of the Compose file need jq, like the script (CI has it).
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

function serverUpdateHasJq(): bool
{
    return (new Process(['sh', '-c', 'command -v jq']))->run() === 0;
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
 * Runs the script with the fakes first on the PATH. The settings default to a plain run: the Compose file of the
 * server stays, no legal texts, no renewal of the containers.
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
        'KNOWII_SYNC_COMPOSE_FILE' => 'false',
        'KNOWII_LEGAL_DIR' => '',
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

/**
 * A Compose file as JSON (JSON is YAML; the fake docker renders it as it is), with the given extra keys of the app
 * service and the given top-level volumes
 *
 * @param  array<string, string|bool|list<string|array<string, string>>>  $app
 * @param  array<string, array<string, string|array<string, string>>>  $volumes
 */
function serverUpdateComposeJson(array $app = [], array $volumes = []): string
{
    $compose = ['name' => 'example', 'services' => ['app' => ['image' => 'example', ...$app]]];
    if ($volumes !== []) {
        $compose['volumes'] = $volumes;
    }

    return json_encode($compose, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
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

test('a Compose file of the commit that differs: one line asks to update it, and the file of the server stays (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', SERVER_UPDATE_NEW_COMPOSE);

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('the Compose file of the commit '.serverUpdateRevision('b').' differs from '.$this->folders['stack'].'/compose.production.yaml: this server keeps its file. Update it by hand')
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(serverUpdateCallsWith($this->folders, ' config '))->toBe([]);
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

test('a run that stopped before its end: the next run puts the files and the image of before back (#1172)', function () {
    // The stopped run had started the new image b
    serverUpdateImages($this->folders, 'b', 'b');
    serverUpdateTar($this->folders['root'], $this->folders['root'].'/legal.previous.tar', ['policy.md' => "# Old\n"]);
    serverUpdateState($this->folders, [
        'deploying' => implode("\n", [
            'target='.serverUpdateImage('b'),
            'previous='.serverUpdateImage('a'),
            'compose='.$this->folders['state'].'/compose.previous.yaml',
            'legal='.$this->folders['state'].'/legal.previous.tar',
        ])."\n",
        'compose.previous.yaml' => SERVER_UPDATE_OLD_COMPOSE,
        'legal.previous.tar' => (string) file_get_contents($this->folders['root'].'/legal.previous.tar'),
        'deployed' => serverUpdateImage('a')."\n",
    ]);
    file_put_contents($this->folders['stack'].'/compose.production.yaml', SERVER_UPDATE_NEW_COMPOSE);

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
    serverUpdateState($this->folders, ['deploying' => "target=somewhere\nprevious=".serverUpdateImage('a')."\ncompose=/etc/passwd\n"]);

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

// --- The copy of the Compose file (KNOWII_SYNC_COMPOSE_FILE=true) ------------------------------------------------------

test('with the copy on, the Compose file of the commit is checked, installed, and put back at a roll back (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    $installed = serverUpdateComposeJson(['cap_add' => ['NET_BIND_SERVICE']]);
    $new = serverUpdateComposeJson([
        'cap_add' => ['NET_BIND_SERVICE'],
        'volumes' => [['type' => 'bind', 'source' => $this->folders['stack'].'/data', 'target' => '/data']],
    ]);
    file_put_contents($this->folders['stack'].'/compose.production.yaml', $installed);
    serverUpdateCommit($this->folders, 'b', $new);
    file_put_contents($this->folders['fake'].'/health-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true']);

    expect($run->getExitCode())->toBe(3, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('b'), '/.knowii-update-next.yaml config --quiet'))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, '/.knowii-update-next.yaml config --format json'))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, '/compose.production.yaml config --format json'))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/compose.previous.yaml'))->toBe($installed)
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe($installed)
        ->and(file_exists($this->folders['stack'].'/.knowii-update-next.yaml'))->toBeFalse();
})->skip(! serverUpdateHasJq(), 'jq is not installed');

test('with the copy on, a Compose file of the commit that is valid and gives no more rights is installed, readable (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    file_put_contents($this->folders['stack'].'/compose.production.yaml', serverUpdateComposeJson());
    file_put_contents($this->folders['stack'].'/compose.override.yaml', "services: {}\n");
    serverUpdateCommit($this->folders, 'b', serverUpdateComposeJson(['environment' => ['A' => 'b']]));

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true', 'KNOWII_COMPOSE_OVERRIDE_FILE' => 'compose.override.yaml']);

    $stack = $this->folders['stack'];
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(file_get_contents($stack.'/compose.production.yaml'))->toBe(serverUpdateComposeJson(['environment' => ['A' => 'b']]))
        ->and(serverUpdateMode($stack.'/compose.production.yaml'))->toBe('644')
        ->and(serverUpdateCallsWith($this->folders, "-f {$stack}/.knowii-update-next.yaml -f {$stack}/compose.override.yaml config --quiet"))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, "-f {$stack}/compose.production.yaml -f {$stack}/compose.override.yaml up "))->toHaveCount(1)
        ->and(file_get_contents($stack.'/compose.override.yaml'))->toBe("services: {}\n");
})->skip(! serverUpdateHasJq(), 'jq is not installed');

test('with the copy on, a Compose file that is not valid is refused before anything stops (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', "INVALID\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true']);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('refused '.serverUpdateImage('b').': the Compose file of the commit '.serverUpdateRevision('b').' is not valid')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_exists($this->folders['stack'].'/.knowii-update-next.yaml'))->toBeFalse();
})->skip(! serverUpdateHasJq(), 'jq is not installed');

test('with the copy on, a Compose file that gives a container more than the installed one is refused (#1172)', function (array $app, array $volumes, string $right) {
    serverUpdateImages($this->folders, 'a', 'b');
    $installed = serverUpdateComposeJson();
    file_put_contents($this->folders['stack'].'/compose.production.yaml', $installed);
    serverUpdateCommit($this->folders, 'b', str_replace('<stack>', $this->folders['stack'], serverUpdateComposeJson($app, $volumes)));

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true']);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('gives a container more than the installed one: '.str_replace('<stack>', $this->folders['stack'], $right))
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' run '))->toBe([])
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe($installed)
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
})->with([
    'privileged' => [['privileged' => true], [], 'service app: privileged'],
    'the network of the host' => [['network_mode' => 'host'], [], 'service app: network_mode host'],
    'the processes of the host' => [['pid' => 'host'], [], 'service app: pid host'],
    'the IPC of the host' => [['ipc' => 'host'], [], 'service app: ipc host'],
    'the users of the host' => [['userns_mode' => 'host'], [], 'service app: userns_mode host'],
    'an added capability' => [['cap_add' => ['SYS_ADMIN']], [], 'service app: cap_add SYS_ADMIN'],
    'a device' => [['devices' => [['source' => '/dev/sda', 'target' => '/dev/sda', 'permissions' => 'rwm']]], [], 'service app: device /dev/sda'],
    'a device as text' => [['devices' => ['/dev/fuse:/dev/fuse']], [], 'service app: device /dev/fuse'],
    'a security option' => [['security_opt' => ['seccomp:unconfined']], [], 'service app: security_opt seccomp:unconfined'],
    'a bind mount outside the folder' => [['volumes' => [['type' => 'bind', 'source' => '/etc', 'target' => '/host-etc']]], [], 'service app: a bind mount of /etc'],
    'a bind mount next to the folder' => [['volumes' => [['type' => 'bind', 'source' => '<stack>-other', 'target' => '/x']]], [], 'service app: a bind mount of <stack>-other'],
    'the Docker socket' => [['volumes' => [['type' => 'bind', 'source' => '/var/run/docker.sock', 'target' => '/var/run/docker.sock']]], [], 'service app: the Docker socket /var/run/docker.sock'],
    'a volume with driver options' => [[], ['data' => ['driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '/']]], 'volume data: a driver or driver options'],
])->skip(! serverUpdateHasJq(), 'jq is not installed');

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
