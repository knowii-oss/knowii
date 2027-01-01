<?php

namespace App\Console\Commands;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Support\BackupsCheck;
use App\Support\Features;
use App\Support\Files\StorageCheck;
use App\Support\MailSettings;
use App\Support\MailWorkerActivity;
use App\Support\MediaCheck;
use App\Support\Plans\PlansCheck;
use App\Support\Removals\ApplyRemovals;
use App\Support\Rooms\MediaServerCheck;
use App\Support\SchedulerActivity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * The deep health check of a deployment (#1172): the database answers, every migration ran, the cache works, the queue
 * connection works and Reverb answers. It runs on the command line only, so the details never reach the internet: the
 * public /up route stays cheap for the proxy and for Docker. The exit code is 0 when every check passes, 1 otherwise.
 * `mail-queue` (#1477, ADR 0054) finds notification mail that waits because no worker reads the mail queue. `scheduler`
 * (#1452, ADR 0088) finds a scheduler that does not run: it ends the access of the members. It is the last check, so that a
 * scheduler that starts at the same moment has the time to say so.
 *
 * `rooms` (#1930, ADR 0092) is a service beside the application: an instance without it has no line, and in a full run its problem
 * is a line `WARN` that leaves the exit code alone, because the update script goes back to the image of before on a failure. Asked
 * by its name (`--only=rooms`), it fails as the others, and an instance without the service says so.
 *
 * `media` is a warning in the same way: the disk of the films (#1937) and the recorder (#1938, ADR 0094), each on an instance that has
 * it (MediaCheck). An instance that stores no film and has no recordings has no line.
 *
 * `storage` (#1943, ADR 0100) is a warning too: a place of the settings that is closed, or that needs a person, and deleted files that do
 * not go. An instance with nothing to say about them has no line.
 *
 * `plans` (#1910, ADR 0090) is a warning too: a plan that communities have is not in the file, or `plans:settle` did not run. An
 * instance without plans has no line.
 *
 * `backups` (#1182, ADR 0030) is a warning too: the last run of the backup script failed, or the newest snapshot is too old. An instance
 * without the script has no line.
 *
 * `removals` (#1941, ADR 0104) is a warning too: a removal that is not done again after a restore, or a list that cannot be written, or whose
 * lines wait because the disk refuses them.
 *
 * `--json` prints `{"healthy": bool, "checks": [{"name", "status": "ok" | "warn" | "fail", "problem"}]}`. `healthy` says the same as the
 * exit code, so a warning shows in `checks` only.
 */
#[Signature('app:health {--only= : Run only these checks, separated by commas (database, migrations, cache, queue, mail-queue, reverb, rooms, media, storage, removals, plans, backups, scheduler)} {--json : Print one JSON object instead of a line for each check}')]
#[Description('Check that the database, the migrations, the cache, the queue, the mail worker, Reverb, the media server, the films, the recorder, the added places, the list of removals, the plans, the backups and the scheduler work (exit code 1 on failure)')]
class HealthCheckCommand extends Command
{
    /** @var list<string> */
    private const array CHECKS = ['database', 'migrations', 'cache', 'queue', 'mail-queue', 'reverb', 'rooms', 'media', 'storage', 'removals', 'plans', 'backups', 'scheduler'];

    /**
     * The services beside the application, the added places, the list of removals, the plans and the backups: in a full run their problem is a warning
     *
     * @var list<string>
     */
    private const array BESIDE_THE_APPLICATION = ['rooms', 'media', 'storage', 'removals', 'plans', 'backups'];

    private const string ROOMS_NOT_SET = 'The live rooms are not set on this instance (ROOMS_URL). Nothing was checked.';

    private const string ROOMS_OFF = 'The live rooms are switched off on this instance (FEATURES_OFF). Nothing was checked.';

    public function handle(): int
    {
        $only = $this->option('only');
        $isFullRun = ! is_string($only) || trim($only) === '';
        $names = ! $isFullRun
            ? array_values(array_filter(array_map('trim', explode(',', $only)), static fn (string $name): bool => $name !== ''))
            : self::CHECKS;

        $unknown = array_diff($names, self::CHECKS);
        if ($unknown !== []) {
            $this->error('Unknown check: '.implode(', ', $unknown).'. Known checks: '.implode(', ', self::CHECKS).'.');

            return self::FAILURE;
        }

        $results = [];
        $notChecked = [];
        foreach (self::CHECKS as $name) {
            if (! in_array($name, $names, true)) {
                continue;
            }
            if ($name === 'rooms' && (! Features::isConfigured(KnowiiFeature::Rooms) || Features::isSwitchedOff(KnowiiFeature::Rooms))) {
                if (! $isFullRun) {
                    $notChecked[] = Features::isConfigured(KnowiiFeature::Rooms) ? self::ROOMS_OFF : self::ROOMS_NOT_SET;
                }

                continue;
            }
            if ($name === 'media' && ! MediaCheck::applies()) {
                if (! $isFullRun) {
                    $notChecked[] = MediaCheck::NOTHING_TO_CHECK;
                }

                continue;
            }

            if ($name === 'storage' && ! StorageCheck::applies()) {
                if (! $isFullRun) {
                    $notChecked[] = StorageCheck::NOTHING_TO_CHECK;
                }

                continue;
            }

            if ($name === 'plans' && ! Features::exists(KnowiiFeature::Plans)) {
                if (! $isFullRun) {
                    $notChecked[] = 'This instance has no plans. Nothing was checked.';
                }

                continue;
            }

            if ($name === 'backups' && ! BackupsCheck::applies()) {
                if (! $isFullRun) {
                    $notChecked[] = BackupsCheck::NOTHING_TO_CHECK;
                }

                continue;
            }

            try {
                $problem = match ($name) {
                    'database' => $this->checkDatabase(),
                    'migrations' => $this->checkMigrations(),
                    'cache' => $this->checkCache(),
                    'queue' => $this->checkQueue(),
                    'mail-queue' => $this->checkMailQueue(),
                    'reverb' => $this->checkReverb(),
                    'rooms' => app(MediaServerCheck::class)->problem(),
                    'media' => MediaCheck::problem(),
                    'storage' => StorageCheck::problem(),
                    'removals' => $this->checkRemovals(),
                    'plans' => PlansCheck::problem(),
                    'backups' => BackupsCheck::problem(),
                    default => $this->checkScheduler(),
                };
            } catch (Throwable $exception) {
                $problem = $exception->getMessage();
            }

            $status = match (true) {
                $problem === null => 'ok',
                $isFullRun && in_array($name, self::BESIDE_THE_APPLICATION, true) => 'warn',
                default => 'fail',
            };
            $results[] = ['name' => $name, 'status' => $status, 'problem' => $problem];
        }

        $isHealthy = ! in_array('fail', array_column($results, 'status'), true);
        $this->report($results, $notChecked, $isHealthy);

        return $isHealthy ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array{name: string, status: 'ok'|'warn'|'fail', problem: string|null}>  $results
     * @param  list<string>  $notChecked  Why a check that was asked by its name did not run
     */
    private function report(array $results, array $notChecked, bool $isHealthy): void
    {
        if ($this->option('json') === true) {
            $this->line(json_encode(['healthy' => $isHealthy, 'checks' => $results], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

            return;
        }

        foreach ($notChecked as $words) {
            $this->line($words);
        }
        foreach ($results as ['name' => $name, 'status' => $status, 'problem' => $problem]) {
            $this->line(str_pad(strtoupper($status), 4).' '.$name.($problem === null ? '' : ': '.$problem));
        }
    }

    /**
     * Each check returns the problem, or null when it passes. This one passes or throws
     */
    private function checkDatabase(): null
    {
        DB::select('select 1');

        return null;
    }

    private function checkMigrations(): ?string
    {
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return 'the migrations table does not exist: run php artisan migrate';
        }

        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);
        $pending = array_diff(array_keys($files), $migrator->getRepository()->getRan());
        if ($pending === []) {
            return null;
        }

        return count($pending).' migration(s) not run: '.implode(', ', array_slice($pending, 0, 5));
    }

    private function checkCache(): ?string
    {
        $key = 'health:'.Str::random(16);
        Cache::put($key, 'ok', 10);
        $value = Cache::get($key);
        Cache::forget($key);

        return $value === 'ok' ? null : 'the cache store did not return the value that was just written';
    }

    private function checkQueue(): null
    {
        Queue::connection()->size();

        return null;
    }

    /**
     * With the database driver: a job of the mail queue that is not reserved and could run for longer than
     * Constants::MAIL_QUEUE_STALE_MINUTES, while no worker ended a job of that queue in the same time, means that no worker
     * reads the queue. A job that the rate limiter released waits for a time in the future, so it does not count. A long
     * backlog behind the rate limit is not a failure: the worker ends jobs all the time (`MailWorkerActivity`). Another
     * driver passes: it is not checked
     */
    private function checkMailQueue(): ?string
    {
        $queue = MailSettings::queue();
        $waiting = self::jobs()?->where('queue', $queue)
            ->whereNull('reserved_at')
            ->where('available_at', '<', now()->subMinutes(Constants::MAIL_QUEUE_STALE_MINUTES)->getTimestamp())
            ->count() ?? 0;

        if ($waiting === 0) {
            return null;
        }

        $lastJobEndedAt = MailWorkerActivity::lastAt();
        if ($lastJobEndedAt !== null && $lastJobEndedAt->greaterThan(now()->subMinutes(Constants::MAIL_QUEUE_STALE_MINUTES))) {
            return null;
        }

        return $waiting.' job(s) of the queue '.$queue.' wait for more than '.Constants::MAIL_QUEUE_STALE_MINUTES.' minutes: is the mail worker running?';
    }

    /**
     * A line that was tried twice waits for the disk. Another driver of the queue passes: it is not checked
     */
    private function checkRemovals(): ?string
    {
        $waiting = self::jobs()?->where('payload', 'like', '%WriteRemoval%')->where('attempts', '>', 1)->count() ?? 0;
        $problems = array_filter([
            ApplyRemovals::problem(),
            $waiting === 0 ? null : "{$waiting} line(s) of the list of removals wait to be written, so what people delete now can come back with a restore. The log has the reason. Look at the free space of the disk.",
        ]);

        return $problems === [] ? null : implode(' ', $problems);
    }

    /**
     * The jobs that wait or run. Null: the queue is not in the database
     */
    private static function jobs(): ?Builder
    {
        $connection = config()->string('queue.default');
        if (config('queue.connections.'.$connection.'.driver') !== 'database') {
            return null;
        }

        $table = config('queue.connections.'.$connection.'.table');
        $database = config('queue.connections.'.$connection.'.connection');

        return DB::connection(is_string($database) && $database !== '' ? $database : null)->table(is_string($table) && $table !== '' ? $table : 'jobs');
    }

    private function checkReverb(): ?string
    {
        if (config()->string('broadcasting.default') !== 'reverb') {
            return null;
        }

        $url = config()->string('health.reverb_url');
        if ($url === '') {
            // The port comes from the environment, so it can be a numeric string
            $port = config('reverb.servers.reverb.port');
            $url = 'http://127.0.0.1:'.(is_numeric($port) ? (int) $port : 8080).'/up';
        }

        $response = Http::timeout(3)->get($url);

        return $response->serverError() ? "Reverb answered with status {$response->status()}" : null;
    }

    /**
     * The scheduler says that it runs at its start and each minute after it (SchedulerActivity)
     */
    private function checkScheduler(): ?string
    {
        $last = SchedulerActivity::lastAt();
        if ($last !== null && $last->greaterThan(now()->subMinutes(Constants::SCHEDULER_STALE_MINUTES))) {
            return null;
        }

        return 'no scheduled task ran for more than '.Constants::SCHEDULER_STALE_MINUTES.' minutes'.($last === null ? '' : ' (the last one: '.$last->toIso8601ZuluString().')').': is the scheduler running?';
    }
}
