<?php

use App\ApiRoutes;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Jobs\TellThatSomebodyIsOut;
use App\Models\ChatMessage;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\NotificationSpaceLevel;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmsThatGo;
use App\Support\Rooms\OwnRecordings;
use App\Support\Rooms\RecordingParts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * Each person knows their part in the film (#1941, ADR 0104 point 20): who hears that somebody went out of a replay, and what a person who was
 * there reads about themselves in it. Our server says nothing that it does not know.
 */

beforeEach(function () {
    Storage::fake('replays');
    $this->recording = filmsSetUp($this, 'member', 'other', 'moderator');
    $this->event->update(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
});

const YPF_OUT = 'A person went out of the replay of X. Delete each copy that you downloaded';
const YPF_GOES = 'A person went out of the replay of X, so it will be deleted';
const YPF_TAKEN = 'The people who run this event or this site took you out of the replay of X';

/** The film of the recordings of this moment, made and stored */
function ypfMake(bool $isPublished = true): Replay
{
    for ($turn = 0; $turn < 4; $turn++) {
        test()->travel(1)->minutes();
        test()->artisan('rooms:settle')->assertSuccessful();
        Replay::query()->where('state', KnowiiReplayState::Making)->get()->each(static fn (Replay $film) => test()->films->done($film->cuid));
        app(FinishesFilms::class)->finish();
    }
    $film = Replay::query()->sole();
    expect($film->state)->toBe(KnowiiReplayState::Ready);
    $isPublished && $film->published_at === null ? app(SavesReplays::class)->save(test()->c['owner']->fresh(), test()->event->fresh(), ['published' => true]) : null;

    return $film->refresh();
}

/** @param  ?list<string>  $abilities  Of a token. Null: the session of the browser */
function ypfCall(string $method, string $path, string $reader, array $more = [], array $input = [], ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $user = User::query()->findOrFail(test()->c[$reader]->id);
    $abilities === null ? test()->actingAs($user) : Sanctum::actingAs($user, $abilities);
    $event = test()->event;

    return test()->json($method, '/'.ltrim(ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid, ...$more]), '/'), $input);
}

/** A new member */
function ypfJoins(string $name): void
{
    test()->c = [...test()->c, $name => User::factory()->withUserProfile()->create()];
    test()->c['community']->users()->attach(test()->c[$name], ['role' => 'member']);
}

/** A yes to the recording, and nothing that this person sent */
function ypfYes(string $name, Recording $recording): void
{
    RecordingPerson::query()->forceCreate(['community_id' => $recording->community_id, 'recording_id' => $recording->id, 'user_id' => test()->c[$name]->id, 'agreed_at' => now(), 'notice_version' => 'v1', 'first_list' => 1, 'last_list' => 3]);
}

/** This person takes themselves out, or with a `$by`, somebody of the team takes them out */
function ypfOut(string $person, ?string $by = null): void
{
    ($by === null ? ypfCall('DELETE', ApiRoutes::USER_RECORDING, $person)
        : ypfCall('DELETE', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_PERSON, $by, [ApiRoutes::PARAM_USER_CUID => test()->c[$person]->cuid]))->assertOk();
}

/**
 * The bell of each person: what it says about this event
 *
 * @return array<string, list<string>>
 */
function ypfBells(string ...$kinds): array
{
    $bells = [];
    foreach (array_keys(array_filter(test()->c, static fn (mixed $one): bool => $one instanceof User && $one->exists)) as $reader) {
        $lines = array_filter(ypfCall('GET', ApiRoutes::NOTIFICATIONS, $reader)->assertOk()->json('data'), static fn (array $line): bool => in_array($line['kind'], $kinds === [] ? ['event_recording', 'replay_out', 'replay_gone'] : $kinds, true));
        $bells[$reader] = array_map(static fn (array $line): string => str_replace(["\u{2068}", "\u{2069}", test()->event->title], ['', '', 'X'], (string) $line['message']), $lines);
        sort($bells[$reader]);
    }

    return array_filter($bells);
}

/** What this person reads about themselves: on the page of the event, and in their profile */
function ypfMine(string $reader): ?array
{
    return ypfCall('GET', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, $reader)->assertOk()->json('data.mine');
}

function ypfRow(string $reader): ?array
{
    return ypfCall('GET', ApiRoutes::USER_RECORDINGS, $reader)->assertOk()->json('data.0');
}

// Somebody went out
// ---------------------------------------------------------------------------------------------------------------------

test('everybody who can publish a replay hears that somebody took themselves out, in one line until they read it, and never who', function () {
    Mail::fake();
    recordedSession($this->event, 'host');
    ypfMake();
    Notification::query()->delete();
    ypfOut('other');
    $all = ['host' => [YPF_OUT], 'owner' => [YPF_OUT], 'admin' => [YPF_OUT]];
    expect(ypfBells())->toEqual($all);
    $first = Notification::query()->pluck('id', 'user_id');
    $line = ypfCall('GET', ApiRoutes::NOTIFICATIONS, 'host')->json('data.0');
    expect($line)->toMatchArray(['level' => 1, 'goes_at' => null])->and($line['target']['event_slug'])->toBe($this->event->slug)
        ->and(json_encode($line))->not->toContain($this->c['other']->cuid)->not->toContain($this->c['other']->name);

    // While it is made again. Only the host read the first line
    Notification::query()->where('user_id', $this->c['host']->id)->update(['read_at' => now()]);
    $this->travel(5)->seconds();
    ypfOut('member');
    $second = Notification::query()->pluck('id', 'user_id');
    expect(ypfBells())->toEqual($all)->and($second[$this->c['host']->id])->not->toBe($first[$this->c['host']->id])
        ->and($second->except($this->c['host']->id)->all())->toBe($first->except($this->c['host']->id)->all());

    // The third person, and a second press: nothing new. It asks for no decision, so no change of the replay takes it away
    ypfOut('moderator');
    Notification::query()->update(['read_at' => now()]);
    $this->travel(5)->seconds();
    ypfOut('moderator');
    expect(Notification::query()->whereNull('read_at')->exists())->toBeFalse();
    Notification::query()->update(['read_at' => null]);
    ypfMake();
    expect(Notification::query()->where('dedupe_key', 'like', 'event\_recording:out:%')->pluck('id', 'user_id')->all())->toBe($second->all());
    ypfCall('DELETE', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, 'owner')->assertNoContent();
    expect(ypfBells())->toEqual($all);
    Mail::assertNothingQueued();

    // Whoever does not run the event any more has no copy to delete from now on
    $this->c['community']->users()->updateExistingPivot($this->c['admin']->id, ['role' => 'member']);
    expect(ypfBells())->toEqual(['host' => [YPF_OUT], 'owner' => [YPF_OUT]]);
});

test('nobody hears it of a replay that the team could not download, or from the person themselves', function () {
    // No film yet: there is no copy
    ypfOut('other');
    expect(ypfBells())->toEqual([]);

    $this->event->update(['host_id' => $this->c['member']->id]);
    NotificationSpaceLevel::query()->create(['user_id' => $this->c['owner']->id, 'space_id' => $this->space->id, 'level' => 'none']);
    ypfMake();
    Notification::query()->delete();
    ypfOut('member');
    expect(ypfBells())->toEqual(['admin' => [YPF_OUT]]);
});

test('whoever reads that the film goes does not read a second line about the same person', function () {
    Mail::fake();
    $film = ypfMake();
    Notification::query()->delete();
    $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    ypfOut('other');
    expect($film->refresh()->goes_at)->not->toBeNull()->and(ypfBells())->toEqual(['host' => [YPF_GOES], 'owner' => [YPF_OUT], 'admin' => [YPF_OUT]]);
    // The next one changes nothing about its day, so this is the news for the host
    ypfOut('member');
    expect(ypfBells())->toEqual(['host' => [YPF_GOES, YPF_OUT], 'owner' => [YPF_OUT], 'admin' => [YPF_OUT]])
        // The day is on the line about the film alone
        ->and(array_filter(array_column(ypfCall('GET', ApiRoutes::NOTIFICATIONS, 'host')->json('data'), 'goes_at', 'message')))->toHaveCount(1);
});

test('an account that goes with "Take me out" is the same news, and it stays when the account is gone', function () {
    recordedSession($this->event, 'host');
    ypfMake();
    Notification::query()->delete();
    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password', 'replays' => 'take_out']);
    $this->c = array_diff_key($this->c, ['other' => true]);
    expect(ypfBells())->toEqual(['host' => [YPF_OUT], 'owner' => [YPF_OUT], 'admin' => [YPF_OUT]]);
});

test('everybody else who can publish a replay hears that one of them took a person out, whoever did it', function () {
    Mail::fake();
    recordedSession($this->event, 'host');
    ypfMake();
    Notification::query()->delete();
    $of = static fn (string ...$team): array => array_fill_keys($team, [YPF_OUT]);
    ypfOut('other', by: 'host');
    expect(ypfBells())->toEqual([...$of('owner', 'admin'), 'other' => [YPF_TAKEN]]);
    $line = json_encode(ypfCall('GET', ApiRoutes::NOTIFICATIONS, 'owner')->json('data.0'));
    expect($line)->not->toContain($this->c['other']->cuid)->not->toContain($this->c['other']->name)->not->toContain($this->c['host']->name);
    // The same line for both acts: it waits, and only whoever did not act before hears of the next one
    $waits = Notification::query()->whereIn('user_id', [$this->c['owner']->id, $this->c['admin']->id])->pluck('id')->all();
    $this->travel(5)->seconds();
    ypfOut('member');
    expect(ypfBells())->toEqual([...$of('host', 'owner', 'admin'), 'other' => [YPF_TAKEN]])->and(Notification::query()->whereKey($waits)->count())->toBe(2);

    // Somebody of the team is taken out: one line, about themselves. And nobody hears what they did themselves
    Notification::query()->delete();
    ypfMake();
    Notification::query()->delete();
    NotificationSpaceLevel::query()->create(['user_id' => $this->c['admin']->id, 'space_id' => $this->space->id, 'level' => 'none']);
    ypfOut('host', by: 'owner');
    expect(ypfBells())->toEqual(['host' => [YPF_TAKEN]]);
    Notification::query()->delete();
    $this->event->update(['host_id' => $this->c['moderator']->id]);
    ypfOut('moderator', by: 'moderator');
    expect(ypfBells())->toEqual($of('owner'));
    Mail::assertNothingQueued();
});

test('everybody who can publish a replay hears that the operator took a person out', function () {
    ypfMake();
    Notification::query()->delete();
    app(TakesPeopleOut::class)->takeOutFor($this->c['other']->fresh(), $this->event->fresh());
    expect(ypfBells())->toEqual(['host' => [YPF_OUT], 'owner' => [YPF_OUT], 'admin' => [YPF_OUT], 'other' => [YPF_TAKEN]]);
});

test('after a restore everybody hears again what the older database does not know any more', function () {
    ypfMake();
    Notification::query()->delete();
    // The list of removals does not say who of the team did it
    $at = CarbonImmutable::now()->addMinute();
    $again = fn (string $person, bool $isByTeam) => app(TakesPeopleOut::class)->takeOutAgain($this->c[$person]->fresh(), $this->event->fresh(), $at, $isByTeam);
    $again('other', true);
    $all = ['host' => [YPF_OUT], 'owner' => [YPF_OUT], 'admin' => [YPF_OUT], 'other' => [YPF_TAKEN]];
    expect(ypfBells())->toEqual($all);
    Notification::query()->update(['read_at' => now()]);
    $this->travel(5)->seconds();
    $again('other', true);
    expect(Notification::query()->whereNull('read_at')->exists())->toBeFalse();
    $again('member', false);
    expect(Notification::query()->whereNull('read_at')->pluck('user_id')->all())->toEqualCanonicalizing([$this->c['host']->id, $this->c['owner']->id, $this->c['admin']->id]);
});

test('a line that nobody opened before the list folded it away hides no later act', function (string $line) {
    ypfMake();
    Notification::query()->delete();
    $line === 'of the team' ? ypfOut('other') : ypfOut('other', by: 'host');
    $reader = $line === 'of the team' ? 'owner' : 'other';
    $first = Notification::query()->where('user_id', $this->c[$reader]->id)->sole()->id;
    foreach ([13 => true, 2 => false] as $days => $isSame) {
        $this->travel($days)->days();
        // Another person, or the same one who was in a later part too
        $line === 'of the team' ? ypfOut($days === 13 ? 'member' : 'moderator') : null;
        $line === 'of the team' || TellThatSomebodyIsOut::dispatchSync($this->event->id, $this->c['other']->id, $this->c['owner']->id, true, false);
        expect(Notification::query()->where('user_id', $this->c[$reader]->id)->where('dedupe_key', 'like', $line === 'of the team' ? '%:out:%' : 'replay_out%')->sole()->id === $first)->toBe($isSame);
    }
})->with(['of the team', 'of the person']);

test('a person whom the team takes out hears it one time', function () {
    Mail::fake();
    ypfMake();
    Notification::query()->delete();
    // It is about their own voice and picture, so the mute of the space holds nothing back
    NotificationSpaceLevel::query()->create(['user_id' => $this->c['other']->id, 'space_id' => $this->space->id, 'level' => 'none']);
    ypfOut('other', by: 'host');
    ypfOut('other', by: 'owner');
    expect(ypfBells('replay_out'))->toEqual(['other' => [YPF_TAKEN]]);
    $line = ypfCall('GET', ApiRoutes::NOTIFICATIONS, 'other')->json('data.0');
    expect($line)->toMatchArray(['kind' => 'replay_out', 'level' => 0, 'reason' => 'went_out', 'excerpt' => '', 'event_ends_at' => null])
        ->and($line['space']['cuid'])->toBe($this->space->cuid)->and($line['target']['event_slug'])->toBe($this->event->slug);
    Mail::assertNothingQueued();
    // The catch-up says the kind too: it alone says where the line leads to without the event
    expect(ypfCall('GET', ApiRoutes::COMMUNITY_CATCH_UP, 'other', input: ['since' => now()->subDays(8)->toDateString()])->assertOk()->json('data.lines.*.notification_kind'))->toContain('replay_out');
    // A mute after the act takes the other open lines of the space away
    app(PrunesNotifications::class)->forMutedSpace($this->c['other'], $this->space);
    $day = Notification::query()->where('user_id', $this->c['other']->id)->sole()->updated_at;
    $this->travel(1)->days();

    // Without access to the event, before the act or after it, the line stays and leads to their list of recordings
    $this->c['community']->users()->detach($this->c['member']);
    ypfOut('member', by: 'host');
    expect(Notification::query()->where('user_id', $this->c['member']->id)->sole()->space_id)->toBeNull();
    $this->c['community']->users()->detach($this->c['other']);
    foreach (['member', 'other'] as $away) {
        expect(ypfBells()[$away])->toBe([YPF_TAKEN])->and(ypfCall('GET', ApiRoutes::NOTIFICATIONS, $away)->json('data.0.space'))->toBeNull();
    }
    // It is no news a second time: its day stays
    expect(Notification::query()->where('user_id', $this->c['other']->id)->sole()->updated_at->equalTo($day))->toBeTrue();

    // It is in their export, and it goes with the account
    $zip = new ZipArchive;
    $zip->open(app(ExportsUsers::class)->export($this->c['member']->fresh()));
    expect(json_decode((string) $zip->getFromName('activity.json'), true)['notifications'])->toHaveCount(1)->{0}->toMatchArray(['kind' => 'replay_out', 'event' => $this->event->cuid]);
    app(DeletesAccounts::class)->delete($this->c['member']->fresh(), ['password' => 'password']);
    expect(Notification::query()->where('kind', 'replay_out')->pluck('user_id')->all())->toBe([$this->c['other']->id]);
});

test('whoever told the host and is taken out has the answer, and the rest of the team hears of the act', function (string $person) {
    $film = ypfMake();
    ypfJoins('guest');
    ypfCall('POST', ApiRoutes::USER_RECORDING_REQUESTS, 'guest')->assertOk();
    // They said yes to a later part, and that film is the replay by now
    ypfYes('guest', $this->recording);
    $film->people()->create(['user_id' => $this->c['guest']->id]);
    Notification::query()->delete();
    ypfCall('PATCH', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_REQUEST, 'host', [ApiRoutes::PARAM_REPLAY_REQUEST => ReplayRequest::query()->sole()->cuid], ['answer' => 'taken_out', 'person' => $this->c[$person]->cuid])->assertOk();
    expect(ypfBells())->toEqual(['owner' => [YPF_OUT], 'admin' => [YPF_OUT], ...$person === 'guest' ? [] : [$person => [YPF_TAKEN]]])->and(ypfMine('guest')['request']['answer'])->toBe('taken_out');
})->with(['the one who asked' => 'guest', 'somebody else whose camera had them' => 'other']);

test('the message is written with the act, and a job that runs again writes no second one', function () {
    ypfMake();
    Notification::query()->delete();
    Queue::fake([TellThatSomebodyIsOut::class]);
    ypfOut('other', by: 'host');
    /** @var TellThatSomebodyIsOut $job */
    $job = Queue::pushed(TellThatSomebodyIsOut::class)->sole();
    expect($job->afterCommit)->toBeFalse();
    $this->travel(3)->seconds();
    $job->handle();
    Notification::query()->update(['read_at' => now()]);
    $this->travel(3)->seconds();
    $job->handle();
    expect(Notification::query()->count())->toBe(3)->and(Notification::query()->whereNull('read_at')->exists())->toBeFalse();
});

// The own part
// ---------------------------------------------------------------------------------------------------------------------

test('a person who was there reads whether they are in the replay, and our server says nothing that it does not know', function () {
    $second = recordedSession($this->event, 'host');
    recordedSession($this->event, 'other');
    array_map(ypfJoins(...), ['silent', 'mute', 'early', 'writer', 'guest', 'later', 'no', 'broken']);
    // They said yes, had no camera and never spoke. Nothing of them is stored, so their yes goes with the check of the files
    array_map(static fn (string $name) => ypfYes($name, $second), ['silent', 'mute']);
    EventAnswer::factory()->to($this->event)->of($this->c['silent'])->yes()->create();
    RecordingParts::check($second);
    // In the room before the recording began, or with a no to it: all that we have is the Yes to the event
    EventAnswer::factory()->to($this->event)->of($this->c['early'])->yes()->create();
    ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['writer']->id]);
    EventAnswer::factory()->to($this->event)->of($this->c['later'])->replay()->create();
    EventAnswer::factory()->to($this->event)->of($this->c['no'])->no()->create();
    EventAnswer::factory()->to($this->event)->of($this->c['other'])->yes()->create();
    ypfMake();
    // What they sent was no use for the film
    ypfYes('broken', $second);

    $part = static fn (string $name): array => [ypfMine($name)['in_the_replay'] ?? null, ypfMine($name)['left_out'] ?? null];
    // In two parts of three, and in one
    expect($part('other'))->toBe([true, false])->and($part('member'))->toBe([true, false])
        ->and($part('broken'))->toBe([false, true])->and(ypfRow('broken'))->toMatchArray(['left_out' => true, 'replay' => 'published']);
    foreach (['silent' => true, 'early' => true, 'writer' => true, 'mute' => false, 'guest' => false, 'later' => false, 'no' => false] as $name => $isKnown) {
        expect($part($name))->toBe([false, $isKnown])->and(ypfMine($name)['can_ask'])->toBeTrue()->and(ypfRow($name))->toBeNull();
    }
    // The line that says that the replay is ready. Nobody but this person reads it
    $line = static fn (string $name, string $level = '2'): mixed => collect(ypfCall('GET', ApiRoutes::NOTIFICATIONS.'?level='.$level, $name)->json('data'))->whereIn('kind', ['event_replay', 'event_replay_yes'])->sole()['in_the_replay'];
    expect($line('other'))->toBeTrue()->and($line('early'))->toBeFalse()->and($line('later', '1'))->toBeNull();
    $catchUp = static fn (string $name): array => ypfCall('GET', ApiRoutes::COMMUNITY_CATCH_UP, $name, input: ['since' => now()->subDays(8)->toDateString()])->assertOk()->json('data.lines.*.in_the_replay');
    $ofLater = Notification::query()->where('user_id', $this->c['later']->id)->sole();
    expect($catchUp('later'))->toBe([null]);
    EventAnswer::query()->where('user_id', $this->c['later']->id)->update(['answer' => 'yes']);
    expect($catchUp('later'))->toBe([false])->and($ofLater->refresh()->kind->value)->toBe('event_replay');

    // At that moment: after they went out it is another sentence, and a link has nobody that we know
    ypfOut('other');
    expect($line('other'))->toBeNull()->and(ypfMine('other'))->toMatchArray(['left_out' => false, 'in_the_replay' => false])->and(ypfMine('early'))->toMatchArray(['left_out' => true]);
    ypfMake();
    expect($line('other'))->toBeFalse()->and(ypfMine('other'))->toMatchArray(['left_out' => false, 'replay' => 'published']);
    ypfCall('DELETE', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, 'host')->assertNoContent();
    expect(ypfMine('early'))->toBeNull();
    ypfCall('PATCH', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, 'host', input: ['url' => 'https://example.com/talk', 'published' => true])->assertOk();
    expect(ypfMine('early')['left_out'] ?? null)->not->toBeTrue()->and(OwnRecordings::partsIn($this->c['early'], new Collection([$this->event->fresh()])))->toBe([]);
});

test('nobody learns from their own part that a film waits for the team', function () {
    EventAnswer::factory()->to($this->event)->of($this->c['admin'])->yes()->create();
    ypfJoins('early');
    EventAnswer::factory()->to($this->event)->of($this->c['early'])->yes()->create();
    ypfMake(false);
    expect(ypfMine('early'))->toBeNull()->and(ypfMine('admin'))->toMatchArray(['left_out' => true]);
    app(SavesReplays::class)->save($this->c['host']->fresh(), $this->event->fresh(), ['published' => true]);
    expect(ypfMine('early'))->toMatchArray(['left_out' => true])
        // A token that may not read the own account reads nothing about the person
        ->and(ypfCall('GET', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, 'early', abilities: ['events:read'])->assertOk()->json('data.mine'))->toBeNull();
});

test('while a replay is made again, whoever stays in it reads that they are in the new one', function () {
    ypfMake();
    ypfJoins('silent');
    expect(ypfMine('member')['stays_in_it'])->toBeFalse();
    ypfOut('other');
    // A yes that counts, and nothing of them in the film
    ypfYes('silent', $this->recording);
    expect(ypfMine('silent'))->toMatchArray(['stays_in_it' => false, 'left_out' => false]);
    foreach ([ypfMine(...), ypfRow(...)] as $read) {
        expect($read('member'))->toMatchArray(['stays_in_it' => true, 'is_alone' => false, 'left_out' => false])->and($read('other')['stays_in_it'])->toBeFalse();
    }
    // Whoever went out and says yes in a later session: that one is not in the film that is made again
    $this->travel(5)->seconds();
    recordedSession($this->event, 'other');
    foreach ([ypfMine('other'), ypfRow('other')] as $own) {
        expect($own)->toMatchArray(['stays_in_it' => false, 'in_the_replay' => false, 'left_out' => false, 'taken_out_at' => null]);
    }
    ypfOut('moderator');
    // Nobody else is in the new one: after them, there is none
    expect(ypfMine('member'))->toMatchArray(['stays_in_it' => true, 'is_alone' => true]);
    Replay::query()->sole()->update(['tries' => FilmMaking::TRIES - 1]);
    FilmMaking::failed(Replay::query()->sole());
    expect(ypfRow('member')['stays_in_it'])->toBeFalse();
});

test('whoever runs the event and stays in a film that nobody published reads it on the page too', function () {
    $this->event->update(['host_id' => $this->c['member']->id]);
    ypfMake(false);
    ypfOut('other');
    expect(ypfMine('member'))->toMatchArray(['stays_in_it' => true])->and(ypfMine('moderator'))->toBeNull();
});

test('a replay that is deleted is deleted for each person who was in it, and the open page of who went out follows', function (bool $isPublished, bool $isKept) {
    Mail::fake();
    ypfMake($isPublished);
    $isKept && RecordingParts::deleteFolder($this->recording->cuid);
    ypfOut('other');
    expect(ypfMine('other'))->toMatchArray(['replay' => 'not_published', 'kept_by_team' => $isKept]);
    Event::fake([ReplayChanged::class]);
    $isTold = fn (ReplayChanged $event): bool => in_array($this->c['other']->cuid, $event->userCuids, true);
    // A film that comes back to the team is news for the team alone
    $isKept || ypfMake(false);
    Event::assertNotDispatched(ReplayChanged::class, $isTold);
    ypfCall('DELETE', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, 'host')->assertNoContent();
    Event::assertDispatched(ReplayChanged::class, fn (ReplayChanged $event): bool => $isTold($event) && ! in_array($this->c['member']->cuid, $event->userCuids, true));

    // Our server does not know any more if there was a film that nobody published. And the page of the event says nothing about it to the others
    $says = $isPublished ? 'deleted' : 'none';
    expect(ypfMine('other'))->toMatchArray(['replay' => $says, 'kept_by_team' => false])->and(ypfRow('member'))->toMatchArray(['replay' => $says, 'files_deleted' => true])
        ->and(ypfMine('member')['replay'] ?? null)->toBe($isPublished ? 'deleted' : null);
})->with(['published before' => [true, true], 'never published' => [false, true], 'made again, and not published' => [false, false]]);

test('the open page of whoever went out hears nothing of a newer replay while the team keeps the one of before', function () {
    Mail::fake();
    ypfMake();
    RecordingParts::deleteFolder($this->recording->cuid);
    ypfOut('other');
    $this->recording->update(['size_bytes' => 0, 'parts_checked_at' => now(), 'parts_deleted_at' => now()]);
    expect(ypfMine('other'))->toMatchArray(['kept_by_team' => true]);
    $this->travel(5)->minutes();
    recordedSession($this->event, 'member');
    Event::fake([ReplayChanged::class]);
    ypfCall('POST', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, 'host')->assertSuccessful();
    Event::assertDispatched(ReplayChanged::class, fn (ReplayChanged $event): bool => in_array($this->c['host']->cuid, $event->userCuids, true));
    Event::assertNotDispatched(ReplayChanged::class, fn (ReplayChanged $event): bool => in_array($this->c['other']->cuid, $event->userCuids, true));
});

test('a film that nobody published and that is deleted is no replay for anybody', function (bool $isPublished) {
    Mail::fake();
    // Nothing of these two is in the film: what one of them sent was no use, and the other went out before it was made
    ypfJoins('broken');
    ypfOut('moderator');
    $film = ypfMake($isPublished);
    ypfYes('broken', $this->recording);
    expect($film->people()->pluck('user_id')->all())->toEqualCanonicalizing([$this->c['member']->id, $this->c['other']->id]);
    $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    $reads = static fn (): array => array_map(static fn (string $name): array => [ypfRow($name)['replay'], ypfMine($name)['replay'] ?? null], ['broken' => 'broken', 'moderator' => 'moderator', 'member' => 'member']);
    ypfOut('other');
    $this->travel(FilmsThatGo::DAYS)->days();
    FilmsThatGo::prune(false);
    expect($film->refresh()->failed_reason)->toBe(KnowiiFilmProblem::TakenOut)
        ->and($reads())->toBe($isPublished ? array_fill_keys(['broken', 'moderator', 'member'], ['deleted', 'deleted'])
            : ['broken' => ['none', null], 'moderator' => ['none', 'none'], 'member' => ['none', null]])
        // Whoever went out of it hears it in their own line, and never that another one was there
        ->and(ypfBells('replay_gone'))->toEqual(['other' => ['The replay of X that you were in is deleted']]);
})->with(['published before' => true, 'never published' => false]);

test('recordings that go on their day, without a replay, are no replay that was deleted', function () {
    ypfOut('other');
    Replay::query()->delete();
    // The host plans one, and no film is there yet
    expect(ypfMine('other'))->toBeNull();
    // A link was there before, and the recording still is
    $this->event->update(['replay_notified_at' => now()]);
    expect(ypfRow('member')['replay'])->toBe('none');
    $this->event->update(['replay_notified_at' => null]);
    $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    expect(ypfRow('member')['replay'])->toBe('none')->and(ypfRow('other')['replay'])->toBe('none');
});
