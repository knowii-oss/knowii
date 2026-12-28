<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerUnavailableException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Str;

/**
 * The check `rooms` of `app:health` (#1930): the media server answers the application, knows its key and its secret, has the same
 * time, and its public address leads to it. The media server writes no log, so this is where an operator finds the cause: each
 * text names the setting or the part to look at, and never a value.
 *
 * What it cannot see: the ports of the voices and the pictures, because a firewall in front of the server shows only from outside
 * (SELF_HOSTING.md, "Live rooms", "When it does not work").
 */
final readonly class MediaServerCheck
{
    /**
     * A place holds two minutes, and a removal counts in seconds
     */
    public const int CLOCK_MAX_DIFFERENCE_SECONDS = 10;

    /**
     * The public address goes over the DNS, the certificate and the proxy, and no job of the live updates waits for this check
     */
    private const int PUBLIC_TIMEOUT_SECONDS = 5;

    public function __construct(private MediaServer $mediaServer, private Factory $http) {}

    /**
     * The first problem, or null
     */
    public function problem(): ?string
    {
        try {
            // The clock first: it needs no key, and a wrong one also refuses the next call
            $difference = (int) abs($this->mediaServer->clock()->getTimestamp() - now()->getTimestamp());
            if ($difference > self::CLOCK_MAX_DIFFERENCE_SECONDS) {
                return "The clocks of the application and of the media server differ by {$difference} seconds, and ".self::CLOCK_MAX_DIFFERENCE_SECONDS.' is the most. Set the time of both servers (timedatectl).';
            }
            // A call with the key and the secret
            $this->mediaServer->rooms();
        } catch (MediaServerUnavailableException $exception) {
            return $exception->getMessage().' Is ROOMS_API_URL right, and does the media project run?';
        } catch (MediaServerException $exception) {
            return $exception->getMessage();
        }

        return $this->publicAddressProblem();
    }

    /**
     * A place in a room that does not exist: only the media server of this instance answers with these words
     */
    private function publicAddressProblem(): ?string
    {
        $place = $this->mediaServer->signPlace(new MediaPlace('health-'.Str::lower(Str::random(16)), 'health', [KnowiiMediaSource::Microphone]));
        try {
            $answer = $this->http->baseUrl(RoomsSettings::publicHttpUrl())
                ->connectTimeout(LiveKitMediaServer::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::PUBLIC_TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->get('/rtc/validate', ['access_token' => $place]);
        } catch (HttpClientException $exception) {
            return 'ROOMS_URL does not lead to the media server: '.self::connectionProblem($exception->getMessage()).'.';
        }

        if ($answer->notFound() && str_contains($answer->body(), 'requested room does not exist')) {
            return null;
        }

        return match (true) {
            $answer->unauthorized() => 'ROOMS_URL leads to another media server: this one refuses the key and the secret of the application.',
            in_array($answer->status(), [502, 503, 504], true) => "ROOMS_URL leads to a proxy that does not reach the media server (status {$answer->status()}). Is the port of its site KNOWII_ROOMS_PORT of the media project?",
            default => "ROOMS_URL leads to something else than the media server (status {$answer->status()}). Look at the site of this name in the proxy.",
        };
    }

    /**
     * What the number of the error of cURL means. Its text holds the address of the request, so it is not shown
     */
    private static function connectionProblem(string $message): string
    {
        $number = preg_match('/cURL error (\d+)/', $message, $match) === 1 ? (int) $match[1] : 0;

        return match ($number) {
            6 => 'the name is not in the DNS',
            7 => 'nothing answers on its port. Look at the proxy and at the firewall',
            28 => 'no answer in time. A firewall can do this',
            35, 51, 58, 60, 77 => 'the certificate of the name is not valid',
            0 => 'its answer breaks off',
            default => 'the connection failed (cURL error '.$number.')',
        };
    }
}
