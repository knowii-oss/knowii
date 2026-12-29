<?php

namespace App\Jobs\Middleware;

use App\Contracts\Mail\ChecksMailBudgets;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Mail\AccountNotice;
use App\Support\MailQuotaRefusal;
use Closure;
use Illuminate\Mail\SendQueuedMailable;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * The hold of the emails about a decision on a report (#1480, ADR 0054, ADR 0081), about the storage of a community (#1909) and
 * about its plan (#1910). It works as HoldNotificationMail: these
 * mails are account mail, but a clean-up can cause many of them, and the last part of the monthly quota is for the sign-in
 * links.
 *
 * While the mail budget holds mail, or when the provider refuses the mail for a quota, the row is `held` and the job ends as
 * done. The message stays in the application. A mail that may not go (AccountNotice::refusal()) ends here too, before the
 * rate limit.
 */
final class HoldModerationMail
{
    public const string BUDGET_HELD = 'mail_budget_held';

    public function handle(object $job, Closure $next): void
    {
        $budget = app(ChecksMailBudgets::class);
        $mail = $job instanceof SendQueuedMailable && $job->mailable instanceof AccountNotice ? $job->mailable : null;

        if ($budget->isHeld()) {
            $mail?->endWithout(KnowiiMailDeliveryStatus::Held, self::BUDGET_HELD);

            return;
        }

        $refusal = $mail?->refusal($mail->reader);
        if ($mail !== null && $refusal !== null) {
            $mail->endWithout(KnowiiMailDeliveryStatus::Skipped, $refusal);

            return;
        }

        try {
            $next($job);
        } catch (TransportExceptionInterface $exception) {
            $type = MailQuotaRefusal::typeOf($exception);
            if ($type === null) {
                throw $exception;
            }

            $budget->holdUntil(MailQuotaRefusal::holdEnd($type), $type);
            $mail?->endWithout(KnowiiMailDeliveryStatus::Held, $type);
        }
    }
}
