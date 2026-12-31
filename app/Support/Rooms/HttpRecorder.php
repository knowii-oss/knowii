<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderEnd;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRefusedException;
use App\Exceptions\RecorderRejectedException;
use App\Exceptions\RecorderUnavailableException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use stdClass;

/**
 * The client of our recorder (media/, #1938): HTTP and JSON, inside the Docker network. Nothing of a request or of an answer goes to
 * a log or into an exception.
 */
final readonly class HttpRecorder implements Recorder
{
    private const int TIMEOUT_SECONDS = 5;

    /**
     * To enter a room, and to close the files, takes longer
     */
    private const int LONG_TIMEOUT_SECONDS = 10;

    private MediaProgram $program;

    public function __construct(Factory $http, string $url, #[SensitiveParameter] string $secret)
    {
        $this->program = new MediaProgram($http, 'RECORDER_URL', $url, $secret, static fn (string $reason): RecorderUnavailableException => new RecorderUnavailableException($reason));
    }

    public function start(RecorderStart $start): RecorderState
    {
        return self::stateOf($this->content($this->post($start->recording, 'start', self::LONG_TIMEOUT_SECONDS, [
            'token' => $start->place,
            'min_free_bytes' => $start->minFreeBytes,
            'max_seconds' => $start->maxSeconds,
        ])));
    }

    public function people(string $recording, int $number, array $people): void
    {
        RecorderStart::checkRecording($recording);
        $body = ['number' => $number, 'people' => $people];
        $answer = $this->content($this->send(self::TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->put("/recordings/{$recording}/people", $body)));
        // Only the recorder itself confirms a list
        throw_if(MediaProgram::number($answer, 'number') !== $number, new RecorderUnavailableException('it did not confirm the list of the people'));
    }

    public function store(string $recording, int $list): RecorderState
    {
        return self::stateOf($this->content($this->post($recording, 'store', self::TIMEOUT_SECONDS, ['list' => $list])));
    }

    public function state(string $recording): ?RecorderState
    {
        RecorderStart::checkRecording($recording);

        return $this->known($this->send(self::TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->get("/recordings/{$recording}")));
    }

    public function stop(string $recording): ?RecorderState
    {
        return $this->known($this->post($recording, 'stop', self::LONG_TIMEOUT_SECONDS));
    }

    public function health(): RecorderHealth
    {
        $content = $this->content($this->send(self::TIMEOUT_SECONDS, static fn (PendingRequest $request): Response => $request->get('/health')));

        return new RecorderHealth(
            MediaProgram::text($content, 'version'),
            MediaProgram::number($content, 'list_version'),
            MediaProgram::number($content, 'free_bytes'),
            MediaProgram::number($content, 'running'),
            MediaProgram::text($content, 'disk_mark'),
        );
    }

    /**
     * @param  array<string, string|int>  $body
     */
    private function post(string $recording, string $act, int $seconds, #[SensitiveParameter] array $body = []): Response
    {
        RecorderStart::checkRecording($recording);

        return $this->send($seconds, static fn (PendingRequest $request): Response => $request->post("/recordings/{$recording}/{$act}", $body));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(int $seconds, callable $call): Response
    {
        return $this->program->send($seconds, $call);
    }

    private function known(Response $answer): ?RecorderState
    {
        return $answer->notFound() && MediaProgram::word($answer) === KnowiiRecorderRefusal::Unknown->value ? null : self::stateOf($this->content($answer));
    }

    private function content(Response $answer): stdClass
    {
        return $this->program->content($answer, static fn (#[SensitiveParameter] string $word): RecorderException => $answer->unauthorized()
            ? new RecorderRefusedException
            : new RecorderRejectedException(KnowiiRecorderRefusal::tryFrom($word) ?? KnowiiRecorderRefusal::Other));
    }

    private static function stateOf(stdClass $content): RecorderState
    {
        $phase = KnowiiRecorderPhase::tryFrom(MediaProgram::text($content, 'state')) ?? throw new RecorderUnavailableException('its answer has no state');
        $end = MediaProgram::text($content, 'why');

        return new RecorderState(
            $phase,
            $end === '' ? null : KnowiiRecorderEnd::tryFrom($end) ?? KnowiiRecorderEnd::Other,
            MediaProgram::number($content, 'at_ms'),
            MediaProgram::number($content, 'bytes'),
            MediaProgram::number($content, 'free_bytes'),
            MediaProgram::number($content, 'people'),
            ($content->away ?? false) === true,
        );
    }
}
