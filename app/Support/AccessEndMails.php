<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationKind;
use App\Mail\AccessEndsSoon;
use App\Models\AccessGroupGrant;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\Notification;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * When the email about the end of an access goes, and which lines it holds (#1452, design 4.4).
 *
 * It goes with its line: at the first moment after the pause and the quiet hours that has a place in the weekly budget, while the
 * access did not end. One email holds every line that waits. An email that is refused for its moment at the send is planned
 * again, and an email that finds nothing any more does not go.
 *
 * A line waits while the person did not see it, no email carried it, and it is true: the end did not move or pass, and no
 * other reason keeps the person for longer.
 */
final class AccessEndMails
{
    /**
     * Queues the email about the lines that wait. The caller holds the lock of the account
     */
    public static function queue(User $user): void
    {
        if (ModerationNotices::mailRefusal($user) !== null) {
            return;
        }
        $choices = NotificationMailChoices::of($user);
        $lastEnd = self::unsent($user, $choices)->map(static fn (Notification $line) => $line->accessGroupGrant?->ends_at)->filter()->sortDesc()->first();
        if ($lastEnd === null) {
            return;
        }

        $now = CarbonImmutable::now();
        $moment = NotificationMailHistory::of($user->id, $now)->firstMoment($now, $choices);
        if ($moment->greaterThanOrEqualTo($lastEnd)) {
            return;
        }
        $mail = Mail::to($user);
        $moment->greaterThan($now) ? $mail->later($moment, new AccessEndsSoon($user)) : $mail->queue(new AccessEndsSoon($user));
    }

    /**
     * An email was refused for its moment (a pause, the quiet hours, a full week): the lines that wait get one new email, for the
     * next moment that every rule allows. An email that is still in the queue takes them, so no second one is planned. A row that is
     * older than any email can wait is not such an email: its job is gone
     */
    public static function queueAgain(User $account): void
    {
        DB::transaction(static function () use ($account): void {
            $user = User::query()->whereKey($account->id)->lock('for no key update')->first();
            $waits = $user !== null && MailDelivery::query()->where('user_id', $user->id)->where('kind', KnowiiMailKind::AccessEndsSoon)
                ->where('status', KnowiiMailDeliveryStatus::Queued)
                ->where('created_at', '>', now()->subDays(Constants::ACCESS_REMINDER_DAYS + 1)->subHours(Constants::MAIL_NOTIFICATION_RETRY_HOURS))
                ->exists();
            if ($user !== null && ! $waits) {
                self::queue($user);
            }
        });
    }

    /**
     * The lines that the email holds, the first end first. After a lost answer (`unsure`), the next try holds the lines of the first
     * one: the mail can be in the mailbox already
     *
     * @return Collection<int, Notification>
     */
    public static function waiting(User $user, NotificationMailChoices $choices, MailDelivery $delivery): Collection
    {
        return $delivery->status === KnowiiMailDeliveryStatus::Unsure
            ? self::lines($user, $choices)->whereIn('id', MailDeliveryItem::query()->where('mail_delivery_id', $delivery->id)->pluck('notification_id'))->values()
            : self::unsent($user, $choices);
    }

    /**
     * @return Collection<int, Notification>
     */
    private static function unsent(User $user, NotificationMailChoices $choices): Collection
    {
        $lines = self::lines($user, $choices)->whereNull('seen_at')->whereNull('read_at');
        $carried = MailDeliveryItem::query()->whereIn('notification_id', $lines->modelKeys())
            ->whereExists(static fn (QueryBuilder $sent) => $sent->selectRaw('1')->from('mail_deliveries')
                ->whereColumn('mail_deliveries.id', 'mail_delivery_items.mail_delivery_id')
                ->whereIn('mail_deliveries.status', array_column(NotificationMailGate::COUNTED, 'value')))
            ->pluck('notification_id');

        return $lines->whereNotIn('id', $carried)->values();
    }

    /**
     * The reminders of the person that are true now, in the communities whose emails they did not stop
     *
     * @return Collection<int, Notification>
     */
    private static function lines(User $user, NotificationMailChoices $choices): Collection
    {
        $true = AccessNotices::ofMembersWhoNeedTheirGroups(AccessNotices::thatEndTheAccess(AccessGroupGrant::query()->where('user_id', $user->id)->whereNotNull('reminded_at')));

        return Notification::query()->where('user_id', $user->id)->where('kind', KnowiiNotificationKind::AccessEndsSoon->value)
            ->whereIn('access_group_grant_id', $true->select('id'))
            ->with(['community', 'accessGroupGrant.accessGroup'])
            ->get()
            ->filter(static fn (Notification $line): bool => $choices->allowsCommunity($line->community_id))
            ->sortBy([static fn (Notification $a, Notification $b): int => [$a->accessGroupGrant?->ends_at, $a->id] <=> [$b->accessGroupGrant?->ends_at, $b->id]])
            ->values();
    }
}
