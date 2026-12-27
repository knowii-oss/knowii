<?php

namespace App\Mail;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Jobs\Middleware\HideMailErrorText;
use App\Jobs\Middleware\HoldNotificationMail;
use App\Jobs\Middleware\SkipSuppressedNotificationMail;
use App\Mail\Concerns\ClaimsDeliveryRow;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\User;
use App\Support\InstanceValues;
use App\Support\MailKinds;
use App\Support\MailSettings;
use App\Support\MailStopLink;
use App\Support\NotificationMailGate;
use App\Support\NotificationMailWords;
use App\Support\ResendClient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateInterval;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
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
 * - at most once (#1478, ADR 0054 consequence 4, ClaimsDeliveryRow): the row of the delivery log is written `queued` before the mail goes to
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
 * A mail without a group (NewReports, AccessEndsSoon) has no stop link and no one-click stop, and it names its kind (kind()): the pause and the
 * stop of a community still apply.
 *
 * Account mail (`MagicLink`, `CommunityInvitation`, `CommunityOwnershipTransferred`, `MailBudgetAlert`, the address
 * verification) does not extend it: it stays on `default`, with no limiter and no hold.
 */
abstract class NotificationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use ClaimsDeliveryRow, Queueable, SerializesModels;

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
     * The notification email groups that the mail holds: its stop link stops them all. None: the mail has no stop link
     *
     * @return list<KnowiiNotificationEmailGroup>
     */
    abstract public function emailGroups(): array;

    /**
     * The kind of the mail on its row of the delivery log: the one of its first group, or the one of the map for a mail without
     * a group
     */
    public function kind(): KnowiiMailKind
    {
        $groups = $this->emailGroups();
        if ($groups !== []) {
            return KnowiiMailKind::ofGroups($groups);
        }

        return MailKinds::of(static::class) ?? throw new LogicException('The notification mail '.static::class.' has no group, and no kind in App\Support\MailKinds');
    }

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
     * the stop link of all its groups (footerData()), and `List-Unsubscribe-Post`. Account mail and a mail without a group have
     * neither header. With the transport `resend`, also the idempotency key, which the client takes out of the mail
     */
    public function headers(): Headers
    {
        $key = $this->hasKey && $this->deliveryCuid !== null ? [ResendClient::KEY_HEADER => $this->deliveryCuid] : [];

        $stop = $this->emailGroups() === [] ? [] : [
            'List-Unsubscribe' => '<'.$this->stopLink().'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];

        return new Headers(text: $this->deliveryHeaders() + $key + $stop);
    }

    /**
     * The values of the footer partial `emails.partials.notification-footer`: the stop links, the settings and the line of
     * the operator ("<operator>, <postal address>", or the operator alone without an address). A mail with one group has the
     * link of its header; a mail with several groups has one link for each, and its header stops them all. A mail without a
     * group has a note in place of a link
     *
     * @return array{stopLinks: list<array{label: string, url: string}>, stopNote: ?string, settingsUrl: string, operatorLine: string}
     */
    public function footerData(): array
    {
        $operator = InstanceValues::operator();
        $address = InstanceValues::postalAddress();

        return [
            'stopLinks' => $this->footerStopLinks(),
            'stopNote' => $this->stopNote(),
            'settingsUrl' => route('profile.notifications'),
            'operatorLine' => $address === '' ? $operator : $operator.', '.$address,
        ];
    }

    /**
     * How the reader stops a mail that has no stop link, or null
     */
    protected function stopNote(): ?string
    {
        return null;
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

        return $this->sendClaimed($mailer);
    }

    /**
     * The mail does not go, for this reason (a code of NotificationMailGate): its row is `skipped`. After a lost answer the
     * row stays `unsure`, and no other try follows
     */
    public function skip(string $refusal): void
    {
        $words = $this->canBeInTheMailbox() ? 'A notification mail is not tried again: an earlier try can have sent it' : 'A notification mail is not sent';
        $this->markDelivery(KnowiiMailDeliveryStatus::Skipped);
        Log::info($words, ['reason' => $refusal, 'delivery' => $this->deliveryCuid, 'user' => $this->account()->cuid, 'kind' => $this->kind()->value]);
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
     * The queue ran the mail before the moment of later(): the connection `sync` does not wait. In whole seconds, as a
     * queue counts them
     */
    protected function isBeforeItsMoment(): bool
    {
        return $this->dueAt !== null && $this->dueAt->startOfSecond()->greaterThan(CarbonImmutable::now());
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

    protected function claimAccount(): User
    {
        return $this->account();
    }

    protected function logName(): string
    {
        return 'A notification mail';
    }

    /**
     * The gate on fresh data, then the content. The address is the one of this moment, the address only (ADR 0069), and nobody
     * else. The kind again: a mail that chose its content has the groups of its items only now
     *
     * @return ?array{kind?: string, claimed_at?: CarbonInterface}
     */
    protected function readyToSend(MailDelivery $row, ?User $account): ?array
    {
        $user = $account ?? $this->account();
        $refusal = $this->refusal($user) ?? $this->chooseContent($user, $row);
        if ($refusal !== null) {
            $this->skip($refusal);

            return null;
        }

        $this->to = $this->cc = $this->bcc = [];
        $this->to($user->email);

        return ['kind' => $this->kind()->value, 'claimed_at' => now()];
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
                'kind' => $this->kind(),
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
