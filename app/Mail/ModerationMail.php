<?php

namespace App\Mail;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiNotificationKind;
use App\Jobs\Middleware\HideMailErrorText;
use App\Jobs\Middleware\HoldModerationMail;
use App\Mail\Concerns\ClaimsDeliveryRow;
use App\Models\MailDelivery;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\MailSettings;
use App\Support\MailText;
use App\Support\ModerationNotices;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
 * the line in the application, with the same words. It goes out at most once (ClaimsDeliveryRow).
 *
 * The job holds the account and the case, never an address or a text: the words, the address and the right to get the mail
 * are read at the send. Encrypted in the queue, as every mail (ADR 0064).
 */
abstract class ModerationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use ClaimsDeliveryRow, Queueable, SerializesModels;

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
     * Why the mail may not go now, or null: the person has no role in the case any more, or their address gets no mail. The
     * hold asks it before the rate limit, and the claim asks it again under the lock of the account
     */
    public function refusal(User $reader): ?string
    {
        return ModerationNotices::hasRole($this->case, $reader->id, $this->kind()) ? ModerationNotices::mailRefusal($reader) : self::NO_ROLE;
    }

    /**
     * The page of the notification email, with the words of this mail. Each sentence is one line of plain text: a value of a
     * person in it makes no paragraph of its own (ADR 0069)
     *
     * @param  list<string>  $sentences
     * @return $this
     */
    protected function page(string $subject, array $sentences, string $button, string $url, string $reason): static
    {
        $title = MailText::subject($subject);

        return $this->view('emails.moderation')->text('emails.moderation-text')->subject($title)->with([
            'title' => $title,
            'sentences' => array_map(MailText::subject(...), $sentences),
            'button' => $button,
            'url' => $url,
            'reason' => MailText::subject($reason),
            'copyright' => '© '.date('Y').' '.config()->string('app.name').'. '.__('All rights reserved.'),
        ]);
    }

    protected function claimAccount(): User
    {
        return $this->reader;
    }

    protected function logName(): string
    {
        return 'An email about a decision on a report';
    }

    /**
     * To the address of this moment
     *
     * @return ?array{kind?: string, claimed_at?: CarbonInterface}
     */
    protected function readyToSend(MailDelivery $row, ?User $account): ?array
    {
        $reader = $account ?? $this->reader;
        $refusal = $this->refusal($reader);
        if ($refusal !== null) {
            $this->endWithout(KnowiiMailDeliveryStatus::Skipped, $refusal);

            return null;
        }

        $this->to = $this->cc = $this->bcc = [];
        $this->to($reader->email);

        return [];
    }

    /**
     * The mail does not go: its row says so, and the log names the case, never the account. After a lost answer the row stays
     * `unsure`: the mail can be in the mailbox
     */
    public function endWithout(KnowiiMailDeliveryStatus $status, string $reason): void
    {
        $words = $this->canBeInTheMailbox() ? ' is not tried again: an earlier try can have sent it' : ' is not sent';
        $this->markDelivery($status);
        Log::info($this->logName().$words, ['reason' => $reason, 'case' => $this->case->cuid, 'kind' => $this->kind()->value]);
    }

    /**
     * The hold and the check of the mail come before the rate limit: a mail that does not go uses no place of it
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

    /**
     * The queue gave the job up. A mail that waited until the end of its time is `failed`; a mail that a run claimed keeps
     * its state, because it can be in the mailbox
     */
    public function failed(?Throwable $exception): void
    {
        MailDelivery::query()->where('cuid', $this->deliveryCuid)->where('status', KnowiiMailDeliveryStatus::Queued->value)->update(['status' => KnowiiMailDeliveryStatus::Failed->value, 'updated_at' => now()]);
    }
}
