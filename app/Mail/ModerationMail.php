<?php

namespace App\Mail;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiNotificationKind;
use App\Jobs\Middleware\HideMailErrorText;
use App\Jobs\Middleware\HoldModerationMail;
use App\Mail\Concerns\HasDeliveryRow;
use App\Models\MailDelivery;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\MailSettings;
use App\Support\ModerationNotices;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An email about a decision on a report (#1480, ADR 0081, ADR 0054): to the author of the content, or to a reporter.
 *
 * It is account mail: it goes at once, it has no stop link, and no choice of the member, no quiet hours and no budget of the
 * notification emails applies to it. The queue is the one of the notification mail, with its hold and its rate limit: many
 * decisions at once never take the queue, the rate or the quota that the sign-in links need. A mail that is not sent leaves
 * the line in the application, with the same words.
 *
 * The job holds the account and the case, never an address or a text: the words, the address and the right to get the mail
 * are read at the send. Encrypted in the queue, as every mail (ADR 0064).
 */
abstract class ModerationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use HasDeliveryRow, Queueable, SerializesModels;

    /**
     * The person is no longer the author or a reporter of the case
     */
    public const string NO_ROLE = 'no_role_in_the_case';

    /**
     * Only real exceptions count: a release by the rate limiter is not one
     *
     * @var int
     */
    public $maxExceptions = 3;

    /**
     * The account or the case is gone: the job ends as done, it does not fail
     */
    public bool $deleteWhenMissingModels = true;

    final public function __construct(public User $reader, public ModerationCase $case) {}

    /**
     * The kind of the line that the mail goes with
     */
    abstract public function kind(): KnowiiNotificationKind;

    /**
     * {@inheritDoc}
     */
    public function queue(Factory $queue)
    {
        $this->onQueue(MailSettings::queue());

        return parent::queue($queue);
    }

    /**
     * To the address of this moment, when the person still has their role in the case
     *
     * {@inheritDoc}
     */
    public function send($mailer)
    {
        $refusal = ModerationNotices::hasRole($this->case, $this->reader->id, $this->kind()) ? ModerationNotices::mailRefusal($this->reader) : self::NO_ROLE;
        if ($refusal !== null) {
            $this->endWithout(KnowiiMailDeliveryStatus::Skipped, $refusal);

            return null;
        }

        $this->to = $this->cc = $this->bcc = [];
        $this->to($this->reader->email);

        return parent::send($mailer);
    }

    /**
     * The mail does not go: its row says so, and the log names the case, never the account
     */
    public function endWithout(KnowiiMailDeliveryStatus $status, string $reason): void
    {
        $this->markDelivery($status);
        Log::info('An email about a decision on a report is not sent', ['reason' => $reason, 'case' => $this->case->cuid, 'kind' => $this->kind()->value]);
    }

    /**
     * The hold comes before the rate limit: a held mail does not use a place of it
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HideMailErrorText, new HoldModerationMail, new RateLimited('mail')];
    }

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(Constants::MODERATION_MAIL_RETRY_HOURS);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 1800];
    }

    public function failed(?Throwable $exception): void
    {
        $this->markDelivery(KnowiiMailDeliveryStatus::Failed);
    }

    /**
     * A row that is sent stays sent
     */
    private function markDelivery(KnowiiMailDeliveryStatus $status): void
    {
        MailDelivery::query()->where('cuid', $this->deliveryCuid)->where('status', KnowiiMailDeliveryStatus::Queued->value)->update(['status' => $status->value, 'updated_at' => now()]);
    }
}
