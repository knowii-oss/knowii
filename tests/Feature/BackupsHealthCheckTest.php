<?php

use App\Constants;
use App\Mail\BackupAlert;
use App\Support\BackupsCheck;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
 * The line `backups` of `app:health`, and the task of each morning (#1182, ADR 0030). The script of the server writes the file that they read
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-31T07:00:00Z');
});

/**
 * @param  array<string, string|null>  $values
 */
function backupsSay(array $values): void
{
    Storage::disk('local')->put(BackupsCheck::FILE, (string) json_encode($values + ['since' => '2026-12-01T00:00:00Z', 'complete_at' => '2026-12-31T02:16:00Z', 'failed_at' => null, 'problem' => null]));
}

function backupsLine(): ?array
{
    Artisan::call('app:health', ['--json' => true]);

    return array_find(json_decode(Artisan::output(), true)['checks'], static fn (array $check): bool => $check['name'] === 'backups');
}

test('an instance without the script has no line, and nobody gets a mail', function () {
    Mail::fake();
    config(['mail.budget.alert_to' => 'ops@example.com']);

    expect(backupsLine())->toBeNull();
    $this->artisan('app:health', ['--only' => 'backups'])->expectsOutputToContain('does not use knowii-backup')->assertSuccessful();
    $this->artisan('backups:watch')->assertSuccessful();
    Mail::assertNothingOutgoing();
});

test('a snapshot of this night is good, and an old one, none or a failed run is a warning', function (array $said, ?string $problem) {
    backupsSay($said);

    expect(backupsLine())->toMatchArray(['status' => $problem === null ? 'ok' : 'warn'])->and((string) backupsLine()['problem'])->toContain((string) $problem);
    // Asked by its name, it fails as the others
    expect(Artisan::call('app:health', ['--only' => 'backups']))->toBe($problem === null ? 0 : 1);
})->with([
    'this night' => [[], null],
    'at the limit' => [['complete_at' => '2026-12-30T05:00:00Z'], null],
    'older than '.Constants::BACKUP_STALE_HOURS.' hours' => [['complete_at' => '2026-12-30T04:59:59Z'], 'the newest whole snapshot is from 2026-12-30T04:59:59Z'],
    'the first night did not come yet' => [['complete_at' => null, 'since' => '2026-12-30T18:00:00Z'], null],
    'no snapshot since the start' => [['complete_at' => null], 'no whole snapshot since the start of the backups at 2026-12-01T00:00:00Z'],
    'a failed run' => [['failed_at' => '2026-12-31T02:16:00Z', 'problem' => 'the dump of the database failed'], 'the dump of the database failed. Look at: journalctl'],
    'a time that is none' => [['complete_at' => 'yesterday or so'], 'cannot be read'],
]);

test('a file that cannot be read is a warning', function () {
    Storage::disk('local')->put(BackupsCheck::FILE, '{"complete_at": ');

    expect(backupsLine())->toMatchArray(['status' => 'warn'])->and(backupsLine()['problem'])->toContain('cannot be read');
});

test('each morning the operator hears of a problem, and only then', function () {
    Mail::fake();
    config(['mail.budget.alert_to' => 'ops@example.com, not-an-address,second@example.com']);
    backupsSay([]);
    $this->artisan('backups:watch')->assertSuccessful();
    Mail::assertNothingOutgoing();

    backupsSay(['problem' => 'the storage does not answer', 'failed_at' => '2026-12-31T02:16:00Z']);
    $this->artisan('backups:watch')->assertFailed();
    Mail::assertQueuedCount(2);
    Mail::assertQueued(BackupAlert::class, static fn (BackupAlert $mail): bool => $mail->hasTo('second@example.com') && str_contains($mail->problem, 'the storage does not answer'));

    $event = collect(app(Schedule::class)->events())->sole(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'backups:watch'));
    expect($event->expression)->toBe('0 7 * * *')->and($event->onOneServer)->toBeTrue();
});
