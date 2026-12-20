<?php

use Symfony\Component\Process\Process;

/*
 * The script that fetches a new image on a server (deploy/server/knowii-update.sh, #1172, ADR 0046). Each test runs
 * the real script with bash, with a fake docker and a fake curl first on the PATH (tests/Fixtures/server-update): they
 * answer from the files that the test writes, and they write every call to a file. No network, no Docker.
 */

const SERVER_UPDATE_REPOSITORY = 'ghcr.io/example/knowii';
const SERVER_UPDATE_SOURCE = 'https://github.com/example/knowii';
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
 * A temporary folder with the fakes, the folder of the stack and the state folder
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
 * The labels of the image $image and the archive of its commit, with a Compose file and the folder of the legal texts
 *
 * @param  array{root: string, fake: string, stack: string, state: string}  $folders
 */
function serverUpdateCommit(array $folders, string $image, string $compose = SERVER_UPDATE_NEW_COMPOSE, bool $withLegalTexts = true): void
{
    $digest = serverUpdateDigest($image);
    $revision = serverUpdateRevision($image);
    file_put_contents($folders['fake']."/labels/{$digest}.revision", $revision."\n");
    file_put_contents($folders['fake']."/labels/{$digest}.source", SERVER_UPDATE_SOURCE."\n");

    $top = $folders['root']."/source/knowii-{$revision}";
    mkdir($top, 0777, true);
    file_put_contents($top.'/compose.production.yaml', $compose);
    if ($withLegalTexts) {
        mkdir($top.'/'.SERVER_UPDATE_LEGAL_DIR, 0777, true);
        file_put_contents($top.'/'.SERVER_UPDATE_LEGAL_DIR.'/policy.md', "# Policy\n");
        file_put_contents($top.'/'.SERVER_UPDATE_LEGAL_DIR.'/subprocessors.json', "[]\n");
    }
    (new Process(['tar', '-c', '-z', '-f', $folders['fake'].'/archive.tar.gz', '-C', $folders['root'].'/source', "knowii-{$revision}"]))->mustRun();
}

/**
 * Runs the script with the fakes first on the PATH. The settings default to a plain run: no copy of the Compose file,
 * no legal texts, no renewal of the containers.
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
        'KNOWII_SYNC_COMPOSE_FILE' => 'false',
        'KNOWII_LEGAL_DIR' => '',
        'KNOWII_WAIT_TIMEOUT' => '300',
        'KNOWII_RENEW_CONTAINERS' => 'false',
        'KNOWII_LOG_DAYS' => '14',
        'KNOWII_RENEW_HOUR' => '04',
        'KNOWII_NOW' => '',
        ...$settings,
    ]);
    $process->setTimeout(60);
    $process->run();

    return $process;
}

/**
 * The calls of the fakes, one line each: "KNOWII_IMAGE=<value> docker <arguments>" or "curl <address>"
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

function serverUpdateRemove(string $folder): void
{
    (new Process(['rm', '-rf', '--', $folder]))->run();
}

beforeEach(function () {
    $this->folders = serverUpdateFolders();
});

afterEach(function () {
    serverUpdateRemove($this->folders['root']);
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
        ->and(substr(sprintf('%o', fileperms($this->folders['state'])), -4))->toBe('0700')
        ->and(substr(sprintf('%o', fileperms($this->folders['state'].'/deployed')), -4))->toBe('0600');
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

test('a new digest: the image, the Compose file and the legal texts of the same commit start, then the deep check, then the old images go (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    serverUpdateTar($this->folders['root'], $this->folders['fake'].'/legal-volume.tar', ['policy.md' => "# Old\n"]);
    file_put_contents($this->folders['fake'].'/image-ls', implode("\n", [
        'image-'.serverUpdateDigest('b').' '.SERVER_UPDATE_REPOSITORY.' <none> '.serverUpdateDigest('b'),
        'image-'.serverUpdateDigest('a').' '.SERVER_UPDATE_REPOSITORY.' <none> '.serverUpdateDigest('a'),
        'image-'.serverUpdateDigest('c').' '.SERVER_UPDATE_REPOSITORY.' main <none>',
        'image-'.serverUpdateDigest('d').' '.SERVER_UPDATE_REPOSITORY.' <none> '.serverUpdateDigest('d'),
        'image-'.serverUpdateDigest('e').' other.example/service latest <none>',
    ])."\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true', 'KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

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
        // The order: pull, download, check of the Compose file, copy of the texts of before, copy of the new texts, start, deep check
        ->and($position(' pull --quiet '.serverUpdateImage('b')))->toBeGreaterThan(-1)
        ->and($position('curl '.SERVER_UPDATE_SOURCE.'/archive/'.serverUpdateRevision('b').'.tar.gz'))->toBeGreaterThan($position(' pull --quiet '.serverUpdateImage('b')))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), 'config --quiet'))->toBeGreaterThan($position('curl '))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('a'), ' run ', 'tar -c '))->toBeGreaterThan($position('config --quiet'))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), ' run ', 'tar -x '))->toBeGreaterThan($position(' run ', 'tar -c '))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), ' up --detach --remove-orphans --wait --wait-timeout 300'))->toBeGreaterThan($position(' run ', 'tar -x '))
        ->and($position('KNOWII_IMAGE='.serverUpdateImage('b'), 'exec -T app php artisan app:health'))->toBeGreaterThan($position(' up '))
        // The Compose file of the commit, readable; the one of before is kept for a roll back, and the candidate is gone
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_NEW_COMPOSE)
        ->and(substr(sprintf('%o', fileperms($this->folders['stack'].'/compose.production.yaml')), -4))->toBe('0644')
        ->and(file_get_contents($this->folders['state'].'/compose.previous.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_exists($this->folders['stack'].'/.knowii-update-next.yaml'))->toBeFalse()
        ->and(file_get_contents($this->folders['stack'].'/.env'))->toBe("COMPOSE_PROJECT_NAME=example\n")
        // The legal texts of the commit went into the volume
        ->and(serverUpdateTarNames($this->folders['fake'].'/legal-copied.tar'))->toEqualCanonicalizing(['./policy.md', './subprocessors.json'])
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('b')."\n")
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse()
        // Only the old images of the repository go; the one that runs and the one before stay
        ->and(serverUpdateCallsWith($this->folders, ' image rm '))->toBe([
            'KNOWII_IMAGE= docker image rm '.SERVER_UPDATE_REPOSITORY.':main',
            'KNOWII_IMAGE= docker image rm '.SERVER_UPDATE_REPOSITORY.'@'.serverUpdateDigest('d'),
        ]);
});

test('without the buildx plugin, a pull of the followed tag gives the digest (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    touch($this->folders['fake'].'/no-buildx');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, 'imagetools'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' pull --quiet '.SERVER_UPDATE_REPOSITORY.':main'))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('b'), ' up '))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('b')."\n");
});

test('without the buildx plugin and the same digest, nothing starts (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    touch($this->folders['fake'].'/no-buildx');

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('the override file of the server is passed after the Compose file, and never written (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    file_put_contents($this->folders['stack'].'/compose.override.yaml', "services: {}\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true', 'KNOWII_COMPOSE_OVERRIDE_FILE' => 'compose.override.yaml']);

    $stack = $this->folders['stack'];
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(serverUpdateCallsWith($this->folders, "-f {$stack}/.knowii-update-next.yaml -f {$stack}/compose.override.yaml config --quiet"))->toHaveCount(1)
        ->and(serverUpdateCallsWith($this->folders, "-f {$stack}/compose.production.yaml -f {$stack}/compose.override.yaml up "))->toHaveCount(1)
        ->and(file_get_contents($stack.'/compose.override.yaml'))->toBe("services: {}\n");
});

// --- A failed check ----------------------------------------------------------------------------------------------------

test('a failed deep check: the Compose file, the legal texts and the image of before come back, and the digest is recorded (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    serverUpdateTar($this->folders['root'], $this->folders['fake'].'/legal-volume.tar', ['policy.md' => "# Old\n", 'imprint.md' => "# Old\n"]);
    file_put_contents($this->folders['fake'].'/health-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true', 'KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('the new image failed at php artisan app:health')
        ->and($run->getErrorOutput())->toContain('rolled back: '.serverUpdateImage('a').' runs again')
        ->and($run->getErrorOutput())->toContain('delete '.$this->folders['state'].'/failed')
        ->and(array_map(static fn (string $call): string => strtok($call, ' '), serverUpdateCallsWith($this->folders, ' up ')))
        ->toBe(['KNOWII_IMAGE='.serverUpdateImage('b'), 'KNOWII_IMAGE='.serverUpdateImage('a')])
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), 'app:health'))->toHaveCount(1)
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        // The texts of before, exactly, with the image of before
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), ' run ', '-delete'))->toHaveCount(1)
        ->and(file_get_contents($this->folders['fake'].'/legal-restored.tar'))->toBe(file_get_contents($this->folders['fake'].'/legal-volume.tar'))
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n")
        ->and(file_exists($this->folders['state'].'/deployed'))->toBeFalse()
        ->and(serverUpdateCallsWith($this->folders, ' image rm '))->toBe([]);
});

test('a service that does not become healthy: the image of before comes back (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    file_put_contents($this->folders['fake'].'/up-fails', serverUpdateImage('b')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(3)
        ->and($run->getErrorOutput())->toContain('the new image failed at the start')
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), ' up '))->toHaveCount(1)
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
});

test('the next runs skip the digest that failed, name it and say how to clear the record (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    mkdir($this->folders['state']);
    file_put_contents($this->folders['state'].'/failed', serverUpdateDigest('b')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('skipped '.serverUpdateImage('b').': this image failed before, and '.serverUpdateImage('a').' runs')
        ->and($run->getErrorOutput())->toContain('To try it again, delete '.$this->folders['state'].'/failed')
        ->and(serverUpdateCallsWith($this->folders, ' pull '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([]);
});

test('a newer digest after one that failed is tried, and its success clears the record (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'c');
    mkdir($this->folders['state']);
    file_put_contents($this->folders['state'].'/failed', serverUpdateDigest('b')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse()
        ->and(file_get_contents($this->folders['state'].'/deployed'))->toBe(serverUpdateImage('c')."\n");
});

test('a roll back that fails too ends with exit code 4 and points to the runbook (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    file_put_contents($this->folders['fake'].'/health-fails', serverUpdateImage('b')."\n".serverUpdateImage('a')."\n");

    $run = serverUpdateRun($this->folders);

    expect($run->getExitCode())->toBe(4)
        ->and($run->getErrorOutput())->toContain('the roll back failed at php artisan app:health')
        ->and($run->getErrorOutput())->toContain('documentation/runbooks/deploy-and-roll-back-acceptance.md')
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
});

// --- Refused before anything stops -------------------------------------------------------------------------------------

test('a Compose file of the commit that is not valid: refused before anything stops, the file of the server stays (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b', "INVALID\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true', 'KNOWII_LEGAL_DIR' => SERVER_UPDATE_LEGAL_DIR]);

    expect($run->getExitCode())->toBe(2)
        ->and($run->getErrorOutput())->toContain('refused '.serverUpdateImage('b').': the Compose file of the commit '.serverUpdateRevision('b').' is not valid')
        ->and($run->getErrorOutput())->toContain('delete '.$this->folders['state'].'/failed')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, ' run '))->toBe([])
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_exists($this->folders['stack'].'/.knowii-update-next.yaml'))->toBeFalse()
        ->and(file_get_contents($this->folders['state'].'/failed'))->toBe(serverUpdateDigest('b')."\n");
});

test('an image without the commit label is refused when files of the commit are needed (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true']);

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

test('a failed download or pull changes nothing and records nothing: the next run tries again (#1172)', function (string $fault) {
    serverUpdateImages($this->folders, 'a', 'b');
    serverUpdateCommit($this->folders, 'b');
    if ($fault === 'download') {
        touch($this->folders['fake'].'/download-fails');
    } else {
        file_put_contents($this->folders['fake'].'/pull-fails', serverUpdateImage('b')."\n");
    }

    $run = serverUpdateRun($this->folders, ['KNOWII_SYNC_COMPOSE_FILE' => 'true']);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('the next run tries again')
        ->and(serverUpdateCallsWith($this->folders, ' up '))->toBe([])
        ->and(file_get_contents($this->folders['stack'].'/compose.production.yaml'))->toBe(SERVER_UPDATE_OLD_COMPOSE)
        ->and(file_exists($this->folders['state'].'/failed'))->toBeFalse();
})->with(['download', 'pull']);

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

// --- Settings and the lock ---------------------------------------------------------------------------------------------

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
    'a legal folder outside the repository' => [['KNOWII_LEGAL_DIR' => 'deploy/../../etc'], 'KNOWII_LEGAL_DIR must be a folder of the repository'],
    'an absolute legal folder' => [['KNOWII_LEGAL_DIR' => '/etc'], 'KNOWII_LEGAL_DIR must be a folder of the repository'],
    'a switch that is not true or false' => [['KNOWII_RENEW_CONTAINERS' => 'yes'], 'KNOWII_RENEW_CONTAINERS must be true or false'],
    'one day of logs' => [['KNOWII_LOG_DAYS' => '1'], 'KNOWII_LOG_DAYS must be a number of days, 2 or more'],
    'an hour with one digit' => [['KNOWII_RENEW_HOUR' => '4'], 'KNOWII_RENEW_HOUR must be an hour with two digits'],
    'no state folder' => [['KNOWII_STATE_DIR' => ''], 'KNOWII_STATE_DIR must be an absolute path'],
]);

test('one run at a time: a second run while the lock is held does nothing (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'b');
    mkdir($this->folders['state']);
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

test('at the renewal hour, containers older than 13 days are recreated with the same image, and the volumes stay (#1172)', function () {
    serverUpdateImages($this->folders, 'a', 'a');
    file_put_contents($this->folders['fake'].'/containers', "c-app\nc-postgres\n");
    file_put_contents($this->folders['fake'].'/created-c-app', "2026-12-19T10:00:00.123456789Z\n");
    file_put_contents($this->folders['fake'].'/created-c-postgres', "2026-12-06T04:05:00.5Z\n");

    $run = serverUpdateRun($this->folders, ['KNOWII_RENEW_CONTAINERS' => 'true', 'KNOWII_NOW' => (string) strtotime('2026-12-20T04:10:00Z')]);

    $up = serverUpdateCallsWith($this->folders, ' up ');
    expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
        ->and($run->getOutput())->toContain('The application stops for some seconds')
        ->and($up)->toHaveCount(1)
        ->and($up[0])->toStartWith('KNOWII_IMAGE='.serverUpdateImage('a').' ')
        ->and($up[0])->toContain('up --detach --force-recreate --wait')
        ->and($up[0])->not->toContain('-v')
        ->and(serverUpdateCallsWith($this->folders, ' down'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'volume'))->toBe([])
        ->and(serverUpdateCallsWith($this->folders, 'KNOWII_IMAGE='.serverUpdateImage('a'), 'app:health'))->toHaveCount(1);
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
    'another hour' => ['2026-12-01T04:00:00Z', '2026-12-20T05:10:00Z', 'true'],
    'the setting is off' => ['2026-12-01T04:00:00Z', '2026-12-20T04:10:00Z', 'false'],
]);

// --- What the script needs from the repository -------------------------------------------------------------------------

test('the published image carries the labels of the metadata action, with the commit that the script reads (#1172)', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/image.yml');

    // docker/metadata-action writes org.opencontainers.image.revision (the commit) and org.opencontainers.image.source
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
