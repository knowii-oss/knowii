<?php

use App\Constants;
use App\Enums\KnowiiNotificationKind;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Notification;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\BackupsCheck;
use App\Support\Retention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
 * The backup of a server (deploy/server/knowii-backup.sh, #1182, ADR 0030). Each test runs the real script with bash, with a fake docker and
 * a fake curl first on the PATH (tests/Fixtures/server-backup). The runs with a real database, restic and a storage are in the pull request.
 */

const BACKUP_PASSWORD = 'the-password-of-the-repository-1';
const BACKUP_KEY = 'the-secret-key-of-the-storage';

/** What Compose says about the project of a test */
const BACKUP_CONFIG = <<<'YAML'
name: site-restore-test
services:
  app:
    volumes:
      - type: volume
        source: storage
        target: /app/storage/app
      - type: bind
        source: /srv/other
        target: /app/other
        read_only: true
        bind: {}
volumes:
  storage:
    name: site-restore-test_storage

YAML;

/**
 * The folders of a test: the fakes, an instance, its settings and the state
 *
 * @param  array<string, string>  $settings
 */
function backupServer(string $env = '', array $settings = []): string
{
    $root = sys_get_temp_dir().'/knowii-backup-test-'.bin2hex(random_bytes(6));
    foreach (['bin', 'fake', 'site', 'etc'] as $folder) {
        mkdir("{$root}/{$folder}", 0700, true);
    }
    foreach (['docker', 'curl'] as $fake) {
        copy(dirname(__DIR__).'/Fixtures/server-backup/'.$fake, "{$root}/bin/{$fake}");
        chmod("{$root}/bin/{$fake}", 0755);
    }
    file_put_contents("{$root}/site/.env", "COMPOSE_PROJECT_NAME=example\nAPP_KEY=base64:one\n{$env}\n");
    copy("{$root}/site/.env", "{$root}/fake/snapshot.env");
    file_put_contents("{$root}/site/compose.production.yaml", "services: {}\n");
    file_put_contents("{$root}/fake/snapshot.yaml", "services: {}\n");
    file_put_contents("{$root}/fake/volumes", "example_storage\nexample_places\n");
    file_put_contents("{$root}/fake/password", BACKUP_PASSWORD);
    file_put_contents("{$root}/fake/newest", now()->toIso8601ZuluString());
    file_put_contents("{$root}/fake/rows-after", "posts|3\nusers|2\n");
    file_put_contents("{$root}/fake/free-kb", '900000000');
    file_put_contents("{$root}/fake/config", BACKUP_CONFIG);
    $settings += ['KNOWII_DIR' => "{$root}/site", 'RESTIC_REPOSITORY' => 's3:https://storage.example/bucket', 'RESTIC_PASSWORD' => BACKUP_PASSWORD, 'AWS_ACCESS_KEY_ID' => 'the-key', 'AWS_SECRET_ACCESS_KEY' => BACKUP_KEY, 'BACKUP_PING_URL' => 'https://ping.example/secret-id'];
    file_put_contents("{$root}/etc/site.env", implode("\n", array_map(static fn (string $name, string $value): string => "{$name}={$value}", array_keys($settings), $settings))."\n");
    chmod("{$root}/etc/site.env", 0600);

    return $root;
}

/**
 * @param  list<string>  $arguments
 */
function backupProcess(string $root, array $arguments): Process
{
    return new Process(['bash', base_path('deploy/server/knowii-backup.sh'), ...$arguments], $root, [
        'PATH' => $root.'/bin:'.getenv('PATH'), 'FAKE' => $root.'/fake', 'KNOWII_BACKUP_SETTINGS' => $root.'/etc', 'KNOWII_BACKUP_STATE' => $root.'/state', 'KNOWII_BACKUP_WAIT' => '1', 'KNOWII_BACKUP_PAUSE' => '0',
    ], timeout: 60);
}

function backupCalls(string $root, string $with = ''): array
{
    $calls = is_file("{$root}/fake/calls") ? file("{$root}/fake/calls", FILE_IGNORE_NEW_LINES) : [];

    return array_values(array_filter($calls, static fn (string $call): bool => $with === '' || str_contains($call, $with)));
}

/**
 * What the script wrote for app:health
 *
 * @return array<string, string|null>
 */
function backupSaid(string $root): array
{
    return json_decode((string) file_get_contents("{$root}/fake/said"), true, flags: JSON_THROW_ON_ERROR);
}

beforeEach(fn () => $this->root = backupServer());
afterEach(fn () => (new Process(['rm', '-rf', '--', $this->root]))->run());

test('a run sends the dump, the settings and the files, and says so', function () {
    ($run = backupProcess($this->root, ['run', 'site']))->mustRun();

    [$backup] = backupCalls($this->root, ' backup ');
    expect($run->getOutput())->toContain('snapshot aaaaaaaa of site is in the storage')
        ->and($backup)->toContain('/work/database:/knowii/database:ro', '/work/settings:/knowii/settings:ro', '-v example_storage:/knowii/storage:ro', '-v example_places:/knowii/places:ro', '--host site')
        // What is for a short time, or would keep deleted data for longer than the policy says
        ->toContain('--exclude /knowii/storage/exports', '--exclude /knowii/storage/backup-temp')->not->toContain('media-work')->not->toContain('media-films')
        ->and(file_get_contents($this->root.'/fake/sql'))->toContain('--exclude-table-data=public.cache --exclude-table-data=public.cache_locks --exclude-table-data=public.sessions')
        ->and(backupSaid($this->root))->toMatchArray(['failed_at' => null, 'problem' => null])->complete_at->toBeString()
        ->and(file_get_contents($this->root.'/fake/pings'))->toBe("url = \"https://ping.example/secret-id\"\n")
        ->and(is_dir($this->root.'/state/site/work'))->toBeFalse();
});

test('no secret is an argument of a process, and none is in the output', function (array $arguments) {
    file_put_contents($this->root.'/fake/backup-exit', "1\n");
    $run = backupProcess($this->root, $arguments);
    $run->run();

    foreach ([BACKUP_PASSWORD, BACKUP_KEY, 'secret-id', 'base64:one'] as $secret) {
        expect(implode("\n", backupCalls($this->root)))->not->toContain($secret)->and($run->getOutput().$run->getErrorOutput())->not->toContain($secret);
    }
})->with([[['run', 'site']], [['init', 'site']], [['list', 'site']], [['restore', '--yes', 'site']], [['test-restore', 'site']]]);

test('the clean-up keeps the numbers of the privacy policy', function (array $values) {
    $names = ['RETENTION_BACKUPS_DAILY', 'RETENTION_BACKUPS_WEEKLY', 'RETENTION_BACKUPS_MONTHLY'];
    $root = backupServer(implode("\n", array_map(static fn (string $name, string $value): string => "{$name}={$value}", $names, $values)));
    $before = $_SERVER;
    $_SERVER = [...$_SERVER, ...array_combine($names, $values)];
    config(['retention' => require config_path('retention.php')]);
    $_SERVER = $before;

    backupProcess($root, ['run', 'site'])->mustRun();
    $calls = backupCalls($root, ' forget ');
    (new Process(['rm', '-rf', '--', $root]))->run();

    ['daily' => $daily, 'weekly' => $weekly, 'monthly' => $monthly] = Retention::backups();
    expect($calls)->toHaveCount(3)
        ->and($calls[0])->toEndWith('--host site --group-by  --prune --max-unused 0 --tag knowii --keep-within '.(int) Retention::periods()['backups_longest'].'m')
        ->and($calls[1])->toEndWith("--tag knowii,night --tag knowii,update --keep-daily {$daily} --keep-weekly {$weekly} --keep-monthly {$monthly}")
        // One without a disk never takes the place of a whole one
        ->and($calls[2])->toEndWith("--tag knowii,partial --keep-daily {$daily}");
})->with([
    'the default' => [['7', '4', '12']], 'other numbers' => [['14', '6', '6']], 'more days than months' => [['60', '1', '1']],
    'no value and no number' => [['', 'four', '']], 'zero' => [['0', '0', '0']],
]);

test('a run that is not whole fails, says why, and calls the other address', function (Closure $break, string $problem, bool $isSent) {
    $break($this->root);
    $run = backupProcess($this->root, ['run', 'site']);
    $run->run();

    expect($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('knowii-backup: FAILED: ')->toContain($problem)
        ->and(file_get_contents($this->root.'/fake/pings'))->toBe("url = \"https://ping.example/secret-id/fail\"\n")
        ->and(backupCalls($this->root, ' backup '))->toHaveCount($isSent ? 1 : 0)
        // A snapshot that is older than the policy says goes on a night without a disk too, and the one of that night has a tag of its own
        ->and(backupCalls($this->root, ' --keep-within '))->toHaveCount(str_contains($problem, 'without: ') ? 1 : 0)
        ->and(backupCalls($this->root, ' --tag knowii,partial --group-by '))->toHaveCount(str_contains($problem, 'without: ') ? 1 : 0)
        ->and(backupCalls($this->root, ' init'))->toBe([])
        ->and(is_dir($this->root.'/state/site/work'))->toBeFalse();
    if (backupCalls($this->root, '--interactive') !== []) {
        expect(backupSaid($this->root))->complete_at->toBeNull()->failed_at->toBeString()->problem->toContain($problem);
    }
})->with([
    'the dump fails' => [static fn (string $root) => touch($root.'/fake/dump-fails'), 'the dump of the database failed', false],
    'the disk was full while Docker wrote the dump' => [static fn (string $root) => file_put_contents($root.'/fake/pg_restore-exit', "1\n"), 'the dump of the database is not whole', false],
    'a database without tables' => [static fn (string $root) => touch($root.'/fake/no-rows'), 'the database has no tables', false],
    'the volume of the files is not there' => [static fn (string $root) => file_put_contents($root.'/fake/volumes', "other_storage\n"), 'the volume example_storage does not exist', false],
    'no repository: only init makes one' => [static fn (string $root) => file_put_contents($root.'/fake/cat-exit', "10\n"), 'there is no repository', false],
    'a restore is not finished' => [static function (string $root): void {
        mkdir($root.'/state/site', 0700, true);
        file_put_contents($root.'/state/site/restoring', "bbbb\n");
    }, 'a restore is not finished', false],
    'a wrong password' => [static fn (string $root) => file_put_contents($root.'/fake/password', 'another'), 'RESTIC_PASSWORD is not the password', false],
    'the storage refuses' => [static fn (string $root) => file_put_contents($root.'/fake/backup-exit', "1\n"), 'could not be sent', true],
    'a lock is left' => [static fn (string $root) => file_put_contents($root.'/fake/backup-exit', "11\n"), 'ends after 30 minutes', true],
    'the storage does not have it' => [static fn (string $root) => touch($root.'/fake/no-snapshot'), 'does not have the snapshot', true],
    'a disk is away' => [static function (string $root): void {
        file_put_contents($root.'/site/.env', "STORAGE_PLACES=disk2\nSTORAGE_DISK2_TYPE=local\n", FILE_APPEND);
        file_put_contents($root.'/fake/place-exit', "1\n");
    }, 'without: disk2 (its disk is not mounted', true],
    'a place that this version does not copy' => [static fn (string $root) => file_put_contents($root.'/site/.env', "STORAGE_PLACES=disk2\nSTORAGE_DISK2_TYPE=s3\n", FILE_APPEND), 'without: disk2 (its type is s3', true],
]);

test('a file that goes away while restic reads is no fault, and one that cannot be read is', function (string $codes, int $exit, int $tries) {
    file_put_contents($this->root.'/fake/backup-exit', $codes);
    $run = backupProcess($this->root, ['run', 'site']);

    expect($run->run())->toBe($exit)->and(backupCalls($this->root, ' backup '))->toHaveCount($tries)
        ->and(backupSaid($this->root)['problem'] ?? '')->toContain($exit === 0 ? '' : 'files that cannot be read');
})->with([["3\n0\n", 0, 2], ["3\n", 1, 3]]);

test('a snapshot before an update deletes no old one', function () {
    backupProcess($this->root, ['run', '--before-update', 'site'])->mustRun();

    expect(backupCalls($this->root, ' backup ')[0])->toContain('--tag knowii,update')->and(backupCalls($this->root, ' forget '))->toBe([]);
});

test('a second run touches nothing of the first one', function () {
    mkdir($this->root.'/state/site/work', 0700, true);
    $lock = fopen($this->root.'/state/site/lock', 'w');
    flock($lock, LOCK_EX);
    file_put_contents($this->root.'/fake/containers', "the-one-of-the-first-run\n");
    $run = backupProcess($this->root, ['run', 'site']);
    $run->run();

    expect($run->getErrorOutput())->toContain('another run of site works')->and($run->getExitCode())->toBe(1)
        ->and(is_dir($this->root.'/state/site/work'))->toBeTrue()
        ->and([...backupCalls($this->root, 'docker rm'), ...backupCalls($this->root, 'compose'), ...backupCalls($this->root, 'restic ')])->toBe([]);
    // A test that found the first run at work did not fail as a restore
    expect(backupProcess($this->root, ['test-restore', 'site'])->run())->toBe(1)->and(is_file($this->root.'/state/site/test-failed'))->toBeFalse();
});

test('settings that others can read, or that are wrong, stop each command', function (array $settings, int $mode, string $words) {
    $root = backupServer('', $settings);
    chmod($root.'/etc/site.env', $mode);
    $run = backupProcess($root, ['run', 'site']);
    $run->run();
    $calls = backupCalls($root);
    (new Process(['rm', '-rf', '--', $root]))->run();

    expect($run->getExitCode())->toBe(1)->and($run->getErrorOutput())->toContain($words)
        ->and(array_filter($calls, static fn (string $call): bool => preg_match('/^docker (compose|ps)| --entrypoint restic | --cache-dir /', $call) === 1))->toBe([]);
})->with([
    [[], 0640, 'nobody else can read'],
    [['RESTIC_PASSWORD' => 'short'], 0600, '20 characters'],
    [['RESTIC_REPOSITORY' => 's3:https://key:secret@storage.example/bucket'], 0600, 'RESTIC_REPOSITORY must be'],
    [['AWS_ACCESS_KEY_ID' => ''], 0600, 'needs AWS_ACCESS_KEY_ID'],
    [['KNOWII_DIR' => 'site'], 0600, 'absolute path'],
]);

test('wrong settings are told to the application and to the address outside, as far as both can be read', function (string $command, array $settings, int $mode, ?string $words, bool $isCalled) {
    $root = backupServer('', $settings);
    chmod($root.'/etc/site.env', $mode);
    $run = backupProcess($root, [$command, 'site']);
    $run->run();
    $said = is_file($root.'/fake/said') ? backupSaid($root) : null;
    $pings = is_file($root.'/fake/pings') ? file_get_contents($root.'/fake/pings') : '';
    (new Process(['rm', '-rf', '--', $root]))->run();

    expect($run->getExitCode())->toBe(1)
        ->and($pings)->toBe($isCalled ? "url = \"https://ping.example/secret-id/fail\"\n" : '')
        ->and($words === null)->toBe($said === null);
    if ($words !== null) {
        expect($said)->problem->toContain($words)->failed_at->toBeString()->since->toBeString()->complete_at->toBeNull();
    }
})->with([
    'a night' => ['run', ['RESTIC_PASSWORD' => 'short'], 0600, '20 characters', true],
    'a test of the restore' => ['test-restore', ['RESTIC_PASSWORD' => 'short'], 0600, '20 characters', true],
    'a file that others can read' => ['run', [], 0640, 'nobody else can read', true],
    'a file that others can write' => ['run', [], 0620, null, false],
    'the wrong folder' => ['run', ['KNOWII_DIR' => '/nowhere/../site'], 0600, null, true],
    'a list by hand' => ['list', ['RESTIC_PASSWORD' => 'short'], 0600, null, false],
    'a restore' => ['restore', ['RESTIC_PASSWORD' => 'short'], 0600, null, false],
]);

test('Compose reads the file of the settings, whatever the shell of the person says', function () {
    $run = backupProcess($this->root, ['run', 'site']);
    $run->setEnv([...$run->getEnv(), 'COMPOSE_FILE' => '/srv/other/compose.yaml', 'COMPOSE_PROFILES' => 'other']);
    $run->mustRun();

    expect(backupCalls($this->root, 'the settings of the shell'))->toBe([])->and(backupCalls($this->root, 'docker compose'))->not->toBe([]);
});

test('what a run left after a stop by force goes, and nothing else', function (?string $state, bool $isLocked, bool $goes) {
    $folder = $this->root.'/state/site';
    mkdir($folder.'/work/database', 0700, true);
    file_put_contents($folder.'/work/database/knowii.dump', 'the dump');
    file_put_contents($this->root.'/fake/containers', "left-container\n");
    file_put_contents($folder.'/complete', "2026-12-31T03:00:00Z\n");
    $state === null ?: file_put_contents("{$folder}/{$state}", "aaaaaaaa\n");
    $lock = fopen($folder.'/lock', 'w');
    $isLocked && flock($lock, LOCK_EX);
    ($run = backupProcess($this->root, ['clean', 'site']))->mustRun();
    fclose($lock);

    expect(is_file($folder.'/work/database/knowii.dump'))->toBe(! $goes)
        ->and(backupCalls($this->root, 'docker rm --force left-container'))->toHaveCount($goes ? 1 : 0)
        ->and(backupCalls($this->root, 'restore-test down'))->toHaveCount($state === 'testing' ? 1 : 0)
        // It says nothing about a snapshot
        ->and(is_file($folder.'/complete'))->toBeTrue()->and($run->getErrorOutput())->toBe('')
        ->and(is_file($this->root.'/fake/said') || is_file($this->root.'/fake/pings'))->toBeFalse();
})->with([
    'after a night' => [null, false, true],
    'after a test of the restore' => ['testing', false, true],
    'another command works' => [null, true, false],
    'a restore is not finished' => ['restoring', false, false],
]);

test('a restore keeps the database of now, and starts the rest only when every row is back', function (string $rows, bool $isWhole) {
    file_put_contents($this->root.'/fake/has-tables', "1\n");
    file_put_contents($this->root.'/fake/rows-after', $rows);
    $run = backupProcess($this->root, ['restore', '--yes', 'site']);
    $run->run();
    $calls = implode("\n", backupCalls($this->root));

    expect(file_get_contents($this->root.'/fake/sql'))->toMatch('/TEMPLATE template0.*ALTER DATABASE "knowii" RENAME TO "knowii_before_\d{8}_\d{6}";\n.*TEMPLATE template0/s')->not->toContain('DROP')
        ->and($calls)->toMatch('/stop app queue\n.*up --detach --wait postgres/s')->not->toContain('--volumes')->not->toContain('--delete')
        ->and($run->getExitCode())->toBe($isWhole ? 0 : 1)
        ->and(str_contains($calls, '--wait-timeout 600'))->toBe($isWhole)
        // What people had removed comes from the newest snapshot, after the files of the chosen one
        ->and(preg_match('#restore a+:/knowii/storage .*restore a+:/knowii/storage .*--include /removals#s', $calls))->toBe($isWhole ? 1 : 0)
        ->and(file_exists($this->root.'/state/site/restoring'))->toBe(! $isWhole)
        ->and(file_get_contents($this->root.'/fake/sql'))->toMatch($isWhole ? '/DELETE FROM ownership_offers\' WHERE to_regclass/' : '/count/')
        ->and($run->getErrorOutput())->toContain($isWhole ? '' : 'goes on with the snapshot aaaa');
})->with([["posts|3\nusers|2\n", true], ["posts|3\nusers|1\n", false]]);

test('a restore deletes the emails of the snapshot before a worker starts, says how many, and keeps the other jobs', function (string $command, string $start) {
    ($run = backupProcess($this->root, [$command, '--yes', 'site']))->mustRun();

    expect($run->getOutput())->toContain('7 emails in the queue and 5 planned ones')
        ->and(implode("\n", backupCalls($this->root)))->toMatch("/pg_restore.* -e MAIL_QUEUE=mail .*\nphp artisan migrate .*\nphp artisan access:remind\n.*the emails are deleted.*{$start}/s");

    // A version without the command: the snapshot is restored, and the emails of the queue go
    file_put_contents($this->root.'/fake/commands', "about  Shows\nmigrate  Runs\n");
    file_put_contents($this->root.'/fake/calls', '');
    backupProcess($this->root, [$command, '--yes', 'site'])->mustRun();
    expect(backupCalls($this->root))->not->toContain('php artisan access:remind')->toContain('php artisan list --raw')
        ->and(backupCalls($this->root, 'the emails are deleted'))->toHaveCount(1);
    unlink($this->root.'/fake/commands');

    foreach (['list', 'remind', 'jobs'] as $step) {
        file_put_contents($this->root."/fake/{$step}-exit", "3\n");
        file_put_contents($this->root.'/fake/calls', '');
        expect(backupProcess($this->root, [$command, '--yes', 'site'])->run())->toBe(1)
            ->and(implode("\n", backupCalls($this->root)))->not->toContain('app:health')->not->toContain(' --wait-timeout ');
        unlink($this->root."/fake/{$step}-exit");
    }
})->with([['restore', '--wait-timeout 600'], ['test-restore', 'app:health']]);

test('after a restore, no email of before goes out again, and each notification stays', function () {
    config(['queue.default' => 'database', 'mail.queue' => Constants::QUEUE_MAIL, 'mail.rate_limit_per_second' => 0]);
    expect(preg_match('/^    gone=.* <<<"(WITH gone .+;)\n +(SELECT CASE .+) \\\\\\\\gexec"/m', (string) file_get_contents(base_path('deploy/server/knowii-backup.sh')), $sql))->toBe(1);

    // The snapshot: a reply waits for its email, one email is in the queue, and a reminder comes at 08:00 for the person
    $this->travelTo('2027-01-27T05:00:00Z');
    $member = ($c = communityWithMembers())['member'];
    $member->forceFill(['time_zone' => 'Europe/Brussels'])->save();
    waitingReply($member);
    $group = AccessGroup::query()->create(['community_id' => $c['community']->id, 'name' => 'Club']);
    AccessGroupMemberships::give($group, $member, AccessReason::manual($c['owner']->id)->until(CarbonImmutable::parse('2027-02-03T22:59:59Z')));
    AccessGroupGrant::query()->update(['ends_set_at' => now()->subDays(30), 'starts_at' => now()->subDays(30)]);
    DB::table('access_group_members')->update(['created_at' => now()->subDays(30)]);
    DB::table('jobs')->delete();
    foreach ([Constants::QUEUE_MAIL, 'default'] as $queue) {
        DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
    }

    // The restore, then the scheduler
    $this->travelTo('2027-01-27T09:00:00Z');
    $this->artisan('access:remind')->assertSuccessful();
    expect(DB::table('jobs')->where('queue', Constants::QUEUE_MAIL)->count())->toBe(2);
    DB::statement($sql[1]);
    DB::statement(DB::scalar($sql[2]));
    $this->artisan('access:remind')->assertSuccessful();
    $this->artisan('notifications:mail')->assertSuccessful();

    expect(DB::table('jobs')->where('queue', Constants::QUEUE_MAIL)->count())->toBe(0)
        ->and(DB::table('jobs')->where('queue', 'default')->where('payload', '{}')->count())->toBe(1)
        ->and(Notification::query()->where('user_id', $member->id)->whereNull('seen_at')->orderBy('id')->pluck('kind')->all())->toBe([KnowiiNotificationKind::PostComment, KnowiiNotificationKind::AccessEndsSoon]);

    // A version without the table
    DB::statement('ALTER TABLE notification_mail_waits RENAME TO notification_mail_waits_of_later');
    expect(DB::scalar($sql[2]))->toBe('SELECT 0');
});

test('a restore goes on with its own snapshot, and takes what was removed from the newest one', function (bool $isAsked) {
    // A newer snapshot could hold the half state of the restore that stopped
    mkdir($this->root.'/state/site', 0700, true);
    $isAsked ?: file_put_contents($this->root.'/state/site/restoring', "bbbbbbbb\n");
    file_put_contents($this->root.'/fake/old-databases', "knowii_before_1\nknowii_before_2\n");
    ($run = backupProcess($this->root, ['restore', '--yes', 'site', ...($isAsked ? ['bbbbbbbb'] : [])]))->mustRun();

    // A lock that a dead server left must not stop it
    expect(array_filter(backupCalls($this->root, ' --cache-dir '), static fn (string $call): bool => ! str_contains($call, ' --no-lock ')))->toBe([])
        ->and(implode("\n", backupCalls($this->root)))->toMatch('#restore bbbbbbbb:/knowii/storage .*restore a{64}:/knowii/storage .*--include /removals #s')
        ->and($run->getOutput())->toContain("cd {$this->root}/site && docker compose -f compose.production.yaml exec postgres sh -c 'dropdb --username=\"\$POSTGRES_USER\" knowii_before_1'")->toContain('knowii_before_2')
        ->and(backupSaid($this->root))->problem->toBeNull()->and(is_file($this->root.'/fake/pings'))->toBeFalse();
})->with([true, false]);

test('a restore is done only when the files, the health and the sign-in are good', function (string $what) {
    file_put_contents($this->root."/fake/{$what}-exit", "1\n");
    $run = backupProcess($this->root, ['restore', '--yes', 'site']);

    expect($run->run())->toBe(1)->and($run->getOutput())->not->toContain('site is back')->and($run->getErrorOutput())->toContain('the restore is not finished');
})->with(['ls', 'health', 'sign-in']);

test('a restore changes nothing before the name is typed, or while a disk is away', function (string $places, string $words) {
    file_put_contents($this->root.'/site/.env', $places, FILE_APPEND);
    $run = backupProcess($this->root, ['restore', 'site']);
    $run->setInput("yes\n");

    expect($run->run())->toBe(1)->and($run->getErrorOutput())->toContain($words)->and(backupCalls($this->root, 'docker compose'))->toBe([])->and(is_file($this->root.'/state/site/restoring'))->toBeFalse();
})->with([['', 'nothing changed'], ["KNOWII_PLACES_DIR=/nowhere\nSTORAGE_PLACES=disk2\nSTORAGE_DISK2_TYPE=local\n", 'no disk is mounted at /nowhere/disk2']]);

test('a restore with another APP_KEY stops before any change', function () {
    file_put_contents($this->root.'/fake/snapshot.env', "COMPOSE_PROJECT_NAME=example\nAPP_KEY=base64:other\n");
    $run = backupProcess($this->root, ['restore', '--yes', 'site']);
    $run->run();

    expect($run->getErrorOutput())->toContain('APP_KEY')->toContain('Nothing changed')->and($run->getExitCode())->toBe(1)->and(backupCalls($this->root, 'docker compose'))->toBe([]);
});

test('a restore takes a snapshot whose key is one of the keys of before, and the settings of now stay', function (string $snapshot, string $now, bool $isTaken) {
    file_put_contents($this->root.'/fake/snapshot.env', "COMPOSE_PROJECT_NAME=example\n{$snapshot}\n");
    file_put_contents($this->root.'/site/.env', $env = "COMPOSE_PROJECT_NAME=example\nMAIL_FROM_NAME=now\n{$now}\n");
    $run = backupProcess($this->root, ['restore', '--yes', 'site']);

    expect($run->run())->toBe($isTaken ? 0 : 1)->and(file_get_contents($this->root.'/site/.env'))->toBe($env)
        ->and($run->getErrorOutput())->toContain($isTaken ? '' : 'Nothing changed')->and(backupCalls($this->root, 'docker compose') === [])->toBe(! $isTaken);
})->with([
    'one of two' => ['APP_KEY=base64:one', "APP_KEY=base64:three\nAPP_PREVIOUS_KEYS=base64:two,base64:one", true],
    'the only one' => ['APP_KEY=base64:one', "APP_KEY=base64:three\nAPP_PREVIOUS_KEYS=base64:one", true],
    'not there' => ['APP_KEY=base64:one', "APP_KEY=base64:three\nAPP_PREVIOUS_KEYS=base64:two", false],
    'a part of one' => ['APP_KEY=base64:one', "APP_KEY=base64:three\nAPP_PREVIOUS_KEYS=base64:onetwo", false],
    'no key in the snapshot' => ['APP_KEY=', 'APP_KEY=base64:three', false],
]);

test('an empty folder gets its settings back from the snapshot', function () {
    array_map(unlink(...), [$this->root.'/site/.env', $this->root.'/site/compose.production.yaml']);
    backupProcess($this->root, ['restore', '--yes', 'site'])->mustRun();

    expect(file_get_contents($this->root.'/site/.env'))->toContain('COMPOSE_PROJECT_NAME=example')->and(fileperms($this->root.'/site/.env') & 0777)->toBe(0600);
});

test('the test of a restore works in a project of its own, and removes only that', function () {
    file_put_contents($this->root.'/site/.env', "KNOWII_PLACES_DIR=/srv/knowii-places\n", FILE_APPEND);
    copy($this->root.'/site/.env', $this->root.'/fake/snapshot.env');
    backupProcess($this->root, ['test-restore', 'site'])->mustRun();

    $calls = backupCalls($this->root, 'docker compose');
    expect($calls)->not->toBe([])->and(array_filter($calls, static fn (string $call): bool => ! str_contains($call, ' -p site-restore-test ')))->toBe([])
        ->and(end($calls))->toStartWith('docker compose -p site-restore-test down --volumes')
        ->and(implode("\n", backupCalls($this->root, ':/target/places')))->toContain('site-restore-test_places:/target/places', 'site-restore-test_storage:/target/storage')->not->toContain('/srv/knowii-places:')->not->toContain('example_storage:/target')
        ->and(implode("\n", $calls))->toContain('-e MAIL_MAILER=log')->not->toContain(' up --detach --wait --wait-timeout');
});

test('a test of a restore starts nothing without its space, or when it could reach the instance', function (string $file, string $content, string $words) {
    file_put_contents($this->root.'/fake/'.$file, $content);
    $run = backupProcess($this->root, ['test-restore', 'site']);
    $run->run();

    expect($run->getErrorOutput())->toContain($words)->and(backupCalls($this->root, ' up '))->toBe([]);
})->with([
    'no space' => ['free-kb', '1000', 'too little space'],
    'the volume of the instance' => ['config', BACKUP_CONFIG."  postgres-data:\n    name: example_postgres-data\n", 'has a volume, a network'],
    'a volume from outside' => ['config', BACKUP_CONFIG."  postgres-data:\n    name: site-restore-test_x\n    external: true\n", 'has a volume, a network'],
    'a volume that is a folder' => ['config', BACKUP_CONFIG."  postgres-data:\n    name: site-restore-test_x\n    driver_opts:\n      device: /srv/data\n", 'has a volume, a network'],
    'a folder of the server' => ['config', str_replace("        read_only: true\n", '', BACKUP_CONFIG), 'without :ro'],
]);

test('what a stopped test left goes at the next run', function () {
    mkdir($this->root.'/state/site', 0700, true);
    touch($this->root.'/state/site/testing');
    file_put_contents($this->root.'/fake/left-volumes', "site-restore-test_storage\n");
    backupProcess($this->root, ['run', 'site'])->mustRun();

    expect(backupCalls($this->root, 'docker compose -p site-restore-test down --volumes'))->toHaveCount(1)->and(backupCalls($this->root, 'docker volume rm site-restore-test_storage'))->toHaveCount(1)
        ->and(is_file($this->root.'/state/site/testing'))->toBeFalse();
});

test('a fault of the storage or of the restore stays until the same work passes', function (string $file, string $content, string $words, string $exit, array $repair, array $other = ['run', '--before-update', 'site']) {
    mkdir($this->root.'/state/site', 0700, true);
    file_put_contents($this->root.'/state/site/'.$file, $content);
    file_put_contents($this->root.'/fake/'.$exit, "1\n");
    foreach ([['run', 'site'], $other] as $arguments) {
        backupProcess($this->root, $arguments)->run();
        expect(backupSaid($this->root)['problem'])->toContain($words)->and(file_get_contents($this->root.'/fake/pings'))->toEndWith("/fail\"\n");
    }
    unlink($this->root.'/fake/'.$exit);
    backupProcess($this->root, $repair)->mustRun();

    expect(backupSaid($this->root)['problem'])->toBeNull();
})->with([
    'a part of the storage' => ['check-failed', '7/52', 'the check of the storage did not pass', 'check-exit', ['run', 'site']],
    // A good test of the restore, at 05:15, must not hide the night from the email of the morning
    'the last run' => ['run-failed', 'the reason', 'the old snapshots could not be deleted', 'forget-exit', ['run', 'site'], ['test-restore', 'site']],
    'the test of the restore' => ['test-failed', 'the reason', 'the last test of the restore failed: the reason', 'none-exit', ['test-restore', 'site']],
]);

test('old snapshots that do not go are a failure after 3 days', function (int $days, int $exit) {
    mkdir($this->root.'/state/site', 0700, true);
    touch($this->root.'/state/site/cleaned', time() - $days * 86400 - 60);
    file_put_contents($this->root.'/fake/forget-exit', "1\n");

    expect(backupProcess($this->root, ['run', 'site'])->run())->toBe($exit);
})->with([[1, 0], [3, 1]]);

test('a clean-up that fails for days is told after a good snapshot before an update too', function () {
    file_put_contents($this->root.'/fake/forget-exit', "1\n");
    backupProcess($this->root, ['run', 'site'])->run();
    backupProcess($this->root, ['run', '--before-update', 'site'])->mustRun();
    expect(backupSaid($this->root)['problem'])->toContain('could not be deleted');

    unlink($this->root.'/fake/forget-exit');
    backupProcess($this->root, ['run', 'site'])->mustRun();
    expect(backupSaid($this->root)['problem'])->toBeNull();
});

test('after a long pause the old snapshots stay for one night more: the clock can be wrong', function (int $days, int $calls) {
    file_put_contents($this->root.'/fake/newest', now()->subDays($days)->toIso8601ZuluString());
    backupProcess($this->root, ['run', 'site'])->mustRun();

    expect(backupCalls($this->root, ' forget '))->toHaveCount($calls);
})->with([[31, 3], [33, 0]]);

test('a snapshot whose time is still to come is not the newest one', function () {
    file_put_contents($this->root.'/fake/more-snapshots', now()->addYear()->toIso8601ZuluString()." ffffffff night\n");
    backupProcess($this->root, ['restore', '--yes', 'site'])->mustRun();
    expect(implode("\n", backupCalls($this->root, ' restore ')))->toContain('restore aaaa')->not->toContain('ffffffff');

    file_put_contents($this->root.'/fake/newest', now()->subDays(3)->toIso8601ZuluString());
    expect(backupProcess($this->root, ['list', 'site'])->run())->toBe(1);
});

test('list fails when only a snapshot without a disk is new', function () {
    file_put_contents($this->root.'/fake/newest', now()->subDays(3)->toIso8601ZuluString());
    file_put_contents($this->root.'/fake/more-snapshots', now()->toIso8601ZuluString()." bbbbbbbb partial\n");
    ($list = backupProcess($this->root, ['list', 'site']))->run();

    expect($list->getExitCode())->toBe(1)->and($list->getErrorOutput())->toContain('the newest whole snapshot of site is older');
});

test('a restore of a snapshot without a disk takes the files of that disk from the newest whole one, and says so', function (string $newest, string $words) {
    file_put_contents($this->root.'/site/.env', "STORAGE_PLACES=disk2,disk3\nSTORAGE_DISK2_TYPE=local\nSTORAGE_DISK3_TYPE=local\n", FILE_APPEND);
    file_put_contents($this->root.'/fake/newest', $newest);
    file_put_contents($this->root.'/fake/more-snapshots', now()->toIso8601ZuluString()." bbbbbbbb partial\n");
    file_put_contents($this->root.'/fake/places-of-bbbbbbbb', "/knowii/places/disk3/.knowii-place.json\n");
    ($run = backupProcess($this->root, ['restore', '--yes', 'site']))->mustRun();

    $calls = implode("\n", backupCalls($this->root));
    expect($run->getOutput())->toContain($words)->and($calls)->toContain('restore bbbbbbbb:/knowii/places ')->not->toContain('--include /disk3')
        ->and(preg_match('#restore a{64}:/knowii/places --target /target/places --include /disk2 #', $calls))->toBe(str_starts_with($words, 'the disk') ? 1 : 0);
})->with([
    [now()->subDays(3)->toIso8601ZuluString(), 'the disk disk2 was away'],
    // Only one with a time that is still to come: none
    ['2999-01-01T00:00:00Z', 'no snapshot has the files of disk2'],
]);

test('a name without a snapshot shows the names that have one', function (string $command) {
    touch($this->root.'/fake/no-snapshot');
    $run = backupProcess($this->root, [$command, 'site']);

    expect($run->run())->toBe(1)->and($run->getErrorOutput())->toContain('there is no whole snapshot of site. The storage has snapshots of: other');
})->with(['list', 'restore', 'test-restore']);

test('a restore never takes the containers of another folder', function (string $folder, int $exit) {
    mkdir($this->root.'/other');
    file_put_contents($this->root.'/fake/working-dirs', $this->root.$folder."\n");
    $run = backupProcess($this->root, ['restore', '--yes', 'site']);

    expect($run->run())->toBe($exit)->and(backupCalls($this->root, ' stop ') === [])->toBe($exit === 1)->and($run->getErrorOutput())->toContain($exit === 1 ? 'runs from' : '');
})->with([['/other', 1], ['/site', 0], ['/gone', 0]]);

test('a restore starts the exact image of the snapshot, and stops nothing without one', function (string $missing, int $exit, string $image) {
    file_put_contents($this->root.'/fake/no-images', $missing);
    file_put_contents($this->root.'/fake/snapshot-image', "example/knowii@sha256:abc\nexample/knowii:main\n");
    $run = backupProcess($this->root, ['restore', '--yes', 'site']);

    expect($run->run())->toBe($exit)->and($run->getOutput())->toContain($image)->and(backupCalls($this->root, ' stop ') === [])->toBe($exit === 1)
        ->and(is_file($this->root.'/state/site/restoring'))->toBeFalse()->and($run->getErrorOutput())->toContain($exit === 1 ? 'the image of the snapshot is not on this server' : '');
})->with([
    ['', 0, 'KNOWII_IMAGE=example/knowii@sha256:abc'],
    ["example/knowii@sha256:abc\n", 0, 'KNOWII_IMAGE=example/knowii:main'],
    ["example/knowii@sha256:abc\nexample/knowii:main\n", 1, ''],
]);

test('a snapshot names the exact image, and then its tag', function () {
    backupProcess($this->root, ['run', 'site'])->mustRun();

    expect(file_get_contents($this->root.'/fake/sent-image'))->toBe("example/knowii@sha256:abc\nexample/knowii:main\n")
        // A restore compares each table with these
        ->and(file_get_contents($this->root.'/fake/sent-rows'))->toBe("posts|3\nusers|2\n");
});

test('a restore waits for the real server of a new database, and starts nothing without a database', function () {
    file_put_contents($this->root.'/fake/ready-exit', "1\n1\n0\n");
    backupProcess($this->root, ['restore', '--yes', 'site'])->mustRun();
    expect(backupCalls($this->root, ' pg_isready '))->toHaveCount(3);

    file_put_contents($this->root.'/fake/create-exit', "1\n");
    expect(backupProcess($this->root, ['restore', '--yes', 'site'])->run())->toBe(1)->and(backupCalls($this->root, '--wait-timeout 600'))->toHaveCount(1);
});

test('a test never takes a project that it did not make', function () {
    file_put_contents($this->root.'/fake/left-volumes', "site-restore-test_storage\n");
    $run = backupProcess($this->root, ['test-restore', 'site']);
    $run->run();
    backupProcess($this->root, ['run', 'site'])->mustRun();

    expect($run->getErrorOutput())->toContain('a Compose project site-restore-test that no test made')
        ->and([...backupCalls($this->root, ' up '), ...backupCalls($this->root, ' down '), ...backupCalls($this->root, 'docker volume rm')])->toBe([]);
});

test('the state folder belongs to this user alone', function (Closure $break) {
    mkdir($this->root.'/state');
    $break($this->root.'/state/site');
    $run = backupProcess($this->root, ['run', 'site']);

    expect($run->run())->toBe(1)->and($run->getErrorOutput())->toContain('the state folder must be')->and(backupCalls($this->root, 'docker'))->toBe([]);
})->with([
    'others can read it' => [static fn (string $state) => mkdir($state) && chmod($state, 0755)],
    'a link' => [static fn (string $state) => mkdir($state.'-real', 0700) && symlink($state.'-real', $state)],
]);

test('a run without space for the dump writes none', function () {
    file_put_contents($this->root.'/fake/database-size', (string) PHP_INT_MAX >> 3);
    $run = backupProcess($this->root, ['run', 'site']);

    expect($run->run())->toBe(1)->and($run->getErrorOutput())->toContain('too little space for the dump')->and((string) file_get_contents($this->root.'/fake/sql'))->not->toContain('pg_dump');
});

test('the containers that a stopped or failed run left go', function () {
    file_put_contents($this->root.'/fake/containers', "left-one\n");
    file_put_contents($this->root.'/fake/backup-exit', "1\n");
    backupProcess($this->root, ['run', 'site'])->run();

    // Once at the start, and once at the end of a run that failed
    expect(backupCalls($this->root, 'docker rm --force left-one'))->toHaveCount(2);
});

test('a restore gives each part a moment to say that it runs', function () {
    file_put_contents($this->root.'/fake/health-exit', "1\n1\n0\n");
    backupProcess($this->root, ['restore', '--yes', 'site'])->mustRun();

    expect(backupCalls($this->root, ' app:health'))->toHaveCount(3);
});

test('a test asks Compose with values of its own, and without the override file of the server', function () {
    $root = backupServer("KNOWII_PLACES_DIR=/srv/knowii-places\nKNOWII_APP_PORT=3400", ['KNOWII_COMPOSE_OVERRIDE_FILE' => 'compose.server.yaml']);
    file_put_contents($root.'/site/compose.server.yaml', "services: {}\n");
    backupProcess($root, ['test-restore', 'site'])->mustRun();
    $calls = implode("\n", backupCalls($root, 'docker compose'));
    $values = file_get_contents($root.'/fake/test-values');
    (new Process(['rm', '-rf', '--', $root]))->run();

    expect($values)->toBe("site-restore-test places 0 0\n")->and($calls)->toContain('compose.production.yaml')->not->toContain('compose.server.yaml');
});

test('what keeps a run apart from the ones before it and from the rest of the server', function () {
    backupProcess($this->root, ['run', 'site'])->mustRun();
    $restore = backupProcess($this->root, ['restore', '--yes', 'site']);
    $restore->mustRun();
    $containers = backupCalls($this->root, 'docker run ');

    expect(array_filter($containers, static fn (string $call): bool => ! str_contains($call, ' --log-driver none --security-opt no-new-privileges ')))->toBe([])
        // A run that was killed leaves a lock. Without this, no later run could delete an old snapshot
        ->and(backupCalls($this->root, ' unlock'))->toHaveCount(1)
        // Half of a database is none
        ->and(implode("\n", backupCalls($this->root, 'pg_restore --username')))->toContain('--exit-on-error --single-transaction')
        // Bash reads a script while it runs, and an update can write a new one
        ->and(file_get_contents(base_path('deploy/server/knowii-backup.sh')))->toEndWith("    exit\n}\n\nmain \"\$@\"\n");
});

test('the archives that the application made itself are in no snapshot', function () {
    file_put_contents($this->root.'/site/.env', "APP_NAME=\"My [first] Site\"\n", FILE_APPEND);
    backupProcess($this->root, ['run', 'site'])->mustRun();

    expect(backupCalls($this->root, ' backup ')[0])->toContain('--exclude /knowii/storage/My ?first] Site/*.zip');
});

test('each Sunday reads one part of the storage again', function (string $day, string $week, ?string $part) {
    file_put_contents($this->root.'/bin/date', "#!/usr/bin/env bash\ncase \"\$1\" in +%u) echo {$day} ;; +%V) echo {$week} ;; *) exec \$(PATH=/usr/bin:/bin command -v date) \"\$@\" ;; esac\n");
    chmod($this->root.'/bin/date', 0755);
    backupProcess($this->root, ['run', 'site'])->mustRun();

    expect(backupCalls($this->root, ' check '))->toHaveCount($part === null ? 0 : 1)->and(implode('', backupCalls($this->root, ' check ')).'|')->toEndWith($part === null ? '|' : " check --read-data-subset={$part}|");
})->with([['7', '01', '1/52'], ['7', '09', '9/52'], ['7', '52', '52/52'], ['7', '53', '1/52'], ['6', '09', null]]);

test('a value can have quotes, a comment, spaces around it and an older line', function () {
    $root = backupServer('', ['RESTIC_PASSWORD' => '"'.BACKUP_PASSWORD.'" # the one of the password manager', 'RESTIC_REPOSITORY' => " 's3:https://storage.example/bucket' ", 'BACKUP_PING_URL' => 'https://ping.example/secret-id   # hourly']);
    file_put_contents($root.'/etc/site.env', "RESTIC_PASSWORD=an-older-password-of-the-repository\n".file_get_contents($root.'/etc/site.env'));
    backupProcess($root, ['run', 'site'])->mustRun();
    $ping = file_get_contents($root.'/fake/pings');
    (new Process(['rm', '-rf', '--', $root]))->run();

    expect($ping)->toBe("url = \"https://ping.example/secret-id\"\n");
});

test('each volume of the Compose file is in a snapshot, or was left out by choice', function () {
    $volumes = array_keys(Yaml::parseFile(base_path('compose.production.yaml'))['volumes']);

    // The database goes as a dump. The work files of the media services are for a short time
    expect($volumes)->toEqualCanonicalizing(['postgres-data', 'storage', 'places', 'media-work', 'media-films']);
});

test('list fails when the newest snapshot is too old', function (int $hours, int $exit) {
    file_put_contents($this->root.'/fake/newest', now()->subHours($hours)->toIso8601ZuluString());

    expect(backupProcess($this->root, ['list', 'site'])->run())->toBe($exit);
})->with([[Constants::BACKUP_STALE_HOURS - 1, 0], [Constants::BACKUP_STALE_HOURS + 1, 1]]);

test('the script, the units and the application say the same', function () {
    $script = (string) file_get_contents(base_path('deploy/server/knowii-backup.sh'));
    expect($script)->toContain('STALE_HOURS='.Constants::BACKUP_STALE_HOURS)->toContain('/storage/'.BackupsCheck::FILE)
        ->toMatch("#RESTIC_IMAGE='restic/restic:\\d+\\.\\d+\\.\\d+@sha256:[0-9a-f]{64}'#");
    foreach (['knowii-backup' => 'run', 'knowii-backup-test' => 'test-restore'] as $unit => $command) {
        expect(file_get_contents(base_path("deploy/server/{$unit}@.service")))->toContain("ExecStart=/usr/local/bin/knowii-backup {$command} %i\n")->toContain("\nExecStopPost=-/usr/local/bin/knowii-backup clean %i\n")
            ->and(file_get_contents(base_path("deploy/server/{$unit}@.timer")))->toContain("\nPersistent=true\n");
    }
    // The second copy of the guide goes after the same periods
    expect(preg_match('/DEFAULT_DAILY=(\d+) DEFAULT_WEEKLY=(\d+) DEFAULT_MONTHLY=(\d+)/', $script, $periods))->toBe(1)
        ->and(file_get_contents(base_path('SELF_HOSTING.md')))->toContain('restic copy --no-lock --host', "--keep-within-daily {$periods[1]}d --keep-within-weekly ".(7 * (int) $periods[2])."d --keep-within-monthly {$periods[3]}m --prune --max-unused 0\n");
});
