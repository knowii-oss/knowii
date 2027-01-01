<?php

use App\Enums\KnowiiMediaSource;
use App\Models\Recording;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmOrder;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingParts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/*
 * Who is in the order of a film, and until when (#1939): the whole protection of a person who did not agree. FilmMakerContractTest compares the
 * form of the order with the contract
 */

/**
 * The people and the files of the order, by the names of `$this->c`
 *
 * @return array<string, list<string>>
 */
function orderedFiles(?FilmOrder $order): array
{
    $files = [];
    foreach ($order->content['recordings'] ?? [] as $recording) {
        foreach ($recording['files'] as $file) {
            $name = (string) array_find_key(test()->c, static fn ($account): bool => $account->cuid === $file['person']);
            $files[$name][] = "{$file['file']} {$file['from_ms']}-{$file['to_ms']}";
        }
    }
    expect(array_column($order->content['people'] ?? [], 'key'))->toEqualCanonicalizing(array_map(static fn (string $name): string => test()->c[$name]->cuid, array_keys($files)));

    return $files;
}

/**
 * A list of the recorder for these files: the name of the person, the file, and its times
 *
 * @param  list<array{string, string, int, int}>  $files
 */
function filmListOf(Recording $recording, array $files, bool $hasStart = true): void
{
    $lines = $hasStart ? [['type' => 'start', 'version' => 1, 'started_at' => '2026-11-10T09:00:00.250Z']] : [];
    foreach ($files as [$person, $file, $from, $to]) {
        $track = strstr($file, '-', true);
        $lines[] = ['type' => 'track', 'track' => $track, 'person' => test()->c[$person]->cuid, 'kind' => 'microphone', 'list' => 1, 'at' => $from];
        $lines[] = ['type' => 'file', 'file' => $file, 'track' => $track, 'codec' => 'opus', 'from' => $from];
        $lines[] = ['type' => 'file_end', 'file' => $file, 'from' => $from, 'to' => $to, 'bytes' => 1];
        Storage::disk(RecordingList::DISK)->put("recordings/{$recording->cuid}/{$file}", 'x');
    }
    $lines[] = ['type' => 'stop', 'at' => 60_000, 'why' => 'asked'];
    Storage::disk(RecordingList::DISK)->put("recordings/{$recording->cuid}/list.jsonl", implode("\n", array_map(json_encode(...), $lines)));
}

beforeEach(function () {
    $this->recording = filmsSetUp($this, 'member', 'other');
    // The film that the event would get
    $this->film = new Replay(['event_id' => $this->event->id]);
});

test('a shared screen that is off between two of its files is off in the first one too, whose last picture stays (#1941)', function () {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 5000], ['member', 't1-2.mkv', 20_000, 30_000]]);
    [$disk, $list] = [Storage::disk(RecordingList::DISK), "recordings/{$this->recording->cuid}/list.jsonl"];
    $off = '{"type":"off","track":"t1","at":8000}'."\n".'{"type":"on","track":"t1","at":19000}'."\n".'{"type":"stop"';
    $disk->put($list, str_replace(['"microphone"', '"codec":"opus"', '{"type":"stop"'], ['"screen"', '"codec":"vp8","width":640,"height":360', $off], $disk->get($list)));
    RecordingParts::check($this->recording);

    expect(array_column(FilmOrder::ofFilm($this->film)->content['recordings'][0]['files'], 'off'))->toBe([[[8000, 19_000]], []]);
});

test('only a file with a row, an account and a proof for its list is in the order', function () {
    [$member, $other, $host] = [$this->c['member'], $this->c['other'], $this->c['host']];
    // A copy of the folder came back: two files that the check would delete, and the proofs of one person name another list
    recordingFiles($this->recording, [['member', 1], ['host', 1], ['other', 1], ['other', 9], ['member', 1]]);
    $row = static fn (User $user, string $file) => RecordingTrack::query()->create(['community_id' => test()->recording->community_id, 'recording_id' => test()->recording->id, 'user_id' => $user->id, 'kind' => RecordingTrack::kindOf(KnowiiMediaSource::Microphone), 'start_ms' => 0, 'end_ms' => 1, 'file' => $file, 'size_bytes' => 1]);
    RecordingTrack::query()->delete();
    $row($member, 't1-1.mkv');
    $row($host, 't2-1.mkv');
    $row($other, 't3-1.mkv');
    $row($other, 't4-1.mkv');

    // t2: no yes of the host. t4: a yes for another list. t5: no row
    expect(orderedFiles(FilmOrder::ofFilm($this->film)))->toBe(['member' => ['t1-1.mkv 100-8500'], 'other' => ['t3-1.mkv 100-8500']]);

    // The row of a file names somebody else than the list
    RecordingTrack::query()->where('file', 't3-1.mkv')->update(['user_id' => $member->id]);
    expect(orderedFiles(FilmOrder::ofFilm($this->film)))->toBe(['member' => ['t1-1.mkv 100-8500']]);

    // The proof is asked now, and not when the files were checked
    $this->recording->people()->where('user_id', $member->id)->delete();
    expect(FilmOrder::ofFilm($this->film))->toBeNull();
});

test('a no ends the time of a person half a second before the last file of the track, and a yes later is a time of its own', function () {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000], ['other', 't2-1.mkv', 0, 20_000], ['other', 't2-2.mkv', 20_000, 30_000], ['other', 't3-1.mkv', 45_000, 59_800], ['other', 't4-1.mkv', 59_500, 60_000]]);
    RecordingParts::check($this->recording);

    // t4 has nothing left
    expect(orderedFiles(FilmOrder::ofFilm($this->film)))->toBe([
        'member' => ['t1-1.mkv 0-59500'], 'other' => ['t2-1.mkv 0-20000', 't2-2.mkv 20000-29500', 't3-1.mkv 45000-59300'],
    ]);
});

test('a track that ended while a no was on its way ends at the no, in the list and in the film', function (int $end, ?int $isUntil) {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000], ['other', 't2-1.mkv', 0, 20_000], ['other', 't2-2.mkv', 20_000, 30_100], ['other', 't2-3.mkv', 30_100, $end]]);
    // Three seconds from the no until the recorder had it. The recorder began a quarter of a second after 9:00
    $saidAt = CarbonImmutable::parse('2026-11-10T09:00:30.250Z')->getTimestampMs();
    $this->recording->update(['noes' => ['a' => [$saidAt, $saidAt + 3000]]]);
    foreach ([1, 2] as $run) {
        RecordingParts::check($this->recording->refresh());

        $files = $isUntil === null ? ['t2-1.mkv 0-20000', 't2-2.mkv 20000-30100', 't2-3.mkv 30100-'.($end - 500)] : ['t2-1.mkv 0-20000', "t2-2.mkv 20000-{$isUntil}"];
        expect(orderedFiles(FilmOrder::ofFilm($this->film)))->toBe(['member' => ['t1-1.mkv 0-59500'], 'other' => $files])
            ->and($this->recording->refresh()->noes)->toBeNull()->and($this->recording->unconfirmed_at)->toBeNull()
            ->and(Storage::disk(RecordingList::DISK)->exists("recordings/{$this->recording->cuid}/t2-3.mkv"))->toBe($isUntil === null)
            ->and($this->recording->tracks()->where('file', 't2-2.mkv')->value('end_ms'))->toBe($isUntil === null ? 30_100 : 30_000);
    }
})->with([
    'in between' => [32_000, 29_500],
    'as the recorder had it, with a clock that is half a second off' => [33_500, 29_500],
    'some time later: that person left by themselves' => [33_501, null],
]);

test('a track that ended before a no stays as it is, with its last file', function () {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000], ['other', 't2-1.mkv', 0, 20_000], ['other', 't2-2.mkv', 20_000, 20_000]]);
    $saidAt = CarbonImmutable::parse('2026-11-10T09:00:30.250Z')->getTimestampMs();
    $this->recording->update(['noes' => ['a' => [$saidAt, $saidAt + 3000]]]);
    RecordingParts::check($this->recording);

    expect($this->recording->tracks()->orderBy('file')->pluck('end_ms', 'file')->all())->toBe(['t1-1.mkv' => 60_000, 't2-1.mkv' => 20_000, 't2-2.mkv' => 20_000]);
});

test('a no without a second moment, and one that has no place in the recording, are noes that nobody confirmed', function (bool $hasStart, ?int $heardAfter, ?string $before, string $counts) {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000]], $hasStart);
    $saidAt = CarbonImmutable::parse('2026-11-10T09:00:31.900Z')->getTimestampMs();
    $this->recording->update(['noes' => ['a' => [$saidAt + 5000, $saidAt + 5100], 'b' => [$saidAt, $heardAfter === null ? null : $saidAt + $heardAfter]], 'unconfirmed_at' => $before]);
    RecordingParts::check($this->recording);

    expect($this->recording->refresh()->unconfirmed_at?->toDateTimeString())->toBe($counts)->and($this->recording->noes)->toBeNull();
})->with([
    'without a second moment' => [true, null, null, '2026-11-10 09:00:31'],
    'an earlier one is there' => [true, null, '2026-11-10 09:00:20', '2026-11-10 09:00:20'],
    'a later one is there' => [true, null, '2026-11-10 09:00:40', '2026-11-10 09:00:31'],
    'nobody knows when the recording began' => [false, 100, null, '2026-11-10 09:00:31'],
]);

test('a list of a newer recorder is not read for a film', function () {
    $source = ['recording' => $this->recording->cuid, 'unconfirmedAt' => null, 'may' => static fn (): bool => true];
    $path = "recordings/{$this->recording->cuid}/list.jsonl";
    $names = [$this->c['member']->cuid => 'M', $this->c['other']->cuid => 'O'];
    expect(FilmOrder::from([[...$source, 'list' => RecordingList::read($this->recording->cuid)]], $names))->not->toBeNull();
    Storage::disk(RecordingList::DISK)->put($path, str_replace('"version":1', '"version":2', (string) Storage::disk(RecordingList::DISK)->get($path)));

    expect(FilmOrder::from([[...$source, 'list' => RecordingList::read($this->recording->cuid)]], $names))->toBeNull();
});

test('a no that nobody could confirm ends the whole recording one second before it', function () {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000], ['other', 't2-1.mkv', 5_000, 20_000], ['other', 't3-1.mkv', 40_000, 59_000]]);
    RecordingParts::check($this->recording);
    // The recorder began a quarter of a second after 9:00
    $this->recording->update(['unconfirmed_at' => '2026-11-10 09:00:31']);
    $order = FilmOrder::ofFilm($this->film);

    expect(orderedFiles($order))->toBe(['member' => ['t1-1.mkv 0-29750'], 'other' => ['t2-1.mkv 5000-19500']])
        ->and($order?->content['recordings'][0]['end_ms'])->toBe(29_750)->and($order?->missingMs)->toBe(30_250);
});

test('without the moment where the recording begins, a no that nobody confirmed leaves nothing of it', function (bool $hasStart, ?string $no, bool $isThere) {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000]], $hasStart);
    RecordingParts::check($this->recording);
    $this->recording->update(['unconfirmed_at' => $no]);

    expect(FilmOrder::ofFilm($this->film) !== null)->toBe($isThere);
})->with([
    'no first line' => [false, '2026-11-10 09:00:31', false],
    'no first line, and no such no' => [false, null, true],
    'a no before the recorder stored' => [true, '2026-11-10 08:59:59', false],
    'a no in the first second' => [true, '2026-11-10 09:00:01', false],
]);

test('a recording that runs, or whose files are not checked, is in no order', function (array $values) {
    $this->recording->forceFill($values)->save();

    expect(FilmOrder::ofFilm($this->film))->toBeNull();
})->with(['it runs' => [['ended_at' => null, 'state' => 'running', 'stop_reason' => null]], 'an account went' => [['parts_checked_at' => null]], 'its files are gone' => [['parts_deleted_at' => '2026-11-10 09:00:00', 'size_bytes' => 0]]]);

test('all recordings of an event are in one film, in their order, and twenty at most', function () {
    $second = recordedSession($this->event, 'member');
    expect(array_column(FilmOrder::ofFilm($this->film)->content['recordings'], 'folder'))->toBe([$this->recording->cuid, $second->cuid]);

    $source = ['recording' => $second->cuid, 'list' => RecordingList::read($second->cuid), 'unconfirmedAt' => null, 'may' => static fn (): bool => true];
    $order = FilmOrder::from(array_fill(0, 22, $source), [$this->c['member']->cuid => 'M']);
    expect($order?->content['recordings'])->toHaveCount(20)->and($order?->lengthMs)->toBe(200_000)->and($order?->missingMs)->toBe(20_000);
});

test('a person has the name of today, and the letters of the avatar', function (string $name, string $letters, int $bytes) {
    $this->c['member']->forceFill(['name' => $name])->save();
    [$person] = array_values(array_filter(FilmOrder::ofFilm($this->film)->content['people'], fn (array $person): bool => $person['key'] === $this->c['member']->cuid));

    expect($person['letters'])->toBe($letters)->and(strlen($person['name']))->toBe($bytes)->and(mb_check_encoding($person['name'], 'UTF-8'))->toBeTrue();
})->with([
    'two words' => ['ada Maria lovelace', 'AL', 18],
    'one word' => ['ada', 'A', 3],
    'signs before the letters' => ['(Zed) "Öst"', 'ZÖ', 12],
    'no letter' => ['🙂', '🙂', 4],
    'spaces' => ['  ', '?', 2],
    'a very long one' => [str_repeat('é', 200), 'É', 400],
]);
