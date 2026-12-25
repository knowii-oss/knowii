<?php

namespace Tests\Fixtures\Mail;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * A mail server for the tests of the SMTP transport (#1393): each connection gives its answers in their order, then the
 * server closes it. The transport is the real one. Nothing goes to the network.
 */
final class ScriptedMailServer extends AbstractStream
{
    public const array HELLO = ['220 hello', '250 hello'];

    // The sender, the recipient, DATA, the content
    public const array TAKES_THE_MAIL = ['250 ok', '250 ok', '354 go', '250 ok'];

    /**
     * The side of the server: the connection stays open for the client while this lives
     *
     * @var resource|null
     */
    private $server;

    /**
     * @param  list<list<string>>  $connections  the answers of each connection
     */
    public function __construct(private array $connections) {}

    /**
     * The real SMTP transport, connected to this server
     *
     * @param  list<list<string>>  $connections
     */
    public static function transport(array $connections, string $username = ''): EsmtpTransport
    {
        $transport = new EsmtpTransport('mail.example.com', 587, false, null, null, new self($connections));

        return $transport->setUsername($username)->setPassword('not-a-password');
    }

    public function initialize(): void
    {
        [$client, $this->server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: throw new \RuntimeException('No pair of sockets');
        fwrite($this->server, implode('', array_map(static fn (string $answer): string => $answer."\r\n", array_shift($this->connections) ?? [])));
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);
        $this->stream = $this->in = $this->out = $client;
    }

    // What the transport asks from a stream of the network

    public function disableTls(): static
    {
        return $this;
    }

    public function isTLS(): bool
    {
        return false;
    }

    public function setHost(string $host): static
    {
        return $this;
    }

    public function setPort(int $port): static
    {
        return $this;
    }

    protected function getReadConnectionDescription(): string
    {
        return 'mail.example.com:587';
    }
}
