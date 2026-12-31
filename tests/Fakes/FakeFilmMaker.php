<?php

namespace Tests\Fakes;

use App\Contracts\Films\FilmMaker;
use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiFilmRefusal;
use App\Exceptions\FilmMakerException;
use App\Exceptions\FilmMakerRejectedException;
use App\Exceptions\FilmMakerUnavailableException;
use App\Support\Films\FilmMakerCheck;
use App\Support\Films\FilmMakerHealth;
use App\Support\Films\FilmOrder;
use App\Support\Films\FilmState;
use App\Support\Films\FilmWork;
use App\Support\Rooms\RecorderStart;
use Closure;
use Illuminate\Support\Facades\Storage;

/**
 * The film maker in memory (#1939), for the tests: a film is made when the test says so. FilmMakerContractTest runs the same cases against it
 * and against the real one, so change a rule here only with a case there. Its folders are the ones of the disk `media-films`.
 */
final class FakeFilmMaker implements FilmMaker
{
    /**
     * @var array<string, FilmState>
     */
    private array $films = [];

    /**
     * What it got, by the film
     *
     * @var array<string, array<string, mixed>>
     */
    public array $orders = [];

    /**
     * Each call that arrived, in its order: `make`, `state` or `stop`, and the film
     *
     * @var list<string>
     */
    public array $calls = [];

    /**
     * It gets no call
     */
    public bool $isAway = false;

    /**
     * What it says to the next orders
     */
    public ?KnowiiFilmRefusal $refusal = null;

    /**
     * What happens after the next call with this name
     *
     * @var array<string, Closure(): void>
     */
    public array $after = [];

    public function make(string $film, FilmOrder $order): FilmState
    {
        return $this->answer('make', $film, function () use ($film, $order): FilmState {
            if ($this->refusal !== null) {
                throw new FilmMakerRejectedException($this->refusal);
            }
            $busy = $this->busy();
            if ($busy !== '' && $busy !== $film) {
                throw new FilmMakerRejectedException(KnowiiFilmRefusal::Busy, $busy);
            }
            $sum = self::sumOf($order);
            if (($this->films[$film] ?? null)?->order !== $sum || $this->films[$film]->phase === KnowiiFilmPhase::Failed) {
                $this->films[$film] = new FilmState(KnowiiFilmPhase::Making, $sum, lengthMs: $order->lengthMs);
                Storage::disk(FilmWork::DISK)->put($film.'/xpiece', 'a piece');
            }
            $this->orders[$film] = $order->content;

            return $this->films[$film];
        });
    }

    public function state(string $film): ?FilmState
    {
        return $this->answer('state', $film, fn (): ?FilmState => $this->films[$film] ?? null);
    }

    public function stop(string $film): void
    {
        $this->answer('stop', $film, function () use ($film): void {
            if (($this->films[$film] ?? null)?->phase !== KnowiiFilmPhase::Done) {
                unset($this->films[$film]);
            }
        });
    }

    public function health(): FilmMakerHealth
    {
        return new FilmMakerHealth(FilmMakerCheck::LEAST_VERSION, FilmOrder::VERSION, 90_000_000_000, $this->isAway ? throw new FilmMakerUnavailableException('no connection to FILMS_URL') : $this->busy(), 'films-mark', 'work-mark');
    }

    /**
     * The film that it makes, or empty
     */
    public function busy(): string
    {
        return (string) array_find_key($this->films, static fn (FilmState $film): bool => $film->phase === KnowiiFilmPhase::Making);
    }

    /**
     * So much of the pictures is made
     */
    public function goesOn(string $film, int $doneMs): void
    {
        $this->films[$film] = new FilmState(KnowiiFilmPhase::Making, $this->films[$film]->order, doneMs: $doneMs, lengthMs: $this->films[$film]->lengthMs);
    }

    /**
     * The film is done, and its file is in its folder
     */
    public function done(string $film, int $missingMs = 0): void
    {
        $from = 0;
        $recordings = [];
        foreach ($this->orders[$film]['recordings'] as $recording) {
            $recordings[$recording['folder']] = $from;
            $from += $recording['end_ms'] + 1000;
        }
        $this->has($film, $this->films[$film]->order, $this->films[$film]->lengthMs, $missingMs, $recordings);
    }

    /**
     * It has this film since before the test
     *
     * @param  array<string, int>  $recordings
     */
    public function has(string $film, string $order, int $lengthMs = 10_000, int $missingMs = 0, array $recordings = []): void
    {
        $bytes = self::mp4($lengthMs);
        Storage::disk(FilmWork::DISK)->deleteDirectory($film);
        Storage::disk(FilmWork::DISK)->put($film.'/film.mp4', $bytes);
        $this->films[$film] = new FilmState(KnowiiFilmPhase::Done, $order, doneMs: $lengthMs, lengthMs: $lengthMs, bytes: strlen($bytes), missingMs: $missingMs, recordings: $recordings);
    }

    public function fails(string $film, KnowiiFilmProblem $problem): void
    {
        $this->films[$film] = new FilmState(KnowiiFilmPhase::Failed, $this->films[$film]->order, $problem, lengthMs: $this->films[$film]->lengthMs);
    }

    /**
     * It starts again: it forgets each film that is not done
     */
    public function restart(): void
    {
        $this->films = array_filter($this->films, static fn (FilmState $film): bool => $film->phase === KnowiiFilmPhase::Done);
    }

    /**
     * The start of an MP4 with a picture and a sound, as short as it can be
     */
    public static function mp4(int $lengthMs, string $picture = 'avc1', string $sound = 'mp4a'): string
    {
        $head = 'mvhd'.pack('N5', 0, 0, 0, 1000, $lengthMs).$picture.$sound;

        return pack('N', 12).'ftypisom'.pack('N', strlen($head) + 8).'moov'.$head.pack('N', 13).'mdatfilm!';
    }

    private static function sumOf(FilmOrder $order): string
    {
        return substr(hash('sha256', (string) json_encode([...$order->content, 'min_free_bytes' => 0])), 0, 40);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $answer
     * @return T
     *
     * @throws FilmMakerException
     */
    private function answer(string $call, string $film, Closure $answer): mixed
    {
        RecorderStart::checkRecording($film);
        $this->calls[] = "{$call} {$film}";
        throw_if($this->isAway, new FilmMakerUnavailableException('no connection to FILMS_URL'));
        $result = $answer();
        $after = $this->after[$call] ?? null;
        unset($this->after[$call]);
        if ($after !== null) {
            $after();
        }

        return $result;
    }
}
