<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderEnd;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\RecorderRefusedException;
use App\Exceptions\RecorderRejectedException;
use App\Exceptions\RecorderUnavailableException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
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
    private const int CONNECT_TIMEOUT_SECONDS = 2;

    private const int TIMEOUT_SECONDS = 5;

    /**
     * To enter a room, and to close the files, takes longer
     */
    private const int LONG_TIMEOUT_SECONDS = 10;

    /**
     * Its longest answer has about 250 bytes
     */
    private const int ANSWER_MAX_BYTES = 16_384;

    public function __construct(
        private Factory $http,
        private string $url,
        #[SensitiveParameter] private string $secret,
    ) {}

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
        throw_if(self::number($answer, 'number') !== $number, new RecorderUnavailableException('it did not confirm the list of the people'));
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
            self::text($content, 'version'),
            self::number($content, 'list_version'),
            self::number($content, 'free_bytes'),
            self::number($content, 'running'),
            self::text($content, 'disk_mark'),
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
        $tooLarge = new RecorderUnavailableException('its answer is too large');
        try {
            $answer = $call($this->http->baseUrl($this->url)
                ->withToken($this->secret)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout($seconds)
                ->withoutRedirecting()
                ->withOptions([
                    // It never packs an answer, and a small one could unpack to a large one
                    'decode_content' => false,
                    // An exception ends the connection
                    'progress' => static fn (int $total, int $loaded) => throw_if(max($total, $loaded) > self::ANSWER_MAX_BYTES, $tooLarge),
                ])
                ->acceptJson());
        } catch (HttpClientException $exception) {
            for ($cause = $exception; $cause !== null && $cause !== $tooLarge;) {
                $cause = $cause->getPrevious();
            }

            // Without the first exception: it holds the request
            throw $cause ?? new RecorderUnavailableException('no connection to RECORDER_URL');
        }
        throw_if(strlen($answer->body()) > self::ANSWER_MAX_BYTES, $tooLarge);

        return $answer;
    }

    private function known(Response $answer): ?RecorderState
    {
        return $answer->notFound() && self::word($answer) === KnowiiRecorderRefusal::Unknown->value ? null : self::stateOf($this->content($answer));
    }

    private function content(Response $answer): stdClass
    {
        $content = $answer->object();
        if ($answer->successful() && $content instanceof stdClass) {
            return $content;
        }
        $word = self::word($answer);

        throw match (true) {
            $word === null, $word === 'disk' => new RecorderUnavailableException($word === null ? 'it answered with the status '.$answer->status() : 'it cannot write in its volume'),
            $answer->unauthorized() => new RecorderRefusedException,
            default => new RecorderRejectedException(KnowiiRecorderRefusal::tryFrom($word) ?? KnowiiRecorderRefusal::Other),
        };
    }

    /**
     * The word of a refusal, or null when something else answered
     */
    private static function word(Response $answer): ?string
    {
        $content = $answer->object();
        $word = $content instanceof stdClass ? $content->error ?? null : null;

        return is_string($word) ? $word : null;
    }

    private static function stateOf(stdClass $content): RecorderState
    {
        $phase = KnowiiRecorderPhase::tryFrom(self::text($content, 'state')) ?? throw new RecorderUnavailableException('its answer has no state');
        $end = self::text($content, 'why');

        return new RecorderState(
            $phase,
            $end === '' ? null : KnowiiRecorderEnd::tryFrom($end) ?? KnowiiRecorderEnd::Other,
            self::number($content, 'at_ms'),
            self::number($content, 'bytes'),
            self::number($content, 'free_bytes'),
            self::number($content, 'people'),
            ($content->left_out ?? false) === true,
            ($content->away ?? false) === true,
        );
    }

    private static function text(stdClass $content, string $name): string
    {
        $value = $content->{$name} ?? null;

        return is_string($value) ? $value : '';
    }

    private static function number(stdClass $content, string $name): int
    {
        $value = $content->{$name} ?? null;

        return is_int($value) ? $value : 0;
    }
}
