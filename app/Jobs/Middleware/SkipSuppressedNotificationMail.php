<?php

namespace App\Jobs\Middleware;

use App\Mail\NotificationMail;
use App\Support\NotificationMailGate;
use Closure;
use Illuminate\Mail\SendQueuedMailable;

/**
 * The first check of a notification mail (#1478, ADR 0054; #1393, ADR 0084), after the hold and before the rate limiter: a
 * mail that may not go (NotificationMailGate) takes no place of the limit. The job ends as done, with its row of the
 * delivery log `skipped`. Nothing is sent, nothing goes to `failed_jobs`, and the notification stays in the app. It runs
 * each time the job runs. NotificationMail::send() asks the same gate again, under the lock of the account.
 */
final class SkipSuppressedNotificationMail
{
    public function handle(object $job, Closure $next): void
    {
        $mail = $job instanceof SendQueuedMailable ? $job->mailable : null;
        $refusal = $mail instanceof NotificationMail ? NotificationMailGate::refusal($mail->account(), $mail->emailGroups(), $mail->community()?->id, $mail->deliveryCuid) : null;
        if ($mail instanceof NotificationMail && $refusal !== null) {
            $mail->skip($refusal);

            return;
        }

        $next($job);
    }
}
