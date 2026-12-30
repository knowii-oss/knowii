<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Jobs\TellAboutMembers;
use App\Mail\MemberPlaces;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\MailDelivery;
use App\Models\MemberAlert;
use App\Models\Notification;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Who is told that a community is nearly full or full, and when (#1910, ADR 0090): the owner and the admins, one time for each of the two
 * messages. The same one never comes again while the plan has this number, also when people leave and others come. Another number is a new
 * start. In the notifications, "full" takes the place of a "nearly full" that the person did not read.
 *
 * The email is one of the notification emails: it has a switch in the settings and a stop link, and the pause, the quiet hours, the weekly
 * budget and the stop of a community apply. A community without a number has no message, and an instance without plans asks nothing here.
 */
final class MemberAlerts
{
    private const array GROUPS = [KnowiiNotificationEmailGroup::MemberPlaces];

    /**
     * The step after a new member, and after a person who found no place. The caller holds the lock of the community, so two people at the
     * same moment write one message. The managers are told after the commit.
     *
     * A community that has "full" as its first message writes both, and the managers get the one that counts. A manager who comes after the
     * message gets none.
     */
    public static function check(Community $community): void
    {
        if (! Features::exists(KnowiiFeature::Plans)) {
            return;
        }
        $most = Features::limit($community, KnowiiLimit::Members);
        // Also when there is nothing to tell, and when the plan has no number: a number that comes back later is a new start then
        self::forgetOtherNumbers($community, $most);
        // The owner alone fills a community of one place: there is nothing to tell
        if ($most === null || $most < 2) {
            return;
        }
        $used = CommunityUse::members($community);
        $percent = self::percentOf($used, $most);
        $told = MemberAlert::query()->where('community_id', $community->id)->get()->keyBy('percent');
        foreach ([MemberAlert::NEARLY_FULL, MemberAlert::FULL] as $one) {
            if ($one > $percent) {
                break;
            }
            $known = $told->get($one);
            $alert = $known ?? MemberAlert::query()->create(['community_id' => $community->id, 'percent' => $one, 'used' => $used, 'most' => $most]);
            if ($one === $percent && ($known === null || self::hasEmailToWrite($known))) {
                TellAboutMembers::dispatch($alert->id, $known !== null);
            }
        }
    }

    /**
     * Writes the line and queues the email of each person who can act. A second run writes nothing twice
     *
     * @param  bool  $isKnown  They know the message: only the emails that had nothing to say at their moment are written
     */
    public static function tell(MemberAlert $alert, bool $isKnown = false): void
    {
        $admins = CommunityMember::query()->where('community_id', $alert->community_id)->where('role', KnowiiCommunityMemberRole::Admin)->orderBy('id')->get(['user_id'])->map(static fn (CommunityMember $admin): int => $admin->user_id)->all();
        foreach (array_unique([$alert->community->owner_id, ...$admins]) as $userId) {
            self::tellOne($alert, $userId, $isKnown);
        }
    }

    /**
     * Whether a line or an email of this message is still for this person: they manage the community, and its plan has the number of the
     * message
     */
    public static function isFor(User $user, Community $community, MemberAlert $alert): bool
    {
        return Features::limit($community, KnowiiLimit::Members) === $alert->most && CommunityRoles::isOwnerOrAdmin($user, $community);
    }

    /**
     * Whether the settings of this person have the switch of these emails: they manage a shared community on an instance with plans.
     * Nobody else reads that there is such an email
     */
    public static function concern(User $user): bool
    {
        return Features::exists(KnowiiFeature::Plans) && Community::query()->where('visibility', '<>', KnowiiCommunityVisibility::Personal->value)
            ->where(static fn (Builder $mine) => $mine->where('owner_id', $user->id)
                ->orWhereIn('id', CommunityMember::query()->where('user_id', $user->id)->where('role', KnowiiCommunityMemberRole::Admin)->select('community_id')))
            ->exists();
    }

    /**
     * Whether an email about this message has something to say to this person now: they did not see the line, the message is for them, and
     * it is true at this moment
     */
    public static function waits(User $user, MemberAlert $alert): bool
    {
        return self::lineToMail($user, $alert) !== null;
    }

    /**
     * An email was refused for its moment (a pause, the quiet hours, a full week): the message gets one new email, for the next moment that
     * every rule allows
     */
    public static function mailAgain(User $account, MemberAlert $alert): void
    {
        DB::transaction(static function () use ($account, $alert): void {
            $user = User::query()->whereKey($account->id)->lock('for no key update')->first();
            $line = $user === null ? null : self::lineToMail($user, $alert);
            if ($user !== null && $line !== null) {
                self::queueMail($user, $alert, $line);
            }
        });
    }

    /**
     * One person: the line, the row of the delivery log and the queued email, in one transaction, under the lock of the account. The
     * community comes first, as in every action. The message can go at the same moment: its lock comes before the line, and then there is
     * nothing to tell
     */
    private static function tellOne(MemberAlert $alert, int $userId, bool $isKnown): void
    {
        $line = DB::transaction(static function () use ($alert, $userId, $isKnown): ?Notification {
            $community = Community::query()->whereKey($alert->community_id)->lock('for key share')->first();
            $user = User::query()->whereKey($userId)->lock('for no key update')->first();
            if ($community === null || $user === null
                || MemberAlert::query()->whereKey($alert->id)->lock('for key share')->first() === null
                || ! self::isFor($user, $community, $alert)) {
                return null;
            }
            if (Notification::query()->where('user_id', $userId)->where('member_alert_id', $alert->id)->exists()) {
                $waiting = self::lineToMail($user, $alert);
                $waiting === null || self::queueMail($user, $alert, $waiting);

                return null;
            }
            if ($isKnown) {
                return null;
            }
            // "Nearly full" says nothing any more after "full", also when its job runs late. The new line is a row of its own: its numbers
            // in the export are the ones of its message
            $others = MemberAlert::query()->where('community_id', $community->id);
            if ($alert->percent < MemberAlert::FULL) {
                if ($others->where('percent', MemberAlert::FULL)->exists()) {
                    return null;
                }
            } else {
                Notification::query()->where('user_id', $userId)->whereNull('read_at')
                    ->whereIn('member_alert_id', $others->where('percent', '<', MemberAlert::FULL)->select('id'))->delete();
            }

            $line = Notification::query()->create([
                'user_id' => $userId,
                'community_id' => $community->id,
                'kind' => KnowiiNotificationKind::MemberPlaces,
                'member_alert_id' => $alert->id,
                'dedupe_key' => KnowiiNotificationKind::MemberPlaces->value.':'.$alert->id,
            ]);
            self::queueMail($user, $alert, $line);

            return $line;
        });

        if ($line !== null) {
            NotificationEvents::changed([$line]);
        }
    }

    /**
     * The caller holds the lock of the account. One email for each line: a second one only after a first one that did not go. An email
     * without an answer of the provider can be in the mailbox already
     */
    private static function queueMail(User $user, MemberAlert $alert, Notification $line): void
    {
        if (MailDelivery::query()->where('status', '<>', KnowiiMailDeliveryStatus::Skipped)->whereHas('items', static fn (Builder $items) => $items->where('notification_id', $line->id))->exists()) {
            return;
        }
        $choices = NotificationMailChoices::of($user);
        if (ModerationNotices::mailRefusal($user) !== null || NotificationMailGate::refusalOfGroups($choices, self::GROUPS, $alert->community_id) !== null) {
            return;
        }

        $now = CarbonImmutable::now();
        $moment = NotificationMailHistory::of($user->id, $now)->firstMoment($now, $choices);
        $mail = new MemberPlaces($user, $alert);
        $moment->greaterThan($now) ? Mail::to($user)->later($moment, $mail) : Mail::to($user)->queue($mail);
        MailDelivery::query()->where('cuid', $mail->deliveryCuid)->first()?->items()->create(['notification_id' => $line->id, 'through_item_id' => $alert->id]);
    }

    /**
     * Whether an email about this message did not go, for a line that nobody saw: people left before its moment, for example. The message
     * is true again, so the job asks again who needs an email
     */
    private static function hasEmailToWrite(MemberAlert $alert): bool
    {
        return MailDelivery::query()->where('status', KnowiiMailDeliveryStatus::Skipped)
            ->whereHas('items', static fn (Builder $items) => $items->whereIn('notification_id', Notification::query()->where('member_alert_id', $alert->id)->whereNull('seen_at')->whereNull('read_at')->select('id')))
            ->exists();
    }

    private static function lineToMail(User $user, MemberAlert $alert): ?Notification
    {
        $community = Community::query()->find($alert->community_id);

        return $community === null || ! self::isFor($user, $community, $alert) || self::percentOf(CommunityUse::members($community), $alert->most) !== $alert->percent
            ? null
            : Notification::query()->where('user_id', $user->id)->where('member_alert_id', $alert->id)->whereNull('seen_at')->whereNull('read_at')->first();
    }

    /**
     * 0 when there is no message. "Nearly full" leaves one place at least: with 4 places, 80 % is the last one
     */
    private static function percentOf(int $used, int $most): int
    {
        return match (true) {
            $used >= $most => MemberAlert::FULL,
            $used * 100 >= $most * MemberAlert::NEARLY_FULL => MemberAlert::NEARLY_FULL,
            default => 0,
        };
    }

    /**
     * The plan has another number, or none: the messages about the number before go, and their lines with them
     */
    private static function forgetOtherNumbers(Community $community, ?int $most): void
    {
        $alertIds = MemberAlert::query()->where('community_id', $community->id)->when($most !== null, static fn (Builder $other) => $other->where('most', '<>', $most))->pluck('id')->all();
        if ($alertIds === []) {
            return;
        }

        $lines = Notification::query()->whereIn('member_alert_id', $alertIds)->get(['id', 'cuid', 'user_id', 'community_id']);
        MemberAlert::query()->whereKey($alertIds)->delete();
        NotificationEvents::changed($lines, isNews: false);
    }
}
