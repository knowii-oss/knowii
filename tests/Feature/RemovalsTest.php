<?php

use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiReplayAnswer;
use App\Enums\KnowiiReplaysOfAccount;
use App\Exceptions\BusinessException;
use App\Jobs\WriteRemoval;
use App\Models\RecordingPerson;
use App\Models\User;
use App\Support\Removals\RemovalLine;
use App\Support\Removals\RemovalList;
use App\Support\ServerUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * The list of what people deleted or took out, in files beside the database (#1941, ADR 0104, point 14), and the command of the operator for
 * a person who wrote to them. What the list does after a restore is in TakeMeOutTest.
 */

/**
 * @return array<string, mixed>
 */
function remFile(string $name): array
{
    return json_decode((string) Storage::disk(RemovalList::DISK)->get($name), true, flags: JSON_THROW_ON_ERROR);
}

test('a line has identifiers, a time and the choices, and no address and no name', function () {
    $this->travelTo('2026-12-29T10:00:00.123Z');
    $user = User::factory()->withUserProfile()->create(['name' => 'Blue Example', 'email' => 'blue@example.com']);
    $own = $user->ownedCommunities()->pluck('cuid')->all();
    app(DeletesAccounts::class)->delete($user->fresh(), ['delete_content' => true]);

    $file = "account-{$user->cuid}.json";
    expect(Storage::disk(RemovalList::DISK)->files())->toBe([$file])
        ->and(remFile($file))->toBe(['kind' => 'account', 'at' => '2026-12-29T10:00:00.123Z', 'id' => $user->cuid, 'with_content' => true, 'replays' => null, 'communities' => $own])
        ->and(fileperms(Storage::disk(RemovalList::DISK)->path($file)) & 0777)->toBe(0600);
});

test('each kind of line is read as it was written', function () {
    $this->travelTo('2026-12-29T10:00:00.123999Z');
    $lines = [
        // The oldest one is the first, whatever its name is
        RemovalLine::person('personperson', 'eventevent', now()->subSecond(), true),
        RemovalLine::account('accountaccount', true, KnowiiReplaysOfAccount::TakeOut, ['community1']),
        RemovalLine::replay('replayreplay'),
        RemovalLine::request('requestrequest', KnowiiReplayAnswer::NotInIt),
    ];
    array_map(RemovalList::write(...), array_reverse($lines));
    expect(RemovalList::read())->toEqual([$lines, []])->and($lines[0]->name())->toBe('person-personperson-eventevent-'.CarbonImmutable::parse('2026-12-29T09:59:59.123Z')->getTimestampMs().'.json');
});

test('a removal that is undone leaves no line, and a line that is there stays as it is', function () {
    $user = User::factory()->withUserProfile()->create();
    rescue(static fn () => DB::transaction(static function () use ($user): void {
        app(DeletesAccounts::class)->delete($user->fresh());
        throw new RuntimeException('Undone');
    }), report: false);
    expect($user->fresh())->not->toBeNull()->and(Storage::disk(RemovalList::DISK)->files())->toBe([]);

    // The queue has the job before the commit, or without one
    $job = (new WriteRemoval(RemovalLine::account($user->cuid, false, null, [])))->withFakeQueueInteractions();
    $job->handle();
    $job->assertReleased(60);
    expect(Storage::disk(RemovalList::DISK)->files())->toBe([]);

    RemovalList::write(RemovalLine::request('requestrequest', KnowiiReplayAnswer::TakenOut));
    (new WriteRemoval(RemovalLine::request('requestrequest', KnowiiReplayAnswer::NotInIt)))->handle();
    expect(RemovalList::read()[0])->toHaveCount(1)->{0}->answer->toBe(KnowiiReplayAnswer::TakenOut)
        // However long the disk refuses
        ->and((new WriteRemoval(RemovalLine::replay('replayreplay')))->tries)->toBe(0);
});

test('a file that says nothing holds no other one and not the start, and the operator hears it', function (string $broken) {
    $user = User::factory()->withUserProfile()->create();
    Storage::disk(RemovalList::DISK)->put('a-broken.json', $broken);
    // What a process that stopped left
    Storage::disk(RemovalList::DISK)->put('account-x.jsonAbC123', '');
    RemovalList::write(RemovalLine::account($user->cuid, false, null, []));

    expect(Artisan::call('app:health', ['--only' => 'removals']))->toBe(1)->and(Artisan::output())->toContain('Lines of the list of removals that are not done: 1, for example account-', 'Files of the list of removals that cannot be read: 1, for example a-broken.json');
    $this->artisan('removals:apply')->expectsOutputToContain('Files of the list that cannot be read: 1.')->assertSuccessful();
    expect($user->fresh())->toBeNull()->and(Artisan::call('app:health'))->toBeInt()->and(Artisan::output())->toContain('WARN removals: Files of the list of removals that cannot be read: 1');
})->with([
    'half a line' => '{"kind":"account","at":"2026-12-29T10:00:00.123Z","id":"acc', 'no object' => '"account"', 'nothing' => '',
    'another kind' => '{"kind":"other","at":"2026-12-29T10:00:00.123Z","id":"accountaccount"}',
    'no time' => '{"kind":"replay","at":"yesterday","id":"replayreplay"}',
    'an address' => '{"kind":"replay","at":"2026-12-29T10:00:00.123Z","id":"blue@example.com"}',
    'an account without its communities' => '{"kind":"account","at":"2026-12-29T10:00:00.123Z","id":"accountaccount","with_content":false}',
]);

test('a list that cannot be written is a problem before the restore, and root does not run the command', function () {
    $folder = Storage::disk(RemovalList::DISK)->path('');
    chmod($folder, 0500);
    $code = Artisan::call('app:health', ['--only' => 'removals']);
    chmod($folder, 0700);
    expect($code)->toBe(1)->and(Artisan::output())->toContain('The application cannot write in');

    // Files of another user: nobody knows what has to go, so the site does not open
    RemovalList::write(RemovalLine::replay('replayreplay'));
    chmod($folder.'/replay-replayreplay.json', 0000);
    $this->artisan('removals:apply')->expectsOutputToContain('so the site must not open')->assertFailed();
    expect(Artisan::call('app:health', ['--only' => 'removals']))->toBe(1)->and(Artisan::output())->toContain('cannot read a file in it');
    chmod($folder.'/replay-replayreplay.json', 0600);
    $this->artisan('removals:apply')->assertSuccessful();
    expect(static fn () => ServerUser::refuseRoot(0))->toThrow(BusinessException::class, 'not as root');
});

test('a line goes when no backup can hold what it is about any more', function () {
    config()->set('retention.backups', ['daily' => 7, 'weekly' => 4, 'monthly' => 12]);
    $this->travelTo('2026-01-10T10:00:00Z');
    RemovalList::write(RemovalLine::replay('replayreplay'));
    Storage::disk(RemovalList::DISK)->put('broken.json', '{');
    touch(Storage::disk(RemovalList::DISK)->path('broken.json'), now()->subMinute()->getTimestamp());
    $this->travelTo('2027-01-10T10:00:00Z');
    $this->artisan('retention:prune', ['--dry-run' => true])->assertSuccessful();
    expect(Storage::disk(RemovalList::DISK)->files())->toHaveCount(2);
    $this->artisan('retention:prune')->assertSuccessful();
    expect(Storage::disk(RemovalList::DISK)->files())->toBe(['replay-replayreplay.json']);
    $this->travel(1)->seconds();
    $this->artisan('retention:prune')->assertSuccessful();
    expect(Storage::disk(RemovalList::DISK)->files())->toBe([]);
});

test('the image does each line before the first page, and after the migrations', function () {
    $start = (string) file_get_contents(base_path('docker/production/entrypoint.sh'));
    $at = array_map(static fn (string $line): int|false => strpos($start, "\n{$line}"), ['set -eu', 'if [ "${MIGRATE_ON_START', '    php artisan migrate --force', '    php artisan removals:apply', 'exec "$@"']);
    expect($at)->not->toContain(false)->and($at)->toBe(array_values(collect($at)->sort()->all()));
});

test('the operator takes out a person who wrote to them, for the events that they name', function () {
    Storage::fake('replays');
    $recording = filmsSetUp($this, 'other');
    $this->event->update(['title' => 'The <b>talk</b>']);
    recordedSession($this->event, 'member');
    $email = $this->c['other']->email;
    $isOut = fn (string $who): bool => RecordingPerson::query()->where('user_id', $this->c[$who]->id)->whereNotNull('taken_out_at')->exists();

    $this->artisan('replays:take-out', ['email' => 'nobody@example.com'])->expectsOutput('No account has this address.')->assertFailed();
    $this->artisan('replays:take-out', ['email' => strtoupper($email)])->expectsOutputToContain($this->event->cuid)->expectsOutputToContain('Nothing was changed.')->assertSuccessful();
    $this->artisan('replays:take-out', ['email' => $email, '--event' => [$this->event->cuid, 'another']])->expectsOutputToContain('so nothing was changed: another')->assertFailed();
    expect($isOut('other'))->toBeFalse();

    $this->artisan('replays:take-out', ['email' => $email, '--event' => [$this->event->cuid]])->expectsOutputToContain('Out')->assertSuccessful();
    expect($isOut('other'))->toBeTrue()->and($isOut('member'))->toBeFalse()->and($recording->people()->sole()->taken_out_by_team)->toBeTrue();
    $this->artisan('replays:take-out', ['email' => $this->c['member']->email, '--all' => true])->assertSuccessful();
    expect($isOut('member'))->toBeTrue();
});
