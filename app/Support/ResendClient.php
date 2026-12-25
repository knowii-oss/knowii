<?php

namespace App\Support;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Resend\Client;
use Resend\Contracts\Client as ClientContract;
use Resend\Email;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;

/**
 * The client of the mail provider behind the transport `resend` (#1393, ADR 0084). It does two things more than the client
 * of the SDK:
 *
 * - the idempotency key: the transport of the framework has no option for it, so a notification mail carries it as a header
 *   (KEY_HEADER). The client takes the header out of the mail and gives the value as the option of the request. A mail
 *   without the header (account mail) goes without a key;
 * - the timeouts: a provider that does not answer cannot hold a worker until the end of its job.
 */
final class ResendClient implements ClientContract
{
    public const string KEY_HEADER = 'Resend-Idempotency-Key';

    public const int CONNECT_TIMEOUT_SECONDS = 5;

    public const int TIMEOUT_SECONDS = 20;

    /**
     * The transport of the framework calls `$client->emails->send()`, and nothing else
     */
    public readonly self $emails;

    public function __construct(private readonly Client $client)
    {
        $this->emails = $this;
    }

    /**
     * @param  (callable(RequestInterface, array<array-key, scalar|array<array-key, scalar|null>|object|null>): PromiseInterface)|null  $handler  The HTTP handler, for the tests: they never call the network
     */
    public static function withKey(string $key, ?callable $handler = null): self
    {
        $baseUri = getenv('RESEND_BASE_URL');
        $options = ['timeout' => self::TIMEOUT_SECONDS, 'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS];
        if ($handler !== null) {
            $options['handler'] = $handler;
        }

        return new self(new Client(new HttpTransporter(
            new GuzzleClient($options),
            BaseUri::from(is_string($baseUri) && $baseUri !== '' ? $baseUri : 'api.resend.com'),
            Headers::withAuthorization(ApiKey::from($key)),
        )));
    }

    /**
     * @param  array{headers?: array<string, string>, ...}  $parameters  the mail as the transport of the framework builds it
     */
    public function send(array $parameters): Email
    {
        $key = $parameters['headers'][self::KEY_HEADER] ?? null;
        unset($parameters['headers'][self::KEY_HEADER]);

        return $this->client->emails->send($parameters, $key === null ? [] : ['idempotency_key' => $key]);
    }
}
