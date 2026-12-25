<?php

namespace App\Mail;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiMailSendAnswer;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Jobs\Middleware\HideMailErrorText;
use App\Jobs\Middleware\HoldNotificationMail;
use App\Jobs\Middleware\SkipSuppressedNotificationMail;
use App\Mail\Concerns\HasDeliveryRow;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\User;
use App\Support\InstanceValues;
use App\Support\MailSendAnswer;
use App\Support\MailSettings;
use App\Support\MailStopLink;
use App\Support\NotificationMailGate;
use App\Support\NotificationMailWords;
use App\Support\ResendClient;
use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Visus\Cuid2\Cuid2;

/**
 * The base of every notification mail (#1477, ADR 0054; the first one is NeedsYou). It fixes how the mail is
 * delivered, so that a subclass only builds its content:
 *
 * - the queue: `config('mail.queue')` (`mail` by default, read by a worker of its own), set when the mail is queued. The
 *   job holds the address of the recipient, so it is encrypted in the queue (ADR 0064);
 * - the middleware: the hold of the mail budget, then the skip of a mail that may not go (NotificationMailGate, #1478, #1393), then
 *   the rate limiter `mail` (`AppServiceProvider`). A job that the limiter releases is not failed;
 * - the retries: until Constants::MAIL_NOTIFICATION_RETRY_HOURS after the mail was due (the time it was queued, or the
 *   end of its delay). In that time the worker ignores its `--tries`, so the releases of the limiter never fail a job.
 *   After it, the worker fails the job the next time it takes it, also a job that never ran: a mail that waited for too
 *   long (a stopped worker, a long backlog) is not sent late. It goes to `failed_jobs` and the notification stays in the
 *   app. The third real exception fails the job too; the waits after an exception come from `backoff()`.
 *
 * - at most once (#1478, ADR 0054 consequence 4): the row of the delivery log is written `queued` before the mail goes to
 *   the queue, of the account and the group of the mail (and of its notification, when it has one: one row per
 *   notification). The job claims it (`queued` or `failed` to `sending`) just before the send; when another run claimed it
 *   before, that run sent it or sends it, and the job ends without a send. The listener of
 *   MessageSent sets `sent`, a clear refusal sets `failed` (the next try claims it again), the hold sets `held` and the
 *   skip sets `skipped`. A crash after the provider took the mail and before the listener leaves the row
 *   `sending`: the mail is not sent again.
 *
 * - the check at the last moment (#1393, ADR 0084): the claim takes the lock of the account, reads the account, its choices
 *   and what it got before again, and asks NotificationMailGate. A mail that may not go is `skipped`. So two mails of one
 *   account, in two workers, count each other in the weekly budget and in the two emails a day. The mail goes to the address
 *   that the account has at that moment, whatever address it was queued for.
 *
 * - the answer that did not arrive (#1393, ADR 0084, MailSendAnswer): the row is `unsure`, and the mail counts as sent. With
 *   the transport `resend`, the mail carries an idempotency key (the cuid of its row, ResendClient): the next try sends the
 *   same key, so the provider sends one mail at most. Another transport has no key: the mail is not tried again.
 *
 * - a closed account: the job ends, and its row went with the account.
 *
 * A subclass names its account (account()), its groups (emailGroups()) and its community (community()): one mail can hold
 * several groups, and items of several communities. A subclass that chooses its content at the send has chooseContent() too.
 *
 * Account mail (`MagicLink`, `CommunityInvitation`, `CommunityOwnershipTransferred`, `MailBudgetAlert`, the address
 * verification) does not extend it: it stays on `default`, with no limiter and no hold.
 */
abstract class NotificationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use HasDeliveryRow, Queueable, SerializesModels;

    /**
     * The states of a mail that a run can claim: no run sends it, and no mailbox has it
     *
     * @var list<KnowiiMailDeliveryStatus>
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
     * Only real exceptions count: a release by the rate limiter is not one
     *
     * @var int
     */
    public $maxExceptions = 3;

    /**
     * The account of the mail is gone: the job ends as done, it does not fail
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * When a delayed mail is due (`later()`); null for a mail that is queued to go at once. The retry limit counts from it
     */
    protected ?CarbonImmutable $dueAt = null;

    /**
     * The id of the notification that the mail is about, or null: one mail per notification
     */
    public ?int $notificationId = null;

    /**
     * The account that gets the mail
     */
    abstract public function account(): User;

    /**
     * The notification email groups that the mail holds: its stop link stops them all
     *
     * @return non-empty-list<KnowiiNotificationEmailGroup>
     */
    abstract public function emailGroups(): array;

    /**
     * The community that the whole mail is about, or null for a mail with items of several communities. A mail about a
     * community that the member stopped does not go
     */
    abstract public function community(): ?Community;

    /**
     * Why the mail may not go now (a code of NotificationMailGate), or null. The first check asks it before the rate limit,
     * and the claim asks it again under the lock of the account
     */
    public function refusal(User $user): ?string
    {
        return NotificationMailGate::refusal($user, $this->emailGroups(), $this->community()?->id, $this->deliveryCuid);
    }

    /**
     * For a mail that chooses its content at the send (NeedsYou): called in the transaction of the claim, after refusal(). A
     * code of NotificationMailGate when there is nothing to send. The groups and the community of the mail are the ones of
     * its content after it
     */
    protected function chooseContent(User $user, MailDelivery $delivery): ?string
    {
        return null;
    }

    /**
     * The mail is about this notification: it goes to the queue once
     */
    public function forNotification(int $notificationId): static
    {
        $this->notificationId = $notificationId;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function queue(Factory $queue)
    {
        $this->onQueue(MailSettings::queue());
        if (! $this->writeDeliveryRow(KnowiiMailDeliveryStatus::Queued)) {
            return null;
        }

        return parent::queue($queue);
    }

    /**
     * {@inheritDoc}
     */
    public function later($delay, Factory $queue)
    {
        $this->onQueue(MailSettings::queue());
        $this->dueAt = match (true) {
            $delay instanceof DateTimeInterface => CarbonImmutable::instance($delay),
            $delay instanceof DateInterval => CarbonImmutable::now()->add($delay),
            default => CarbonImmutable::now()->addSeconds($delay),
        };
        if (! $this->writeDeliveryRow(KnowiiMailDeliveryStatus::Queued)) {
            return null;
        }

        return parent::later($delay, $queue);
    }

    /**
     * The stop link of the mail: the groups of the mail and its community, for its account. Built when the mail is sent, never stored in the
     * queued job (ADR 0064 point 11)
     */
    public function stopLink(): string
    {
        return MailStopLink::for($this->account(), $this->emailGroups(), $this->community())->address();
    }

    /**
     * The row of the delivery log, and the one-click stop of RFC 8058 (#1478, design 5.6 point 9): `List-Unsubscribe` with
     * the stop link of all its groups (footerData()), and `List-Unsubscribe-Post`. Account mail has
     * neither header. With the transport `resend`, also the idempotency key, which the client takes out of the mail
     */
    public function headers(): Headers
    {
        $key = $this->hasKey && $this->deliveryCuid !== null ? [ResendClient::KEY_HEADER => $this->deliveryCuid] : [];

        return new Headers(text: $this->deliveryHeaders() + $key + [
            'List-Unsubscribe' => '<'.$this->stopLink().'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    /**
     * The values of the footer partial `emails.partials.notification-footer`: the stop links, the settings and the line of
     * the operator ("<operator>, <postal address>", or the operator alone without an address). A mail with one group has the
     * link of its header; a mail with several groups has one link for each, and its header stops them all
     *
     * @return array{stopLinks: list<array{label: string, url: string}>, settingsUrl: string, operatorLine: string}
     */
    public function footerData(): array
    {
        $operator = InstanceValues::operator();
        $address = InstanceValues::postalAddress();

        return [
            'stopLinks' => $this->footerStopLinks(),
            'settingsUrl' => route('profile.notifications'),
            'operatorLine' => $address === '' ? $operator : $operator.', '.$address,
        ];
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function footerStopLinks(): array
    {
        $groups = KnowiiNotificationEmailGroup::inOrder($this->emailGroups());
        if (count($groups) === 1) {
            return [['label' => NotificationMailWords::STOP, 'url' => $this->stopLink()]];
        }

        return array_map(fn (KnowiiNotificationEmailGroup $group): array => [
            'label' => NotificationMailWords::stopGroup($group),
            'url' => MailStopLink::for($this->account(), [$group], $this->community())->address(),
        ], $groups);
    }

    /**
     * Claims the row of the delivery log, then sends to the address of the account. A mail without a row (sent without the
     * queue) gets one now
     *
     * {@inheritDoc}
     */
    public function send($mailer)
    {
        if ($this->deliveryCuid === null && ! $this->writeDeliveryRow(KnowiiMailDeliveryStatus::Queued)) {
            return null;
        }

        $sender = $mailer instanceof MailFactory ? $mailer->mailer($this->mailer) : $mailer;
        $this->hasKey = $sender instanceof Mailer && $sender->getSymfonyTransport() instanceof ResendTransport;

        $address = $this->claim();
        if ($address === null) {
            return null;
        }
        // The address of this moment, the address only (ADR 0069), and nobody else
        $this->to = $this->cc = $this->bcc = [];
        $this->to($address);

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
            Log::info('A notification mail is not tried again: the provider knows its key with another content', ['delivery' => $this->deliveryCuid]);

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
        Log::warning('The answer to a notification mail did not arrive, and its transport has no key: it is not sent again', ['delivery' => $this->deliveryCuid, 'exception' => $exception::class]);
    }

    /**
     * The mail does not go, for this reason (a code of NotificationMailGate): its row is `skipped`. After a lost answer the
     * row stays `unsure`, and no other try follows
     */
    public function skip(string $refusal): void
    {
        $words = $this->canBeInTheMailbox() ? 'A notification mail is not tried again: an earlier try can have sent it' : 'A notification mail is not sent';
        $this->markDelivery(KnowiiMailDeliveryStatus::Skipped);
        Log::info($words, ['reason' => $refusal, 'delivery' => $this->deliveryCuid, 'user' => $this->account()->cuid, 'kind' => KnowiiMailKind::ofGroups($this->emailGroups())->value]);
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
     * A failed send keeps no text of the error, which can name the recipient (HideMailErrorText, outside the others, so
     * that the hold still reads a refusal for a quota). The hold comes first: a held mail does not use a place of the rate
     * limit. Then the skip of a mail that may not go, before the limit too
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HideMailErrorText, new HoldNotificationMail, new SkipSuppressedNotificationMail, new RateLimited('mail')];
    }

    /**
     * Computed when the mail is queued: Constants::MAIL_NOTIFICATION_RETRY_HOURS after the mail is due
     */
    public function retryUntil(): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $from = $this->dueAt !== null && $this->dueAt->greaterThan($now) ? $this->dueAt : $now;

        return $from->addHours(Constants::MAIL_NOTIFICATION_RETRY_HOURS);
    }

    /**
     * Seconds of wait after an exception, by the number of the attempt. A release of the rate limiter counts as an attempt
     * too: a mail with no release waits 1 minute after its first exception and 5 minutes after the second one (the third
     * one fails it), and a mail that was released before waits longer
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 1800];
    }

    /**
     * The claim, in one short transaction: the lock of the account, then the check of the row and of the gate on fresh data,
     * then `sending`. The address to send to, or null when the mail does not go.
     *
     * A mail that is `unsure` is claimed again only with a key: the provider then sends it once.
     *
     * The lock is `for no key update`: another send of the account and its deletion wait, and the inserts that name the
     * account go on
     */
    private function claim(): ?string
    {
        return DB::transaction(function (): ?string {
            $user = User::query()->whereKey($this->account()->id)->lock('for no key update')->first();
            $row = MailDelivery::query()->where('cuid', $this->deliveryCuid)->whereIn('status', $this->hasKey ? [...self::CLAIMABLE, KnowiiMailDeliveryStatus::Unsure] : self::CLAIMABLE);
            $before = $row->first(['id', 'cuid', 'status']);
            // The row goes with the account, so a closed account ends here too
            if ($user === null || $before === null) {
                Log::info('A notification mail is not sent: its row of the delivery log was claimed before, or its account is closed', ['delivery' => $this->deliveryCuid]);

                return null;
            }

            $this->wasUnsure = $before->status === KnowiiMailDeliveryStatus::Unsure;

            $refusal = $this->refusal($user) ?? $this->chooseContent($user, $before);
            if ($refusal !== null) {
                $this->skip($refusal);

                return null;
            }

            // Conditional too: the row is claimed once, whatever changed it. The kind again: a mail that chose its content has the
            // groups of its items only now
            return $row->update(['status' => KnowiiMailDeliveryStatus::Sending->value, 'kind' => KnowiiMailKind::ofGroups($this->emailGroups())->value, 'claimed_at' => now(), 'updated_at' => now()]) === 1 ? $user->email : null;
        });
    }

    /**
     * Writes the row of the delivery log of the mail. False when its notification has a row already: the mail went to the
     * queue before, and does not go again
     */
    private function writeDeliveryRow(KnowiiMailDeliveryStatus $status): bool
    {
        try {
            // In a transaction of its own (a savepoint in the transaction of a caller), so that a refused insert leaves the
            // transaction of the caller usable
            $this->deliveryCuid = DB::transaction(fn (): string => MailDelivery::query()->forceCreate([
                'cuid' => (new Cuid2(24))->toString(),
                'kind' => KnowiiMailKind::ofGroups($this->emailGroups()),
                'user_id' => $this->account()->id,
                'notification_id' => $this->notificationId,
                'channel' => MailDelivery::CHANNEL_EMAIL,
                'status' => $status,
            ])->cuid);
        } catch (UniqueConstraintViolationException) {
            Log::info('A notification mail is not queued again: its notification has a row of the delivery log', ['notification' => $this->notificationId]);

            return false;
        }

        return true;
    }
}
