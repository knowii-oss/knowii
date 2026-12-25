<?php

namespace App\Support;

use App\Enums\KnowiiMailSendAnswer;
use GuzzleHttp\Exception\ConnectException;
use Resend\Exceptions\ErrorException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * Reads what a failed send means in its chain of exceptions (#1393, ADR 0084), like MailQuotaRefusal. An allow list: only a
 * clear refusal, a connection that was never made and a mail server that did not get the content mean that the mail did not go. A timeout, a closed connection, an
 * error of the server and an answer that nobody can read are `unsure`: the mail can be in the mailbox.
 */
final class MailSendAnswer
{
    /**
     * The provider knows the key with another content: it got a request with this key before
     */
    public const string KEY_OF_ANOTHER_CONTENT = 'invalid_idempotent_request';

    /**
     * The statuses of the provider that refuse a mail. 408 (a timeout) and 409 (the key) are not here
     *
     * @var list<int>
     */
    private const array REFUSALS = [400, 401, 403, 404, 405, 413, 415, 422, 429, 451];

    /**
     * The cURL errors before a request leaves: the name of the host (6), the connection (7), the TLS handshake (35). A timeout
     * (28) is not here: the class of the error is the same, and the request can be at the provider
     *
     * @var list<int>
     */
    private const array NO_CONNECTION = [6, 7, 35];

    /**
     * The start of the message of a mail server that cannot be reached (Symfony gives this error no class and no code)
     */
    private const string NO_CONNECTION_TO_THE_SERVER = 'Connection could not be established with host';

    /**
     * The chain of previous exceptions is read this deep at most
     */
    private const int MAX_DEPTH = 10;

    public static function of(Throwable $exception): KnowiiMailSendAnswer
    {
        if (! self::reachedTheTransport($exception)) {
            // The mail could not be built: nothing was handed over
            return KnowiiMailSendAnswer::NotSent;
        }

        $current = $exception;
        for ($depth = 0; $current !== null && $depth < self::MAX_DEPTH; $depth++) {
            $answer = self::read($current);
            if ($answer !== null) {
                return $answer;
            }
            $current = $current->getPrevious();
        }

        return KnowiiMailSendAnswer::Unsure;
    }

    /**
     * What this one exception says, or null when it says nothing
     */
    private static function read(Throwable $exception): ?KnowiiMailSendAnswer
    {
        if ($exception instanceof ErrorException) {
            try {
                $isKey = $exception->getErrorType() === self::KEY_OF_ANOTHER_CONTENT;
                $status = $exception->getErrorCode();
            } catch (Throwable) {
                // An error of the provider without a type or a status
                return KnowiiMailSendAnswer::Unsure;
            }

            return match (true) {
                $isKey => KnowiiMailSendAnswer::AlreadyKnown,
                in_array($status, self::REFUSALS, true) => KnowiiMailSendAnswer::NotSent,
                default => KnowiiMailSendAnswer::Unsure,
            };
        }

        $isNotSent = match (true) {
            $exception instanceof ConnectException => in_array($exception->getHandlerContext()['errno'] ?? null, self::NO_CONNECTION, true),
            // A mail server that answers with an error code took nothing
            $exception instanceof UnexpectedResponseException && $exception->getCode() >= 400 => true,
            $exception instanceof TransportException => str_starts_with($exception->getMessage(), self::NO_CONNECTION_TO_THE_SERVER)
                || self::endedBeforeTheContent($exception->getDebug())
                || self::endedAtTheStart($exception),
            default => false,
        };

        return $isNotSent ? KnowiiMailSendAnswer::NotSent : null;
    }

    /**
     * The conversation with a mail server that Symfony keeps in the error: each line starts with its time between brackets.
     * Without the command DATA, no content was handed over (a refused sign-in, a connection that the server closed). An
     * empty text says nothing here (endedAtTheStart()). The error of a list of mailers (`failover`, `roundrobin`) starts with the name of a mailer,
     * and says nothing either: one of them can have lost its answer
     */
    private static function endedBeforeTheContent(string $conversation): bool
    {
        return str_starts_with($conversation, '[') && ! str_contains($conversation, '> DATA');
    }

    /**
     * The send failed while it opened the connection: the server closed it, or did not answer, before its greeting, so the
     * conversation is empty. The trace says it: the send of the mail called the start. A start that follows a mail (the
     * restart after a number of mails) comes from another place, and says nothing: the server took that mail
     */
    private static function endedAtTheStart(TransportException $exception): bool
    {
        $caller = null;
        foreach (array_reverse($exception->getTrace()) as $frame) {
            $isSmtp = is_a($frame['class'] ?? '', SmtpTransport::class, true);
            if ($isSmtp && $frame['function'] === 'start' && $caller === 'doSend') {
                return true;
            }
            $caller = $isSmtp ? $frame['function'] : null;
        }

        return false;
    }

    private static function reachedTheTransport(Throwable $exception): bool
    {
        if ($exception instanceof TransportExceptionInterface) {
            return true;
        }
        // An error of PHP inside the transport, for example an answer without an id
        foreach ($exception->getTrace() as $frame) {
            if (is_a($frame['class'] ?? '', TransportInterface::class, true)) {
                return true;
            }
        }

        return false;
    }
}
