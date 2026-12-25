<?php

namespace Tests\Fixtures\Mail;

use ArrayObject;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A mail server that takes each mail, then loses its answer: nobody knows whether the mail went (ADR 0084). It has no
 * idempotency key.
 */
class LosingTransport extends AbstractTransport
{
    /**
     * @param  ArrayObject<int, string>  $taken  the text of each mail that the server took
     */
    public function __construct(private readonly ArrayObject $taken)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $this->taken->append($message->toString());

        throw new TransportException('Connection to "mail.example.com" timed out.');
    }

    public function __toString(): string
    {
        return 'losing';
    }
}
