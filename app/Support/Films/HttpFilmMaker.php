<?php

namespace App\Support\Films;

use App\Contracts\Films\FilmMaker;
use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiFilmRefusal;
use App\Exceptions\FilmMakerException;
use App\Exceptions\FilmMakerRejectedException;
use App\Exceptions\FilmMakerUnavailableException;
use App\Support\Rooms\MediaProgram;
use App\Support\Rooms\RecorderStart;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use stdClass;

/**
 * The client of our film maker (media/, #1939): HTTP and JSON, inside the Docker network
 */
final readonly class HttpFilmMaker implements FilmMaker
{
    private const int TIMEOUT_SECONDS = 5;

    /**
     * To take an order, and to stop, wait until the work before is over
     */
    private const int LONG_TIMEOUT_SECONDS = 15;

    private MediaProgram $program;

    public function __construct(Factory $http, string $url, #[SensitiveParameter] string $secret)
    {
        $this->program = new MediaProgram($http, 'FILMS_URL', $url, $secret, static fn (string $reason): FilmMakerUnavailableException => new FilmMakerUnavailableException($reason));
    }

    public function make(string $film, FilmOrder $order): FilmState
    {
        RecorderStart::checkRecording($film);

        return self::stateOf($this->content($this->program->send(self::LONG_TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->put('/films/'.$film, $order->content))));
    }

    public function state(string $film): ?FilmState
    {
        RecorderStart::checkRecording($film);
        $answer = $this->program->send(self::TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->get('/films/'.$film));

        return $answer->notFound() && MediaProgram::word($answer) === 'unknown' ? null : self::stateOf($this->content($answer));
    }

    public function stop(string $film): void
    {
        RecorderStart::checkRecording($film);
        $answer = $this->program->send(self::LONG_TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->delete('/films/'.$film));
        // Only the film maker itself says that nothing works on it any more
        if ($answer->status() !== 204) {
            $this->content($answer);
            throw new FilmMakerUnavailableException('it did not confirm the stop');
        }
    }

    public function health(): FilmMakerHealth
    {
        $content = $this->content($this->program->send(self::TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->get('/health')));

        return new FilmMakerHealth(
            MediaProgram::text($content, 'version'),
            MediaProgram::number($content, 'order_version'),
            MediaProgram::number($content, 'free_bytes'),
            MediaProgram::text($content, 'busy'),
            MediaProgram::text($content, 'disk_mark'),
            MediaProgram::text($content, 'recordings_mark'),
        );
    }

    private function content(Response $answer): stdClass
    {
        return $this->program->content($answer, static function (#[SensitiveParameter] string $word) use ($answer): FilmMakerException {
            $content = $answer->object();

            return match (true) {
                $answer->unauthorized() => new FilmMakerUnavailableException('FILMS_SECRET must be the same in the .env of the application and in the .env of the media project'),
                // The media project has another version than the application for a while: no fault of a film
                $word === 'version' => new FilmMakerUnavailableException('it takes no order of this version'),
                default => new FilmMakerRejectedException(KnowiiFilmRefusal::tryFrom($word) ?? KnowiiFilmRefusal::Other, $content instanceof stdClass ? MediaProgram::text($content, 'film') ?: null : null),
            };
        });
    }

    private static function stateOf(stdClass $content): FilmState
    {
        $phase = KnowiiFilmPhase::tryFrom(MediaProgram::text($content, 'state'));
        $order = MediaProgram::text($content, 'order');
        if ($phase === null || $order === '') {
            throw new FilmMakerUnavailableException('its answer has no state of an order');
        }
        $recordings = [];
        foreach (is_array($content->recordings ?? null) ? $content->recordings : [] as $one) {
            if ($one instanceof stdClass) {
                $recordings[MediaProgram::text($one, 'folder')] = MediaProgram::number($one, 'from_ms');
            }
        }

        return new FilmState(
            $phase,
            $order,
            $phase === KnowiiFilmPhase::Failed ? KnowiiFilmProblem::ofWord(MediaProgram::text($content, 'code')) : null,
            MediaProgram::number($content, 'done_ms'),
            MediaProgram::number($content, 'length_ms'),
            MediaProgram::number($content, 'bytes'),
            MediaProgram::number($content, 'missing_ms'),
            $recordings,
        );
    }
}
