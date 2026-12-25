<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationKind;
use App\Mail\NewReports;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\Notification;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * When the email about new reports goes, and which lines it holds (#1480, ADR 0081).
 *
 * It goes at once: at the first moment after the pause and the quiet hours that has a place in the weekly budget, 60 minutes
 * after the email before it, and 3 times in 7 days at most. An email that is refused for its moment at the send is planned
 * again. A report that no email can hold in 24 hours has its line only. One
 * email holds every line that waits, so an email that finds nothing any more does not go.
 *
 * A line waits when the person did not see it, and no email carried it since its first report that the person did not see. So a
 * line goes by email once, until the person sees it and the next report makes it new.
 */
final class NewReportMails
{
    /**
     * Queues the email about this line, for the moment when it may go. The caller holds the lock of the account, and wrote the
     * line in the same transaction
     */
    public static function queue(User $user, Notification $line): void
    {
        if (ModerationNotices::mailRefusal($user) !== null) {
            return;
        }
        $choices = NotificationMailChoices::of($user);
        $now = CarbonImmutable::now();
        // As it is now: the caller can have changed the row without the model
        $waiting = $choices->allowsCommunity($line->community_id) ? self::unsent(Notification::query()->whereKey($line->id), $now)->first() : null;
        if ($waiting === null) {
            return;
        }

        $moment = self::momentFrom($now, $choices, NotificationMailHistory::of($user->id, $now));
        if ($moment->greaterThanOrEqualTo($waiting->updated_at->toImmutable()->addHours(Constants::NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS))) {
            return;
        }
        $mail = Mail::to($user);
        $moment->greaterThan($now) ? $mail->later($moment, new NewReports($user)) : $mail->queue(new NewReports($user));
    }

    /**
     * An email about new reports was refused for its moment (a pause, the quiet hours, a full week, the limits of these emails):
     * the lines that wait get one new email, for the next moment that every rule allows. No loop: that moment is later, and a
     * line of more than 24 hours gets none. (NewReports::skip() does not call this on a queue that does not wait.)
     *
     * An email that is still in the queue takes them, so no second one is planned. A row that is older than any email can wait is
     * not such an email: its job is gone
     */
    public static function queueAgain(User $account): void
    {
        DB::transaction(static function () use ($account): void {
            $user = User::query()->whereKey($account->id)->lock('for no key update')->first();
            $now = CarbonImmutable::now();
            if ($user === null || MailDelivery::query()
                ->where('user_id', $user->id)
                ->where('kind', KnowiiMailKind::NewReport)
                ->where('status', KnowiiMailDeliveryStatus::Queued)
                ->where('created_at', '>', $now->subHours(Constants::NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS + Constants::MAIL_NOTIFICATION_RETRY_HOURS))
                ->exists()) {
                return;
            }

            $choices = NotificationMailChoices::of($user);
            $line = self::unsent(Notification::query()->where('user_id', $user->id)->where('kind', KnowiiNotificationKind::ReportNew->value), $now)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get()
                ->first(static fn (Notification $line): bool => $choices->allowsCommunity($line->community_id));
            if ($line !== null) {
                self::queue($user, $line);
            }
        });
    }

    /**
     * The lines that the email holds, the oldest news first, with what the views show. After a lost answer (`unsure`), the next
     * try holds the lines of the first one: the mail can be in the mailbox already
     *
     * @return Collection<int, Notification>
     */
    public static function waiting(User $user, NotificationMailChoices $choices, MailDelivery $delivery): Collection
    {
        $lines = Notification::query()->where('user_id', $user->id)->where('kind', KnowiiNotificationKind::ReportNew->value);
        $lines = $delivery->status === KnowiiMailDeliveryStatus::Unsure
            ? $lines->whereIn('id', MailDeliveryItem::query()->where('mail_delivery_id', $delivery->id)->select('notification_id'))
            : self::unsent($lines, CarbonImmutable::now());
        $found = $lines->with(['moderationCase.community', 'moderationCase.space'])->orderBy('unseen_since')->orderBy('id')->get();
        $standing = ModerationNotices::withStandingRole($found);
        $reasons = ModerationNotices::reportReasons($user->id, $found);

        return $found
            ->filter(static fn (Notification $line): bool => isset($standing[$line->id]) && $choices->allowsCommunity($line->community_id))
            ->each(static function (Notification $line) use ($reasons): void {
                $line->reportReasons = $reasons[$line->moderation_case_id ?? 0] ?? [];
            })
            ->values();
    }

    /**
     * The first moment from this one with a place for an email about new reports: 60 minutes after the last one, 3 in 7 days
     */
    public static function withinLimits(CarbonImmutable $moment, NotificationMailHistory $history): CarbonImmutable
    {
        foreach ($history->reports as $sent) {
            $next = $sent->addMinutes(Constants::NEW_REPORT_MAIL_GAP_MINUTES);
            $moment = $next->greaterThan($moment) ? $next : $moment;
        }
        // The moments when the emails of the last 7 days leave them, the first one first
        $leave = array_map(static fn (CarbonImmutable $sent): CarbonImmutable => $sent->addHours(Constants::NOTIFICATION_MAIL_BUDGET_HOURS), $history->reports);
        $leave = array_values(array_filter($leave, static fn (CarbonImmutable $end): bool => $end->greaterThan($moment)));
        usort($leave, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);
        $tooMany = count($leave) - Constants::NEW_REPORT_MAILS_PER_WEEK;

        return $tooMany < 0 ? $moment : $leave[$tooMany];
    }

    /**
     * Now, or the first later moment that every rule allows: each rule can move the moment into the time of another one
     */
    private static function momentFrom(CarbonImmutable $moment, NotificationMailChoices $choices, NotificationMailHistory $history): CarbonImmutable
    {
        do {
            $before = $moment;
            if ($choices->pausedUntil !== null && $choices->pausedUntil->greaterThan($moment)) {
                $moment = $choices->pausedUntil;
            }
            $moment = NotificationMailRhythm::afterQuietHours($moment, $choices);
            $moment = self::withinLimits($history->budgetFrom($moment, false), $history);
        } while (! $moment->equalTo($before));

        return $moment;
    }

    /**
     * The lines that wait for an email: not seen, with news of the last 24 hours, and carried by no email since the first report
     * that the person did not see
     *
     * @param  Builder<Notification>  $lines
     * @return Builder<Notification>
     */
    private static function unsent(Builder $lines, CarbonImmutable $now): Builder
    {
        return $lines
            ->whereNull('seen_at')
            ->whereNull('read_at')
            ->where('updated_at', '>', $now->subHours(Constants::NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS))
            ->whereNotExists(static fn (QueryBuilder $carried) => $carried->from('mail_delivery_items')
                ->join('mail_deliveries', 'mail_deliveries.id', '=', 'mail_delivery_items.mail_delivery_id')
                ->whereColumn('mail_delivery_items.notification_id', 'notifications.id')
                ->whereIn('mail_deliveries.status', array_column(NotificationMailGate::COUNTED, 'value'))
                ->whereColumn('mail_deliveries.claimed_at', '>=', 'notifications.unseen_since'));
    }
}
