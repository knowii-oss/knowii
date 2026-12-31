<?php

use App\Enums\KnowiiMediaSource;
use App\Models\Recording;
use App\Models\RecordingTrack;
use App\Models\User;
use App\Support\Films\FilmOrder;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingParts;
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
    expect(orderedFiles(FilmOrder::ofEvent($this->event->id)))->toBe(['member' => ['t1-1.mkv 100-8500'], 'other' => ['t3-1.mkv 100-8500']]);

    // The row of a file names somebody else than the list
    RecordingTrack::query()->where('file', 't3-1.mkv')->update(['user_id' => $member->id]);
    expect(orderedFiles(FilmOrder::ofEvent($this->event->id)))->toBe(['member' => ['t1-1.mkv 100-8500']]);

    // The proof is asked now, and not when the files were checked
    $this->recording->people()->where('user_id', $member->id)->delete();
    expect(FilmOrder::ofEvent($this->event->id))->toBeNull();
});

test('a no ends the time of a person half a second before the last file of the track, and a yes later is a time of its own', function () {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000], ['other', 't2-1.mkv', 0, 20_000], ['other', 't2-2.mkv', 20_000, 30_000], ['other', 't3-1.mkv', 45_000, 59_800], ['other', 't4-1.mkv', 59_500, 60_000]]);
    RecordingParts::check($this->recording);

    // t4 has nothing left
    expect(orderedFiles(FilmOrder::ofEvent($this->event->id)))->toBe([
        'member' => ['t1-1.mkv 0-59500'], 'other' => ['t2-1.mkv 0-20000', 't2-2.mkv 20000-29500', 't3-1.mkv 45000-59300'],
    ]);
});

test('a no that nobody could confirm ends the whole recording one second before it', function () {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000], ['other', 't2-1.mkv', 5_000, 20_000], ['other', 't3-1.mkv', 40_000, 59_000]]);
    RecordingParts::check($this->recording);
    // The recorder began a quarter of a second after 9:00
    $this->recording->update(['unconfirmed_at' => '2026-11-10 09:00:31']);
    $order = FilmOrder::ofEvent($this->event->id);

    expect(orderedFiles($order))->toBe(['member' => ['t1-1.mkv 0-29750'], 'other' => ['t2-1.mkv 5000-19500']])
        ->and($order?->content['recordings'][0]['end_ms'])->toBe(29_750)->and($order?->missingMs)->toBe(30_250);
});

test('without the moment where the recording begins, a no that nobody confirmed leaves nothing of it', function (bool $hasStart, ?string $no, bool $isThere) {
    filmListOf($this->recording, [['member', 't1-1.mkv', 0, 60_000]], $hasStart);
    RecordingParts::check($this->recording);
    $this->recording->update(['unconfirmed_at' => $no]);

    expect(FilmOrder::ofEvent($this->event->id) !== null)->toBe($isThere);
})->with([
    'no first line' => [false, '2026-11-10 09:00:31', false],
    'no first line, and no such no' => [false, null, true],
    'a no before the recorder stored' => [true, '2026-11-10 08:59:59', false],
    'a no in the first second' => [true, '2026-11-10 09:00:01', false],
]);

test('a recording that runs, or whose files are not checked, is in no order', function (array $values) {
    $this->recording->forceFill($values)->save();

    expect(FilmOrder::ofEvent($this->event->id))->toBeNull();
})->with(['it runs' => [['ended_at' => null, 'state' => 'running', 'stop_reason' => null]], 'an account went' => [['parts_checked_at' => null]], 'its files are gone' => [['parts_deleted_at' => '2026-11-10 09:00:00', 'size_bytes' => 0]]]);

test('all recordings of an event are in one film, in their order, and twenty at most', function () {
    $second = recordedSession($this->event, 'member');
    expect(array_column(FilmOrder::ofEvent($this->event->id)->content['recordings'], 'folder'))->toBe([$this->recording->cuid, $second->cuid]);

    $source = ['recording' => $second->cuid, 'list' => RecordingList::read($second->cuid), 'unconfirmedAt' => null, 'may' => static fn (): bool => true];
    $order = FilmOrder::from(array_fill(0, 22, $source), [$this->c['member']->cuid => 'M']);
    expect($order?->content['recordings'])->toHaveCount(20)->and($order?->lengthMs)->toBe(200_000)->and($order?->missingMs)->toBe(20_000);
});

test('a person has the name of today, and the letters of the avatar', function (string $name, string $letters, int $bytes) {
    $this->c['member']->forceFill(['name' => $name])->save();
    [$person] = array_values(array_filter(FilmOrder::ofEvent($this->event->id)->content['people'], fn (array $person): bool => $person['key'] === $this->c['member']->cuid));

    expect($person['letters'])->toBe($letters)->and(strlen($person['name']))->toBe($bytes)->and(mb_check_encoding($person['name'], 'UTF-8'))->toBeTrue();
})->with([
    'two words' => ['ada Maria lovelace', 'AL', 18],
    'one word' => ['ada', 'A', 3],
    'signs before the letters' => ['(Zed) "Öst"', 'ZÖ', 12],
    'no letter' => ['🙂', '🙂', 4],
    'spaces' => ['  ', '?', 2],
    'a very long one' => [str_repeat('é', 200), 'É', 400],
]);
