<?php

namespace Tests\Fakes;

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderEnd;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRejectedException;
use App\Exceptions\RecorderUnavailableException;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\MediaTrack;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecorderHealth;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecorderState;
use App\Support\Rooms\RecordingList;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The recorder in memory (#1938, ADR 0094), for the tests. It is in the rooms of a FakeMediaServer and follows the clock of the test.
 * RecorderContractTest runs the same cases against it and against the real one, so change a rule here only with a case there.
 *
 * It writes no file: `RecordingList` has tests with the list of a real recorder. It never stops because nobody asks it, which the
 * real one does after four minutes. And it keeps no list after a start that was refused, which the real one does for ten minutes.
 */
final class FakeRecorder implements Recorder
{
    private const int MOST_RUNNING = 4;

    private const int BYTES_PER_SECOND = 100_000;

    public int $freeBytes = 100_000_000_000;

    /**
     * The recorder has no connection to the media server: it stores nobody, and it does not see what happens in a room
     */
    public bool $isMediaServerAway = false;

    /**
     * @var array<string, array{room: string, identity: string, minFree: int, maxSeconds: int, phase: KnowiiRecorderPhase, end: KnowiiRecorderEnd|null, storesFrom: CarbonImmutable|null, storedMs: int, people: int, list: int, allowed: list<RecordedPerson>}>
     */
    private array $recordings = [];

    private int $failures = 0;

    /**
     * Each call that arrived, in its order, also the ones that got no answer: its name, the recording, and what it said
     *
     * @var list<array{0: string, 1: string, 2: int, 3: list<RecordedPerson>}>
     */
    public array $calls = [];

    /**
     * What happens before the next call of this name
     *
     * @var array<string, Closure(): void>
     */
    private array $before = [];

    /**
     * The recorder is older than this application
     */
    public string $version = RecorderCheck::LEAST_VERSION;

    /**
     * The names that have a folder: it stays when the recorder starts again
     *
     * @var list<string>
     */
    private array $folders = [];

    public function __construct(private readonly FakeMediaServer $mediaServer) {}

    /**
     * The next calls get no answer
     */
    public function fail(int $times = 1): void
    {
        $this->failures = $times;
    }

    /**
     * Something happens at the moment when the next call of this name arrives
     *
     * @param  Closure(): void  $do
     */
    public function before(string $call, Closure $do): void
    {
        $this->before[$call] = $do;
    }

    /**
     * Who may be stored of a recording now, by the last list
     *
     * @return list<string> The accounts
     */
    public function allowed(string $recording): array
    {
        return array_column($this->recordings[$recording]['allowed'] ?? [], 'person');
    }

    /**
     * The recorder starts again: it knows no recording, and the folders stay
     */
    public function restart(): void
    {
        foreach ($this->recordings as $recording) {
            $this->mediaServer->leave($recording['room'], $recording['identity']);
        }
        $this->recordings = [];
    }

    public function start(RecorderStart $start): RecorderState
    {
        $this->answer('start', $start->recording);
        $known = $this->look($start->recording);
        if ($known !== null) {
            return $known->phase === KnowiiRecorderPhase::Stopped ? throw new RecorderRejectedException(KnowiiRecorderRefusal::Ended) : $known;
        }
        $running = array_filter(array_keys($this->recordings), fn (string $name): bool => $this->look($name)?->phase !== KnowiiRecorderPhase::Stopped);
        throw_if(count($running) >= self::MOST_RUNNING, new RecorderRejectedException(KnowiiRecorderRefusal::Busy));
        throw_if($this->freeBytes < $start->minFreeBytes, new RecorderRejectedException(KnowiiRecorderRefusal::Space));
        throw_if(in_array($start->recording, $this->folders, true), new RecorderRejectedException(KnowiiRecorderRefusal::Ended));
        throw_if($this->mediaServer->join($start->place) !== 101, new RecorderRejectedException(KnowiiRecorderRefusal::Refused));

        [$room, $identity] = FakeMediaServer::placeOf($start->place);
        $this->folders[] = $start->recording;
        $this->recordings[$start->recording] = [
            'room' => $room, 'identity' => $identity, 'minFree' => $start->minFreeBytes, 'maxSeconds' => $start->maxSeconds,
            'phase' => KnowiiRecorderPhase::Ready, 'end' => null, 'storesFrom' => null, 'storedMs' => 0, 'people' => 0, 'list' => 0, 'allowed' => [],
        ];

        return $this->look($start->recording) ?? throw new RecorderRejectedException(KnowiiRecorderRefusal::Unknown);
    }

    public function people(string $recording, int $number, array $people): void
    {
        RecorderStart::checkRecording($recording);
        $this->answer('people', $recording, $number, $people);
        $state = $this->look($recording) ?? throw new RecorderRejectedException(KnowiiRecorderRefusal::Unknown);
        $one = $this->recordings[$recording];
        $refusal = match (true) {
            $number < 1, count(array_unique(array_column($people, 'session'))) !== count($people) => KnowiiRecorderRefusal::Other,
            $state->phase === KnowiiRecorderPhase::Stopped => KnowiiRecorderRefusal::Ended,
            $number < $one['list'] => KnowiiRecorderRefusal::Newer,
            $number === $one['list'] && self::sorted($people) != self::sorted($one['allowed']) => KnowiiRecorderRefusal::Number,
            default => null,
        };
        throw_if($refusal !== null, new RecorderRejectedException($refusal ?? KnowiiRecorderRefusal::Other));
        $this->recordings[$recording]['list'] = $number;
        $this->recordings[$recording]['allowed'] = $people;
    }

    public function store(string $recording, int $list): RecorderState
    {
        RecorderStart::checkRecording($recording);
        $this->answer('store', $recording, $list);
        $state = $this->look($recording) ?? throw new RecorderRejectedException(KnowiiRecorderRefusal::Unknown);
        throw_if($state->phase === KnowiiRecorderPhase::Stopped, new RecorderRejectedException(KnowiiRecorderRefusal::Ended));
        throw_if($state->phase === KnowiiRecorderPhase::Ready && $this->recordings[$recording]['list'] < $list, new RecorderRejectedException(KnowiiRecorderRefusal::List));
        $this->recordings[$recording]['phase'] = KnowiiRecorderPhase::Recording;
        $this->recordings[$recording]['storesFrom'] ??= CarbonImmutable::now();

        return $this->look($recording) ?? $state;
    }

    public function state(string $recording): ?RecorderState
    {
        RecorderStart::checkRecording($recording);
        $this->answer('state', $recording);

        return $this->look($recording);
    }

    public function stop(string $recording): ?RecorderState
    {
        RecorderStart::checkRecording($recording);
        $this->answer('stop', $recording);
        if ($this->look($recording)?->phase !== KnowiiRecorderPhase::Stopped && isset($this->recordings[$recording])) {
            $this->end($recording, KnowiiRecorderEnd::Asked);
        }

        return $this->look($recording);
    }

    public function health(): RecorderHealth
    {
        $this->answer('health');

        return new RecorderHealth($this->version, RecordingList::VERSION, $this->freeBytes, count(array_filter($this->recordings, static fn (array $one): bool => $one['phase'] !== KnowiiRecorderPhase::Stopped)), 'the-mark-of-the-tests');
    }

    /**
     * What a recording is now: its room, its time and the disk can have ended it since the last look
     */
    private function look(string $recording): ?RecorderState
    {
        $one = $this->recordings[$recording] ?? null;
        if ($one === null) {
            return null;
        }
        if ($one['phase'] !== KnowiiRecorderPhase::Stopped) {
            $people = $this->mediaServer->peopleIn($one['room']);
            $others = array_filter($people ?? [], static fn (MediaPerson $person): bool => $person->identity !== $one['identity']);
            $stored = $this->isMediaServerAway ? [] : array_filter($others, static fn (MediaPerson $person): bool => array_any($person->tracks, static fn (MediaTrack $track): bool => self::mayStore($one['allowed'], $person, $track)));
            $isStoring = $one['phase'] === KnowiiRecorderPhase::Recording;
            $this->recordings[$recording]['people'] = $isStoring ? count($stored) : 0;
            $end = match (true) {
                ! $this->isMediaServerAway && ($people === null || count($others) === count($people)) => KnowiiRecorderEnd::RoomEnded,
                $this->freeBytes < $one['minFree'] => KnowiiRecorderEnd::DiskFull,
                ($one['storesFrom']?->diffInSeconds(CarbonImmutable::now()) ?? 0) >= $one['maxSeconds'] => KnowiiRecorderEnd::TooLong,
                default => null,
            };
            if ($end !== null) {
                $this->end($recording, $end);
            }
        }
        $one = $this->recordings[$recording];
        $storedMs = $one['phase'] === KnowiiRecorderPhase::Recording ? (int) $one['storesFrom']?->diffInMilliseconds(CarbonImmutable::now()) : $one['storedMs'];

        return new RecorderState($one['phase'], $one['end'], $storedMs, intdiv($storedMs * self::BYTES_PER_SECOND, 1000), $this->freeBytes, $one['people'], $this->isMediaServerAway && $one['phase'] !== KnowiiRecorderPhase::Stopped);
    }

    /**
     * What a list allows, whatever its order
     *
     * @param  list<RecordedPerson>  $people
     * @return array<string, list<mixed>>
     */
    private static function sorted(array $people): array
    {
        $all = [];
        foreach ($people as $one) {
            $all[$one->session] = [$one->person, $one->microphone, $one->camera, collect($one->screens)->sort()->values()->all()];
        }

        return $all;
    }

    /**
     * @param  list<RecordedPerson>  $allowed
     */
    private static function mayStore(array $allowed, MediaPerson $person, MediaTrack $track): bool
    {
        return array_any($allowed, static fn (RecordedPerson $one): bool => $one->session === $person->session && $one->person === $person->identity && match ($track->source) {
            KnowiiMediaSource::Microphone => $one->microphone,
            KnowiiMediaSource::Camera => $one->camera,
            default => in_array($track->id, $one->screens, true),
        });
    }

    private function end(string $recording, KnowiiRecorderEnd $end): void
    {
        $one = $this->recordings[$recording];
        $this->mediaServer->leave($one['room'], $one['identity']);
        if ($one['storesFrom'] === null) {
            // Nothing was stored, so no folder stays
            $this->folders = array_values(array_diff($this->folders, [$recording]));
        }
        $this->recordings[$recording] = [
            ...$one, 'phase' => KnowiiRecorderPhase::Stopped, 'end' => $end, 'people' => 0,
            'storedMs' => (int) $one['storesFrom']?->diffInMilliseconds(CarbonImmutable::now()),
        ];
    }

    /**
     * @param  list<RecordedPerson>  $people
     *
     * @throws RecorderException
     */
    private function answer(string $call, string $recording = '', int $number = 0, array $people = []): void
    {
        $do = $this->before[$call] ?? null;
        unset($this->before[$call]);
        if ($do !== null) {
            $do();
        }
        $this->calls[] = [$call, $recording, $number, $people];
        if ($this->failures > 0) {
            $this->failures--;
            throw new RecorderUnavailableException('no connection to RECORDER_URL');
        }
    }
}
