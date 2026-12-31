<?php

namespace App\Support\Rooms;

use Closure;
use Exception;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use stdClass;

/**
 * One call to a program of ours in media/ (#1938, #1939): HTTP and JSON, inside the Docker network. The clients of the recorder and of the
 * film maker say what they ask, and read the answer. Nothing of a request or of an answer goes to a log or into an exception.
 */
final readonly class MediaProgram
{
    private const int CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * The longest answer, the one of a film from twenty recordings, has about 2,000 bytes
     */
    private const int ANSWER_MAX_BYTES = 16_384;

    /**
     * @param  Closure(string): Exception  $silent  The exception for "no answer, or one that is no answer to the question"
     */
    public function __construct(
        private Factory $http,
        private string $setting,
        private string $url,
        #[SensitiveParameter] private string $secret,
        private Closure $silent,
    ) {}

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    public function send(int $seconds, callable $call): Response
    {
        $tooLarge = ($this->silent)('its answer is too large');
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
            throw $cause ?? ($this->silent)("no connection to {$this->setting}");
        }
        throw_if(strlen($answer->body()) > self::ANSWER_MAX_BYTES, $tooLarge);

        return $answer;
    }

    /**
     * The content of a good answer. A refusal has a word, and the client gives the exception for it
     *
     * @param  callable(string): Exception  $refused
     */
    public function content(Response $answer, callable $refused): stdClass
    {
        $content = $answer->object();
        if ($answer->successful() && $content instanceof stdClass) {
            return $content;
        }
        $word = self::word($answer);

        throw match ($word) {
            null => ($this->silent)('it answered with the status '.$answer->status()),
            'disk' => ($this->silent)('it cannot write in its volume'),
            default => $refused($word),
        };
    }

    /**
     * The word of a refusal, or null when something else answered
     */
    public static function word(Response $answer): ?string
    {
        $content = $answer->object();
        $word = $content instanceof stdClass ? $content->error ?? null : null;

        return is_string($word) ? $word : null;
    }

    public static function text(stdClass $content, string $name): string
    {
        $value = $content->{$name} ?? null;

        return is_string($value) ? $value : '';
    }

    public static function number(stdClass $content, string $name): int
    {
        $value = $content->{$name} ?? null;

        return is_int($value) ? $value : 0;
    }
}
