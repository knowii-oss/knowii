<?php

use App\Constants;
use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderRefusal;
use App\Enums\KnowiiRecordingEnd;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRejectedException;
use App\Jobs\EndRooms;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RecorderList;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomAnswers;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomSessions;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * Who may be stored of a live room (#1939, ADR 0095 and 0101): only a person who said yes, for the place that they have, to the notice of
 * today. The recorder confirms each no. Nobody else reads an answer.
 */

beforeEach(function () {
    Sleep::fake();
    $this->session = recordingSetUp($this, 'host', 'member', 'other');
});

test('only a yes is in the list, after its proof is written', function () {
    $proofs = null;
    recordingAnswer('host', false)->assertOk()->assertJsonPath('data.in_recording', false);
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', null);
    $recording = recordingRuns();

    expect(recordedPeople())->toBe(['member']);
    [, , $number, $people] = array_last(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people'));
    expect($people)->toHaveCount(1)
        ->and([$people[0]->microphone, $people[0]->camera, $people[0]->screens])->toBe([true, true, []]);

    // The next yes: at the moment when its list arrives, the proof with this number is there
    $this->recorder->before('people', function () use (&$proofs, $recording): void {
        $proofs = RecorderList::proofsOf($recording);
    });
    recordingAnswer('other', true)->assertOk()->assertJsonPath('data.in_recording', true);
    $list = array_last($this->recorder->calls);
    expect(recordedPeople())->toBe(['member', 'other'])
        ->and(array_map(fn (string $name): bool => RecorderList::isProven($proofs, $this->c[$name]->cuid, $list[2]), ['member', 'other', 'host']))->toBe([true, true, false])
        ->and($number)->toBeLessThan($list[2]);

    $yes = RecordingPerson::query()->where('user_id', $this->c['other']->id)->sole();
    expect($yes->notice_version)->toBe(RecordingNotice::version())->and($yes->agreed_at->equalTo(now()->startOfMillisecond()))->toBeTrue()
        // The no of the host is in no table
        ->and(RecordingPerson::query()->pluck('user_id')->unique()->values()->all())->toEqualCanonicalizing([$this->c['member']->id, $this->c['other']->id]);
});

test('a no is confirmed by the recorder, and a yes after it begins a second proof', function (int $pause) {
    $recording = recordingRuns();
    $say = function (bool $isYes) use ($pause): int {
        $this->travel($pause)->milliseconds();
        recordingAnswer('member', $isYes)->assertOk()->assertJsonPath('data.in_recording', $isYes);
        expect(recordedPeople())->toBe($isYes ? ['member'] : []);

        return array_last($this->recorder->calls)[2];
    };
    $lists = [$say(true), $say(false), $say(true)];

    // The list between the two holds no yes
    $proofs = RecorderList::proofsOf($recording);
    expect(array_map(fn (int $list): bool => RecorderList::isProven($proofs, $this->c['member']->cuid, $list), $lists))->toBe([true, false, true])
        ->and($recording->people()->count())->toBe(2);
})->with(['some seconds between them' => 5000, 'all in one second' => 20]);

test('the highest number of a place counts, in whatever order the answers arrive', function () {
    recordingRuns();
    $say = fn (bool $isYes, int $number) => recordingAnswer('member', $isYes, ['number' => $number]);
    $say(true, 1)->assertOk();
    $say(false, 3)->assertOk();
    // The yes that was pressed before the no
    $say(true, 2)->assertConflict();
    expect(recordedPeople())->toBe([]);
    // A no that the page sends again
    $say(false, 3)->assertOk();
    $say(true, 4)->assertOk();
    // A no from before this yes confirms nothing
    $say(false, 3)->assertConflict();
    expect(recordedPeople())->toBe(['member']);
});

test('one number holds one answer: the first one that arrived', function () {
    recordingRuns();
    recordingAnswer('member', false, ['number' => 1])->assertOk();
    recordingAnswer('member', true, ['number' => 1])->assertConflict();

    expect(recordedPeople())->toBe([]);
});

test('a no that is written while a list is made is in the next one, and the older list does not come after it', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    // The list with the yes is on its way, and the no overtakes it
    $this->recorder->before('people', fn () => recordingAnswer('member', false)->assertOk());

    expect(fn () => RecorderList::send($recording, $this->session))->toThrow(RecorderException::class)
        ->and(recordedPeople())->toBe([]);
});

test('a no between the new recording and its first list is in the first list', function () {
    recordingAnswer('member', true)->assertOk();
    $this->recorder->before('start', fn () => recordingAnswer('member', false)->assertOk());

    recordingRuns();
    expect(recordedPeople())->toBe([]);
    foreach ($this->recorder->calls as [$call, , , $people]) {
        expect($people)->toBe([], $call);
    }
});

test('an answer belongs to one place', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $first = $this->places['member'];

    // The same page after a lost connection, with its yes: the next list has the new connection only
    recordingEnter('member', true, isAgain: true);
    expect($this->places['member'])->not->toBe($first);
    RoomSessions::settle($this->session->refresh());
    $people = array_last(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people'))[3];
    expect($people)->toHaveCount(1)
        ->and($people[0]->session)->toBe(array_find($this->media->people($this->session->room_name), fn ($person): bool => $person->identity === $this->c['member']->cuid)->session);

    // A second device without a yes: the first one is out before it comes in
    $this->media->calls = [];
    $place = roomCall('POST', '/place', 'member', ['device' => 'two', 'recorded' => false])->assertCreated();
    expect(recordedPeople())->toBe([]);
    // The first device is still in the room, and goes on with a new yes
    $this->numbers['member'] = 5;
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', true);
    // The second one comes in: the yes was for the first
    $this->media->join($place->json('data.token'));
    RoomSessions::settle($this->session->refresh());
    expect(recordedPeople())->toBe([]);
    // The first device is out of the room. Whatever it says, the second one is not recorded
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', false);
    expect(recordedPeople())->toBe([]);
    // The second one says yes, and from then on the first one is refused
    $first = $this->places['member'];
    $this->places['member'] = $place->json('data.id');
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', true);
    $this->places['member'] = $first;
    recordingAnswer('member', true)->assertConflict()->assertJsonPath('metadata.elsewhere', true);
    expect(recordedPeople())->toBe(['member']);
});

test('the time of a yes stays when the page comes back by itself, and a second device has its own', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $this->travel(30)->seconds();
    recordingEnter('member', true, isAgain: true);
    RoomSessions::settle($this->session->refresh());
    expect($recording->people()->count())->toBe(1);

    $this->travel(30)->seconds();
    recordingEnter('member', true);
    RoomSessions::settle($this->session->refresh());
    expect($recording->people()->count())->toBe(2);
});

test('after a cut nobody is asked twice, and the new connection is stored only when the newest list has it', function () {
    $recording = recordingRuns();
    $connection = fn (): string => array_find($this->media->people($this->session->room_name), fn ($one): bool => $one->identity === $this->c['member']->cuid)->session;
    $listed = fn (): array => array_column(array_last(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people'))[3], 'session');
    recordingAnswer('member', true)->assertOk();
    $first = $connection();
    expect($listed())->toBe([$first]);

    // The page comes back by itself, with the yes of before. The list still has the connection that is gone
    recordingEnter('member', true, isAgain: true);
    expect($connection())->not->toBe($first)->and($listed())->toBe([$first]);
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.recording.your_answer', true);
    RoomSessions::settle($this->session->refresh());
    expect($listed())->toBe([$connection()])->and($recording->people()->count())->toBe(1);

    // A no in the time of the next cut: it comes with the new place, and nothing of before counts any more
    $second = $connection();
    recordingEnter('member', false, isAgain: true);
    RoomSessions::settle($this->session->refresh());
    expect($connection())->not->toBe($second)->and($listed())->toBe([])->and(recordedPeople())->toBe([]);

    // Without a word the new connection is in no list, until its own answer
    recordingEnter('member', isAgain: true);
    RoomSessions::settle($this->session->refresh());
    expect($listed())->toBe([]);
    recordingAnswer('member', true)->assertOk();
    expect($listed())->toBe([$connection()])->and($recording->refresh()->ended_at)->toBeNull();
});

test('a page that comes back without a yes is let in, and asked again in the room', function (array $input) {
    recordingRuns();
    roomCall('POST', '/place', 'member', ['again' => true, 'device' => 'one', ...$input])->assertCreated();
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.recording.your_answer', null);
})->with([
    'nothing was said' => [[]],
    'a yes to other words' => [['recorded' => true, 'notice_version' => '0-30']],
]);

test('a person without the access is in no list', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $this->c['community']->users()->detach($this->c['member']);
    RoomSessions::settle($this->session->refresh());

    expect(recordedPeople())->toBe([]);
});

test('an account that is gone has no proof, and is in no list', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    expect(RecorderList::send($recording, $this->session->refresh())[1])->toBe([$this->c['member']->cuid]);

    // The connection and the answer are still there for a moment
    DB::table('users')->where('id', $this->c['member']->id)->delete();
    expect(RecorderList::send($recording, $this->session->refresh())[1])->toBe([])->and(recordedPeople())->toBe([]);
});

test('a person who was taken out of the room still takes the yes back, and says no other yes', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent();

    recordingAnswer('member', true)->assertNotFound();
    recordingAnswer('member', false)->assertOk();
    expect(recordedPeople())->toBe([]);
    // Without an answer there is nothing to take back
    RoomAnswers::forget($this->session, [$this->c['member']->cuid]);
    recordingAnswer('member', false)->assertNotFound();
});

test('a no without an answer of the recorder is not confirmed, and the recorder goes out of the room', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    // The row keeps the moment of the no, and not the one after the tries: the film ends there
    Sleep::fake(syncWithCarbon: true);
    $this->travel(7)->seconds();
    $saidAt = now()->startOfSecond();
    $this->recorder->fail(1000);

    recordingAnswer('member', false)->assertServiceUnavailable()->assertJsonPath('message', 'We could not take you out of the recording yet.');
    expect($recording->refresh()->unconfirmed_at?->equalTo($saidAt))->toBeTrue();
    $this->travel(9)->seconds();
    recordingAnswer('member', false)->assertServiceUnavailable();
    expect(collect($this->media->people($this->session->room_name))->where('isHidden', true)->all())->toBe([])
        ->and($recording->refresh()->state->value)->toBe('stopping')
        ->and($recording->stop_reason->value)->toBe('answer')
        // The answer counts all the same
        ->and(RoomAnswers::of($this->session, $this->c['member']->cuid)->isYes)->toBeFalse()
        ->and(recordingMark())->toBe('running');

    // The recorder answers again: now it is confirmed
    $this->recorder->fail(0);
    recordingAnswer('member', false)->assertOk();
    RoomSessions::settle($this->session->refresh());
    expect($recording->refresh()->ended_at)->not->toBeNull()->and(recordingMark())->toBeNull()
        // The first one counts
        ->and($recording->unconfirmed_at?->equalTo($saidAt))->toBeTrue();
});

test('a no is confirmed after a short silence of the recorder, and the recording goes on', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $this->recorder->fail(2);

    recordingAnswer('member', false)->assertOk();
    expect($recording->refresh()->state->value)->toBe('running')->and($recording->unconfirmed_at)->toBeNull()->and(recordedPeople())->toBe([]);
});

test('the row keeps when a no came in and when the recorder had it, without a name, until the files are checked', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    Sleep::fake(syncWithCarbon: true);
    $saidAt = now()->getTimestampMs();
    $this->recorder->fail(2);
    recordingAnswer('member', false)->assertOk();

    // Two tries, and the pauses of a quarter and of three quarters of a second
    expect(array_values($recording->refresh()->noes))->toBe([[$saidAt, $saidAt + 1000]])->and($recording->unconfirmed_at)->toBeNull();
    recordingFiles($recording, []);
    roomCall('DELETE', '/recording', 'host')->assertOk();
    expect($recording->refresh()->ended_at)->not->toBeNull()->and($recording->noes)->toBeNull()->and($recording->unconfirmed_at)->toBeNull();
});

test('a no whose process stops before the answer of the recorder is one that nobody confirmed', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $this->travel(2500)->milliseconds();
    $saidAt = now();
    $this->recorder->before('people', static fn () => throw new RuntimeException('the process stops'));
    recordingAnswer('member', false)->assertServerError();

    expect(array_values($recording->refresh()->noes))->toBe([[$saidAt->getTimestampMs(), null]]);
    recordingFiles($recording, []);
    roomCall('DELETE', '/recording', 'host')->assertOk();
    expect($recording->refresh())->noes->toBeNull()->unconfirmed_at->equalTo($saidAt->startOfSecond())->toBeTrue();
});

test('of two noes that nobody confirmed the first moment counts, in whatever order they are given up', function () {
    $recording = recordingRuns();
    foreach (['member', 'other'] as $person) {
        recordingAnswer($person, true)->assertOk();
    }
    $first = now()->startOfSecond();
    $this->recorder->fail(1000);
    $this->recorder->before('people', function () use ($recording): void {
        $this->travel(2)->seconds();
        recordingAnswer('other', false)->assertServiceUnavailable();
        expect($recording->refresh()->unconfirmed_at)->not->toBeNull();
    });
    recordingAnswer('member', false)->assertServiceUnavailable();

    expect($recording->refresh()->unconfirmed_at?->equalTo($first))->toBeTrue();
});

test('a recording that ended after the no came in has the no too, and is checked again', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $saidAt = now();
    $this->travel(2)->seconds();
    recordingFiles($recording, []);
    roomCall('DELETE', '/recording', 'host')->assertOk();
    expect($recording->refresh()->parts_checked_at)->not->toBeNull();

    expect(Recordings::confirmNo($this->session, $saidAt))->toBeTrue()
        ->and(array_values($recording->refresh()->noes))->toBe([[$saidAt->getTimestampMs(), now()->getTimestampMs()]])->and($recording->parts_checked_at)->toBeNull();
    RecordingParts::check($recording);
    // One that ended before the no has nothing of it
    $this->travel(2)->seconds();
    expect(Recordings::confirmNo($this->session, now()))->toBeTrue()->and($recording->refresh())->noes->toBeNull()->parts_checked_at->not->toBeNull();
});

test('a yes that overtakes the list of a no waits for a list without the person', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', true)->assertOk();
    $this->recorder->calls = [];
    $this->travel(20)->milliseconds();
    // The list of the no is on its way, and the person says yes again
    $this->recorder->before('people', fn () => recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', true));
    recordingAnswer('member', false)->assertOk();

    $names = fn (array $call): array => array_map(fn ($one): string => (string) array_find_key($this->c, static fn ($account): bool => $account->cuid === $one->person), $call[3]);
    $lists = array_values(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people'));
    usort($lists, static fn (array $one, array $other): int => $one[2] <=> $other[2]);
    // The no, then the list before the new yes, then the new yes
    expect(array_map($names, $lists))->toBe([['other'], ['other'], ['member', 'other']])->and(recordedPeople())->toBe(['member', 'other']);

    // A list later in the same yes needs no other one before it
    $this->recorder->calls = [];
    RecorderList::send($recording, $this->session);
    expect($this->recorder->calls)->toHaveCount(1);
});

test('the moment of a no is the one when its request came in', function (Closure $say, int $question) {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $saidAt = now()->getTimestampMs();
    // The server is slow between the request and the question to the recorder
    DB::beforeExecuting(function (string $query) use (&$question): void {
        if (str_contains($query, 'from "room_sessions"') && --$question === 0) {
            $this->travel(2)->seconds();
        }
    });
    $say();

    [[$from, $until]] = array_values($recording->refresh()->noes);
    // A place counts from the first moment of its request, which is a little earlier
    expect($from)->toBeLessThanOrEqual($saidAt)->and($until)->toBe($saidAt + 2000);
})->with([
    'an answer' => [fn () => recordingAnswer('member', false)->assertOk(), 1],
    'another device without a yes' => [fn () => roomCall('POST', '/place', 'member', ['device' => 'two', 'recorded' => false])->assertCreated(), 3],
]);

test('the list before a new yes: a newer list is as good, and any other refusal lets nobody in', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $sayAnother = function (): void {
        recordingAnswer('member', false)->assertOk();
        $this->travel(20)->milliseconds();
        RoomAnswers::say($this->session, $this->c['member']->cuid, $this->places['member'], ++$this->numbers['member'], true, isThere: true);
        $this->recorder->calls = [];
    };
    $send = fn (): array => RecorderList::send($recording, $this->session)[1];

    $sayAnother();
    $this->recorder->before('people', static fn () => throw new RecorderRejectedException(KnowiiRecorderRefusal::Other));
    expect($send)->toThrow(RecorderRejectedException::class)->and($this->recorder->calls)->toBe([])->and(recordedPeople())->toBe([]);

    $this->recorder->before('people', $send);
    expect($send())->toBe([$this->c['member']->cuid])->and(recordedPeople())->toBe(['member']);
});

test('a no that comes in between the two lists of a new yes counts', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('member', false)->assertOk();
    $this->travel(20)->milliseconds();
    $this->recorder->before('people', fn () => recordingAnswer('member', false)->assertOk());
    recordingAnswer('member', true);

    expect(recordedPeople())->toBe([]);
});

/**
 * `other` says yes after a no, and this happens after their list read the answers and before the next number is taken
 */
function recordingBetweenTwoLists(Closure $do): void
{
    recordingAnswer('other', false)->assertOk();
    test()->travel(1)->seconds();
    $hasRead = $isDone = false;
    DB::beforeExecuting(static function (string $query) use (&$hasRead, &$isDone, $do): void {
        if ($hasRead && ! $isDone && str_starts_with($query, 'SELECT nextval')) {
            $isDone = true;
            $do();
        }
        $hasRead = $hasRead || str_contains($query, '"recording_people"."agreed_at"');
    });
    recordingAnswer('other', true)->assertOk();
    expect($isDone)->toBeTrue();
}

/**
 * The lists that the recorder counted since this call, in their order: whether this person is in each one
 *
 * @return list<bool>
 */
function recordingListsWith(string $name, int $since): array
{
    $highest = 0;
    $is = [];
    foreach (array_slice(test()->recorder->calls, $since) as $call) {
        if ($call[0] === 'people' && $call[2] > $highest) {
            $highest = $call[2];
            $is[] = in_array(test()->c[$name]->cuid, array_column($call[3], 'person'), true);
        }
    }

    return $is;
}

test('a no that the recorder confirmed is in each later list, also in the one before a new yes of another person', function () {
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', true)->assertOk();
    recordingRuns();
    $since = null;
    recordingBetweenTwoLists(function () use (&$since): void {
        RoomAnswers::say($this->session, $this->c['member']->cuid, $this->places['member'], 9, false, isThere: true);
        expect(Recordings::confirmNo($this->session, now()))->toBeTrue();
        $since = count($this->recorder->calls);
    });

    expect(recordingListsWith('member', $since))->not->toBe([])->not->toContain(true)->and(recordedPeople())->toBe(['other']);
});

test('a list without the person goes before each new yes, also when it comes while the one of another person is made', function () {
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', true)->assertOk();
    recordingRuns();
    recordingAnswer('other', false)->assertOk();
    $this->travel(1)->seconds();
    $since = count($this->recorder->calls);
    $isSaid = false;
    $this->recorder->before('people', function () use (&$isSaid): void {
        if (! $isSaid) {
            $isSaid = true;
            // The lists of these two answers are still on their way
            RoomAnswers::say($this->session, $this->c['member']->cuid, $this->places['member'], 8, false, isThere: true);
            $this->travel(1)->seconds();
            RoomAnswers::say($this->session, $this->c['member']->cuid, $this->places['member'], 9, true, isThere: true);
        }
    });
    recordingAnswer('other', true)->assertOk();

    expect(recordingListsWith('member', $since))->toBe([true, false, true])->and(recordedPeople())->toEqualCanonicalizing(['member', 'other']);
});

test('a newer list counts as the one without the person only when it was made after the new yes', function () {
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', true)->assertOk();
    $recording = recordingRuns();
    $since = count($this->recorder->calls);
    $isSaid = false;
    // After the number of this list was taken, and before it reads the answers
    DB::beforeExecuting(function (string $query) use (&$isSaid, $recording): void {
        if (! $isSaid && str_contains($query, 'from "room_sessions"')) {
            $isSaid = true;
            RecorderList::send($recording, $this->session);
            // The lists of these two answers are still on their way
            RoomAnswers::say($this->session, $this->c['member']->cuid, $this->places['member'], 8, false, isThere: true);
            $this->travel(1)->seconds();
            RoomAnswers::say($this->session, $this->c['member']->cuid, $this->places['member'], 9, true, isThere: true);
        }
    });
    RecorderList::send($recording, $this->session);

    expect(recordingListsWith('member', $since))->toBe([true, false, true])->and(recordedPeople())->toBe(['member', 'other']);
});

test('a new yes is in no list when the one before it got no answer', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('member', false)->assertOk();
    $this->travel(20)->milliseconds();
    $this->recorder->calls = [];
    $this->recorder->fail(1);

    recordingAnswer('member', true)->assertServiceUnavailable()->assertJsonPath('message', 'You are not in the recording. Try again.');
    foreach ($this->recorder->calls as $call) {
        expect($call[3])->toBe([]);
    }
});

test('a recorder that does not know the recording confirms a no', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $this->recorder->restart();

    recordingAnswer('member', false)->assertOk();
});

test('a no is confirmed while the recording stops', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $recording->update(['state' => 'stopping', 'stop_reason' => 'asked']);
    $this->recorder->fail(1000);
    recordingAnswer('member', false)->assertServiceUnavailable();
    $this->recorder->fail(0);
    recordingAnswer('member', false)->assertOk();
});

test('a no needs no answer of the media server', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', true)->assertOk();
    $this->media->fail(1000);

    recordingAnswer('member', false)->assertOk();
    // The others stay in the recording
    expect(recordedPeople())->toBe(['other']);
});

test('a yes that did not reach the recorder never begins later', function () {
    recordingRuns();
    $this->recorder->fail(1);
    recordingAnswer('member', true)->assertServiceUnavailable()->assertJsonPath('message', 'You are not in the recording. Try again.');
    RoomSessions::settle($this->session->refresh());
    expect(recordedPeople())->toBe([]);
    roomCall('GET', '', 'member')->assertJsonPath('data.recording.your_answer', null);

    recordingAnswer('member', true)->assertOk();
    expect(recordedPeople())->toBe(['member']);
});

test('a database without an answer confirms nothing', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $calls = count($this->recorder->calls);
    DB::listen(static function ($query): void {
        if (str_contains($query->sql, 'nextval')) {
            throw new RuntimeException('the database is away');
        }
    });

    expect(recordingAnswer('member', false)->status())->toBe(500)->and($this->recorder->calls)->toHaveCount($calls);
});

test('a yes to an older notice is no yes, and each person is asked again', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    config()->set('retention.recording_parts_days', 60);

    roomCall('GET', '', 'member')->assertJsonPath('data.recording.your_answer', null)->assertJsonPath('data.recording.notice.version', '2-60');
    RoomSessions::settle($this->session->refresh());
    expect(recordedPeople())->toBe([]);
    recordingAnswer('member', true, ['notice_version' => '2-30'])->assertConflict()->assertJsonPath('metadata.notice_version', '2-60');
    // The words of before #1941, for as many days
    recordingAnswer('member', true, ['notice_version' => '1-60'])->assertConflict();
    recordingAnswer('member', true)->assertOk();
    expect(recordedPeople())->toBe(['member']);
});

test('without the cache nobody is in the next list', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    Cache::flush();
    RoomSessions::settle($this->session->refresh());

    expect(recordedPeople())->toBe([]);
    // The page answers again, from the place that it still has
    $this->numbers['member'] = 7;
    recordingAnswer('member', true)->assertOk();
    expect(recordedPeople())->toBe(['member']);
});

test('the answers stay as long as the person is there, and go with the session', function () {
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', false)->assertOk();
    foreach (range(1, 20) as $minute) {
        $this->travel(1)->minutes();
        RoomSessions::settle($this->session->refresh());
    }
    $of = fn (string $name) => RoomAnswers::of($this->session, $this->c[$name]->cuid)?->isYes;
    expect([$of('member'), $of('other')])->toBe([true, false]);

    // Some minutes after the person, nothing is left of the answer
    $this->media->leave($this->session->room_name, $this->c['member']->cuid);
    foreach (range(1, RoomNote::MINUTES) as $minute) {
        $this->travel(1)->minutes();
        RoomSessions::settle($this->session->refresh());
    }
    $this->travel(1)->seconds();
    expect([$of('member'), $of('other')])->toBe([null, false]);
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect($of('other'))->toBeNull();
});

test('nobody at the door comes in without an answer while a recording begins or runs', function () {
    roomCall('POST', '/recording', 'host')->assertCreated();
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    $this->travel(1)->seconds();
    // The page from before the recording
    roomCall('POST', '/place', 'member', ['device' => 'one'])->assertConflict()->assertJsonPath('metadata.notice_version', RecordingNotice::version());
    roomCall('POST', '/place', 'member', ['recorded' => true, 'notice_version' => '0-30'])->assertConflict();
    roomCall('POST', '/place', 'member', ['recorded' => true])->assertBadRequest();
    recordingEnter('member', false);
    recordingEnter('other', true);
    $this->travel(Recordings::COUNTDOWN_SECONDS)->seconds();
    RoomSessions::settle($this->session->refresh());

    expect(recordedPeople())->toBe(['other']);
});

test('an event with a replay asks at the door, also before somebody records', function () {
    $this->event->update(['replay_expected' => true]);
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.recording.is_planned', true);
    roomCall('POST', '/place', 'member')->assertConflict();
    recordingEnter('member', false);
});

test('a shared screen is stored only with a word of its own, for this screen and this recording', function () {
    $recording = recordingRuns();
    $screens = fn (): array => array_last(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people'))[3][0]->screens;
    recordingAnswer('member', true)->assertOk();
    expect($screens())->toBe([]);

    recordingAnswer('member', true, ['screen' => ['recording' => $recording->cuid, 'track' => 'TR_one', 'sound' => 'TR_sound']])->assertOk();
    expect($screens())->toBe(['TR_one', 'TR_sound']);
    // The person shares another surface: its sound is not of a tab any more
    recordingAnswer('member', true, ['screen' => ['recording' => $recording->cuid, 'track' => 'TR_one']])->assertOk();
    expect($screens())->toBe(['TR_one'])
        // The same yes, with one proof
        ->and($recording->people()->count())->toBe(1);

    // The next recording needs a new word
    roomCall('DELETE', '/recording', 'host')->assertOk();
    $next = recordingRuns();
    expect($next->cuid)->not->toBe($recording->cuid)->and(recordedPeople())->toBe(['member'])->and($screens())->toBe([]);
    recordingAnswer('member', false, ['screen' => ['recording' => $next->cuid, 'track' => 'TR_one']])->assertBadRequest();
    recordingAnswer('member', true, ['screen' => ['recording' => $next->cuid, 'track' => 'no track']])->assertBadRequest();
});

test('nobody reads the answer of another person, and the host reads no number', function () {
    recordingRuns();
    $nobody = roomCall('GET', '', 'host')->assertOk()->json('data.recording');
    expect($nobody['is_empty'])->toBeTrue()->and($nobody['your_answer'])->toBeNull();
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('other', false)->assertOk();

    $host = roomCall('GET', '', 'host')->assertOk();
    expect($host->json('data.recording.is_empty'))->toBeFalse();
    foreach ($host->json('data.people') as $person) {
        expect(array_keys($person))->toEqualCanonicalizing(['author', 'runs_room', 'microphone', 'camera', 'screen', 'hand_raised_at', 'can_remove']);
    }
    $other = roomCall('GET', '', 'other')->assertOk()->json('data.recording');
    expect(array_keys($other))->toBe(['id', 'state', 'started_by', 'is_planned', 'is_skipped', 'began', 'began_before', 'can_start', 'notice', 'your_answer', 'taken_out_by_team'])
        ->and($other['your_answer'])->toBeFalse();
    // And nothing of it is on the media server
    expect(json_encode([$this->media->people($this->session->room_name), $this->media->rooms()]))->not->toMatch('/\byes\b/')->not->toContain('true,"at"');
});

test('no log line names a person who answered', function () {
    $lines = [];
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context);
    });
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('member', false)->assertOk();
    $this->recorder->fail(1000);
    recordingAnswer('member', false)->assertServiceUnavailable();

    expect(implode(' ', $lines))->not->toContain($this->c['member']->cuid);
});

test('only a person who may join answers, and a wrong answer is refused', function (?string $reader, int $status) {
    recordingRuns();
    roomCall('PUT', '/answer', $reader, ['recorded' => true, 'place' => 'a-place', 'number' => 1, 'notice_version' => RecordingNotice::version()])->assertStatus($status);
})->with(['a visitor' => [null, 401], 'an outsider' => ['outsider', 404], 'a member who is not in the room' => ['admin', 409]]);

test('the fields of an answer are checked', function (array $input, string $field) {
    recordingRuns();
    recordingAnswer('member', true, $input)->assertBadRequest()->assertJsonValidationErrorFor($field);
})->with([
    [['recorded' => null], 'recorded'],
    [['place' => null], 'place'],
    [['number' => 0], 'number'],
    [['number' => RoomAnswers::MOST_ANSWERS + 1], 'number'],
    [['notice_version' => null], 'notice_version'],
    [['screen' => ['recording' => 'x']], 'screen.track'],
]);

test('the media server names the place of a person, and nothing of an answer', function () {
    $people = app(MediaServer::class)->people($this->session->room_name);

    expect(array_column($people, 'place'))->toEqualCanonicalizing(array_values($this->places->getArrayCopy()));
});

test('a no after the end of the session is confirmed too, while the recorder is still in the room', function () {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    Queue::fake([EndRooms::class]);
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect($this->recorder->allowed($recording->cuid))->toBe([$this->c['member']->cuid]);

    recordingAnswer('member', false)->assertOk()->assertJsonPath('data.in_recording', null);
    expect($this->recorder->allowed($recording->cuid))->toBe([]);
});

test('a yes that was on its way at the end of the session counts for nothing', function () {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    Queue::fake([EndRooms::class]);
    // The request read the open session, and writes the answer after its end
    $session = $this->session->refresh();
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect(RoomAnswers::say($session, $this->c['member']->cuid, $this->places['member'], 9, true, isThere: true))->toBeTrue();

    recordingAnswer('member', false)->assertOk();
    expect($this->recorder->allowed($recording->cuid))->toBe([]);
});

test('a no after the end of the session is not confirmed without an answer of the recorder', function () {
    recordingAnswer('member', true)->assertOk();
    recordingRuns();
    Queue::fake([EndRooms::class]);
    roomCall('POST', '/end', 'host')->assertNoContent();
    $this->recorder->fail(1000);

    recordingAnswer('member', false)->assertStatus(503);
    // Out of the room, the recorder stores nothing more
    expect(array_any($this->media->people($this->session->room_name), static fn (MediaPerson $person): bool => $person->isHidden))->toBeFalse();
});

test('a no is never confirmed for a person who is stored in another place', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $first = $this->places['member'];
    recordingEnter('member', true);
    RoomSessions::settle($this->session->refresh());
    $second = $this->places['member'];

    // The first device is out of the room, and the second one is stored
    $this->places['member'] = $first;
    recordingAnswer('member', false, ['number' => 90])->assertConflict()->assertJsonPath('metadata.elsewhere', true);
    expect($this->recorder->allowed($recording->cuid))->toBe([$this->c['member']->cuid]);

    $this->places['member'] = $second;
    recordingAnswer('member', false, ['number' => 91])->assertOk()->assertJsonPath('data.in_recording', false);
    expect($this->recorder->allowed($recording->cuid))->toBe([]);
});

test('a no from the room counts before a yes at another door', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    // The next place is given and not used yet
    roomCall('POST', '/place', 'member', ['device' => 'two', 'recorded' => true, 'notice_version' => RecordingNotice::version()])->assertCreated();

    recordingAnswer('member', false, ['number' => 90])->assertOk()->assertJsonPath('data.in_recording', false);
    expect($this->recorder->allowed($recording->cuid))->toBe([])
        ->and(RoomAnswers::of($this->session, $this->c['member']->cuid)?->mayBeRecorded())->toBeFalse();
});

test('a person who comes and goes is stored with the newest connection only, with one proof that does not grow', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $sizeOf = static fn (): int => DB::selectOne('SELECT pg_column_size(recording_people.*) AS bytes FROM recording_people')->bytes;
    $size = $sizeOf();
    foreach (range(1, 9) as $time) {
        $this->travel(6)->seconds();
        recordingEnter('member', true, isAgain: true);
        RoomSessions::settle($this->session->refresh());
        $connection = array_find($this->media->people($this->session->room_name), fn (MediaPerson $person): bool => $person->identity === $this->c['member']->cuid)?->session;
        $list = array_last(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people'));
        expect(array_column($list[3], 'session'))->toBe([$connection], "time {$time}")
            ->and(RecorderList::isProven(RecorderList::proofsOf($recording), $this->c['member']->cuid, $list[2]))->toBeTrue();
    }
    expect($recording->people()->count())->toBe(1)->and($sizeOf())->toBe($size);
});

test('the recorder goes out of the room before the mark does, also when the operator takes it away', function () {
    $recording = recordingRuns();
    config()->set('recorder.url', null);
    RoomSessions::settle($this->session->refresh());

    expect($recording->refresh()->ended_at)->not->toBeNull()
        ->and(array_any($this->media->people($this->session->room_name), static fn (MediaPerson $person): bool => $person->isHidden))->toBeFalse();
});

test('the number of a list is taken before its answers are read', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true)->assertOk();
    // The answers of a list were just read, and a no comes with a list of its own
    $isRead = false;
    Event::listen(CacheHit::class, function () use (&$isRead): void {
        if (! $isRead) {
            $isRead = true;
            recordingAnswer('member', false)->assertOk();
        }
    });

    expect(fn () => RecorderList::send($recording, $this->session))->toThrow(RecorderException::class)
        ->and($isRead)->toBeTrue()
        ->and(recordedPeople())->toBe([]);
});

test('only these refusals of the recorder say that nobody without a yes is stored', function () {
    $settled = array_filter(KnowiiRecorderRefusal::cases(), static fn (KnowiiRecorderRefusal $reason): bool => RecorderList::isSettledBy(new RecorderRejectedException($reason)));

    expect(array_values($settled))->toEqualCanonicalizing([KnowiiRecorderRefusal::Newer, KnowiiRecorderRefusal::Ended, KnowiiRecorderRefusal::Unknown]);
});

test('a second device that comes back without a word ends the yes of the first one at once', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    expect(recordedPeople())->toBe(['member']);

    roomCall('POST', '/place', 'member', ['device' => 'one', 'again' => true])->assertCreated();
    expect(recordedPeople())->toBe([]);
});

test('the recording is empty when its only yes belongs to another place', function () {
    recordingRuns();
    // This person is in the room without an answer, and says yes at the door of another device
    recordingDoor('member', true);
    roomCall('GET', '', 'host')->assertOk()->assertJsonPath('data.recording.is_empty', true);

    recordingAnswer('member', true)->assertOk();
    roomCall('GET', '', 'host')->assertOk()->assertJsonPath('data.recording.is_empty', false);
});

test('a yes at another door leaves a person in the recording, and each place reads its own answer', function () {
    $recording = recordingRuns();
    recordingAnswer('member', true, ['number' => 5])->assertOk();
    $says = fn (string $place): mixed => roomCall('GET', '?place='.$place, 'member')->assertOk()->json('data.recording.your_answer');
    $first = $this->places['member'];
    expect($says($first))->toBeTrue()->and($says('another'))->toBeNull();

    // Two more devices ask for a place, and stay at the door
    $this->travel(3)->seconds();
    $second = recordingDoor('member', true);
    $third = recordingDoor('member', true, 'three');
    RoomSessions::settle($this->session->refresh());
    expect(recordedPeople())->toBe(['member'])
        ->and([$says($first), $says($second->json('data.id')), $says($third->json('data.id'))])->toBe([true, null, true])
        ->and($recording->people()->count())->toBe(1);
    roomCall('GET', '', 'host')->assertOk()->assertJsonPath('data.recording.is_empty', false);
    // A no that is older than this yes
    recordingAnswer('member', false, ['number' => 3])->assertConflict()->assertJsonMissingPath('metadata.elsewhere');

    // The first one shares a screen: the time of its yes stays, and the ones at the door get out of the way
    recordingAnswer('member', true, ['number' => 6, 'again' => true])->assertOk()->assertJsonPath('data.in_recording', true);
    expect($recording->people()->count())->toBe(1);
    $third = recordingDoor('member', true, 'three');

    // The third one goes in, with its own yes and its own proof
    $this->media->join($third->json('data.token'));
    RoomSessions::settle($this->session->refresh());
    expect(recordedPeople())->toBe(['member'])->and($recording->people()->count())->toBe(2);
});

test('a no at any place of a person ends the yes of each of them at once', function (Closure $no) {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $first = $this->places['member'];
    $second = recordingDoor('member', true);
    expect(recordedPeople())->toBe(['member']);

    $no->call($this, $second->json('data.id'));
    expect(recordedPeople())->toBe([]);
    roomCall('GET', '?place='.$first, 'member')->assertOk()->assertJsonPath('data.recording.your_answer', $this->first);
    // The second device goes in all the same
    $this->media->join($second->json('data.token'));
    RoomSessions::settle($this->session->refresh());
    expect(recordedPeople())->toBe([]);
})->with([
    'in the room' => [function (): void {
        $this->first = false;
        recordingAnswer('member', false)->assertOk()->assertJsonPath('data.in_recording', false);
    }],
    'at the second door' => [function (string $second): void {
        $this->first = null;
        $this->places['member'] = $second;
        recordingAnswer('member', false)->assertOk()->assertJsonPath('data.in_recording', false);
    }],
    'at a third door' => [function (): void {
        $this->first = null;
        recordingDoor('member', false, 'three');
    }],
]);

test('a yes that a page repeats by itself never comes after a no on another device', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    // The page repeats it, for example for a shared screen
    recordingAnswer('member', true, ['again' => true])->assertOk()->assertJsonPath('data.in_recording', true);
    $second = recordingDoor('member', true);
    recordingAnswer('member', false)->assertOk();

    // The second device was on its way, and its page says the older yes
    $this->media->join($second->json('data.token'));
    $this->places['member'] = $second->json('data.id');
    recordingAnswer('member', true, ['again' => true])->assertConflict()->assertJsonPath('metadata.notice_version', RecordingNotice::version());
    expect(recordedPeople())->toBe([]);
    // A press is a new word
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', true);
    expect(recordedPeople())->toBe(['member']);
});

test('a page repeats a yes that the recorder did not get', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    $this->recorder->fail(1);
    recordingAnswer('member', true, ['again' => true])->assertServiceUnavailable();

    recordingAnswer('member', true, ['again' => true])->assertStatus(200);
    expect(recordedPeople())->toBe(['member']);
});

test('a no in the room takes the person out also while the media server is silent', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    recordingDoor('member', true);
    $this->media->fail(1000);

    // Our server does not know whether the second device is in the room: it says no "out", and has no place of them in the list
    recordingAnswer('member', false)->assertConflict()->assertJsonPath('metadata.elsewhere', true);
    expect(recordedPeople())->toBe([]);
});

test('the connection of before is in no list when the page comes back by itself', function () {
    recordingRuns();
    recordingAnswer('member', true)->assertOk();
    roomCall('POST', '/place', 'member', ['device' => 'one', 'again' => true, 'recorded' => true, 'notice_version' => RecordingNotice::version()])->assertCreated();
    RoomSessions::settle($this->session->refresh());

    expect(recordedPeople())->toBe([]);
});

test('the recorder stays in no room that nobody looks at', function () {
    $isIn = fn (string $room): bool => array_any($this->media->peopleIn($room) ?? [], static fn (MediaPerson $person): bool => $person->isHidden);
    $recording = recordingRuns();
    $room = $this->session->refresh()->room_name;
    expect($isIn($room))->toBeTrue();

    RoomSessions::renew($this->session);
    expect($isIn($room))->toBeFalse()->and($recording->refresh()->stop_reason)->toBe(KnowiiRecordingEnd::Connection);
});

test('a recorder without a row that does not answer goes out of the room', function () {
    $recording = recordingRuns();
    $room = $this->session->refresh()->room_name;
    $recording->delete();
    $this->recorder->fail(1000);
    Recordings::letGo($recording->cuid, $room);

    expect(array_any($this->media->peopleIn($room) ?? [], static fn (MediaPerson $person): bool => $person->isHidden))->toBeFalse();
});

test('each act on a recording needs its own ability of a token, and has its own limit', function (string $method, string $path, string $ability, ?int $limit, ?string $limiter) {
    $url = '/api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->space->cuid.'/events/'.$this->event->cuid.'/room'.$path;
    $try = function (array $abilities) use ($method, $url): TestResponse {
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->c['host']->fresh(), $abilities);

        return $this->json($method, $url);
    };

    $try(array_values(array_diff(['events:read', 'events:write', 'rooms:join', 'rooms:run'], [$ability])))->assertForbidden();
    $answer = $try([$ability]);
    expect($answer->status())->not->toBe(403);
    if ($limit !== null) {
        // The number alone is not enough: the limit of the whole API can have the same one
        expect($answer->headers->get('X-RateLimit-Limit'))->toBe((string) $limit)
            ->and(app('router')->getRoutes()->match(Request::create($url, $method))->gatherMiddleware())->toContain('throttle:'.$limiter);
    }
})->with([
    'record' => ['POST', '/recording', 'rooms:run', Constants::ROOM_RECORDINGS_PER_MINUTE, 'room-recordings'],
    '"Not this time"' => ['POST', '/recording/skip', 'rooms:run', Constants::ROOM_RECORDINGS_PER_MINUTE, 'room-recordings'],
    // A stop is never held back
    'stop' => ['DELETE', '/recording', 'rooms:run', null, null],
    'answer' => ['PUT', '/answer', 'rooms:join', Constants::ROOM_ANSWERS_PER_MINUTE, 'room-answers'],
]);
