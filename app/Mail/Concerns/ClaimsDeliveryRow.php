<?php

namespace App\Mail\Concerns;

use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailSendAnswer;
use App\Models\MailDelivery;
use App\Models\User;
use App\Support\MailSendAnswer;
use App\Support\NotificationMailGate;
use App\Support\ResendClient;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A queued mail that goes out at most once (ADR 0054 point 25, ADR 0084 points 14 to 17): the notification mail
 * (NotificationMail), the emails about a decision on a report (ModerationMail, #1480) and the mail to the operator about a
 * report "Against the law" (IllegalContentReported).
 *
 * - The claim: just before the send, the job takes its row of the delivery log from `queued` or `failed` to `sending`, in
 *   one conditional update. A run that finds another state ends without a send: another run sent the mail or sends it.
 * - The answer that did not arrive (MailSendAnswer): the row is `unsure`, and the mail counts as sent. With the transport
 *   `resend`, the mail carries an idempotency key (the cuid of its row): the next try sends the same key, so the provider
 *   sends one mail at most. Another transport has no key, and the mail is not tried again.
 *
 * @phpstan-require-extends Mailable
 */
trait ClaimsDeliveryRow
{
    use HasDeliveryRow;

    /**
     * The states of a mail that a run can claim: no run sends it, and no mailbox has it
     */
    private const array CLAIMABLE = [KnowiiMailDeliveryStatus::Queued, KnowiiMailDeliveryStatus::Failed];

    /**
     * The transport of this send takes an idempotency key
     */
    private bool $hasKey = false;

    /**
     * The answer to an earlier try of this mail did not arrive: it can be in the mailbox, whatever the next tries say
     */
    private bool $wasUnsure = false;

    /**
     * The account whose lock the claim takes, or null for a mail that belongs to no account
     */
    abstract protected function claimAccount(): ?User;

    /**
     * The last check, in the transaction of the claim: it sets the address of the mail, and gives the values to write on the
     * claimed row next to its state. Null when the mail may not go: the method wrote why
     *
     * @param  ?User  $account  the account, read again under its lock
     * @return ?array{kind?: string, claimed_at?: CarbonInterface}
     */
    abstract protected function readyToSend(MailDelivery $row, ?User $account): ?array;

    /**
     * How the log names the mail: "A notification mail"
     */
    abstract protected function logName(): string;

    /**
     * {@inheritDoc}
     */
    public function send($mailer)
    {
        if ($this->deliveryCuid === null) {
            $this->recordDelivery($this->claimAccount());
        }

        return $this->sendClaimed($mailer);
    }

    /**
     * The row of the delivery log, and with the transport `resend` the idempotency key, which the client takes out of the mail
     */
    public function headers(): Headers
    {
        return new Headers(text: $this->deliveryHeaders() + $this->keyHeader());
    }

    /**
     * An earlier try of this mail sent it, or can have sent it: its row stays as it is, and no log line says that it was not
     * sent
     */
    public function canBeInTheMailbox(): bool
    {
        return $this->deliveryCuid !== null
            && MailDelivery::query()->where('cuid', $this->deliveryCuid)->whereIn('status', NotificationMailGate::COUNTED)->exists();
    }

    /**
     * Sets the state of the row of the delivery log. Never throws. Only a claimed mail is sent, failed or unsure, and only
     * a mail that is not claimed is held or skipped: a claimed mail can be in the mailbox, so it stays counted
     */
    public function markDelivery(KnowiiMailDeliveryStatus $status): void
    {
        if ($this->deliveryCuid === null) {
            return;
        }

        $from = in_array($status, [KnowiiMailDeliveryStatus::Held, KnowiiMailDeliveryStatus::Skipped], true) ? self::CLAIMABLE : [KnowiiMailDeliveryStatus::Sending];
        $sentAt = $status === KnowiiMailDeliveryStatus::Sent ? ['sent_at' => now()] : [];
        try {
            MailDelivery::query()->where('cuid', $this->deliveryCuid)->whereIn('status', $from)->update(['status' => $status->value, 'updated_at' => now()] + $sentAt);
        } catch (Throwable $exception) {
            Log::error('The state of a row of the delivery log could not be written', ['delivery' => $this->deliveryCuid, 'exception' => $exception::class]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function keyHeader(): array
    {
        return $this->hasKey && $this->deliveryCuid !== null ? [ResendClient::KEY_HEADER => $this->deliveryCuid] : [];
    }

    /**
     * Claims the row of the delivery log, then sends
     *
     * @param  MailFactory|\Illuminate\Contracts\Mail\Mailer  $mailer
     * @return SentMessage|null
     */
    private function sendClaimed($mailer)
    {
        $sender = $mailer instanceof MailFactory ? $mailer->mailer($this->mailer) : $mailer;
        $this->hasKey = $sender instanceof Mailer && $sender->getSymfonyTransport() instanceof ResendTransport;

        if (! $this->claim()) {
            return null;
        }

        try {
            return parent::send($mailer);
        } catch (Throwable $exception) {
            $this->readFailedSend($exception);

            return null;
        }
    }

    /**
     * Writes what a send that threw means, then throws again for a retry, or ends the mail
     */
    private function readFailedSend(Throwable $exception): void
    {
        $answer = MailSendAnswer::of($exception);
        if ($this->wasUnsure && $answer === KnowiiMailSendAnswer::AlreadyKnown) {
            // The content changed since the first try. The provider got the first one, and nobody knows if it sent it: another
            // try gives the same answer
            $this->markDelivery(KnowiiMailDeliveryStatus::Unsure);
            Log::info($this->logName().' is not tried again: the provider knows its key with another content', ['delivery' => $this->deliveryCuid]);

            return;
        }

        if (! $this->wasUnsure && $answer !== KnowiiMailSendAnswer::Unsure) {
            $this->markDelivery(KnowiiMailDeliveryStatus::Failed);

            throw $exception;
        }

        $this->markDelivery(KnowiiMailDeliveryStatus::Unsure);
        if ($this->hasKey) {
            throw $exception;
        }
        // The class only: the text can name the recipient
        Log::warning('The answer to '.lcfirst($this->logName()).' did not arrive, and its transport has no key: it is not sent again', ['delivery' => $this->deliveryCuid, 'exception' => $exception::class]);
    }

    /**
     * The claim, in one short transaction: the lock of the account, then the check of the row and of the mail on fresh data,
     * then `sending`. False when the mail does not go.
     *
     * A mail that is `unsure` is claimed again only with a key: the provider then sends it once.
     *
     * The lock is `for no key update`: another send of the account and its deletion wait, and the inserts that name the
     * account go on
     */
    private function claim(): bool
    {
        return DB::transaction(function (): bool {
            $account = $this->claimAccount();
            $locked = $account === null ? null : User::query()->whereKey($account->id)->lock('for no key update')->first();
            $row = MailDelivery::query()->where('cuid', $this->deliveryCuid)->whereIn('status', $this->hasKey ? [...self::CLAIMABLE, KnowiiMailDeliveryStatus::Unsure] : self::CLAIMABLE);
            $before = $row->first(['id', 'cuid', 'status']);
            // The row goes with the account, so a closed account ends here too
            if ($before === null || ($account !== null && $locked === null)) {
                Log::info($this->logName().' is not sent: its row of the delivery log was claimed before, or its account is closed', ['delivery' => $this->deliveryCuid]);

                return false;
            }

            $this->wasUnsure = $before->status === KnowiiMailDeliveryStatus::Unsure;
            $values = $this->readyToSend($before, $locked);

            // Conditional too: the row is claimed once, whatever changed it
            return $values !== null && $row->update(['status' => KnowiiMailDeliveryStatus::Sending->value, 'updated_at' => now()] + $values) === 1;
        });
    }
}
