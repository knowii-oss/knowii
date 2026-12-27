<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiStorageState;
use App\Jobs\TellAboutStorage;
use App\Mail\StorageNotice;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\StorageAlert;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Who is told that a storage is nearly full or full, and when (#1909, ADR 0089): the owner and the admins of the community, or
 * the account whose personal communities share the storage. They get one notification and one email for each of the two
 * messages, and the same message comes again only after the use was under 70 %. In the notifications, "full" takes the place of
 * a "nearly full" that the person did not read.
 */
final class StorageAlerts
{
    /**
     * The step after a file, and after the refusal of one. The caller holds the lock of the storage, so two files at the same
     * moment write one message. The people are told after the commit.
     *
     * A file that goes from under 80 % to full writes both messages, and the people get the one that counts: "full".
     *
     * @param  int  $before  The use when the file asked for its room
     * @param  int  $after  The use now
     */
    public static function check(Community $community, int $before, int $after, int $limit): void
    {
        if ($before * 100 < $limit * Constants::STORAGE_ALERT_AGAIN_PERCENT) {
            self::forget($community);
        }

        $percent = match (KnowiiStorageState::of($after, $limit)) {
            KnowiiStorageState::Room => 0,
            KnowiiStorageState::NearlyFull => StorageAlert::NEARLY_FULL,
            KnowiiStorageState::Full => StorageAlert::FULL,
        };
        if ($percent === 0) {
            return;
        }

        $told = self::of($community)->pluck('percent')->all();
        foreach ([StorageAlert::NEARLY_FULL, StorageAlert::FULL] as $one) {
            if ($one > $percent || in_array($one, $told, true)) {
                continue;
            }
            $alert = StorageAlert::query()->create([...self::target($community), 'percent' => $one, 'used_bytes' => $after, 'limit_bytes' => $limit]);
            if ($one === $percent) {
                TellAboutStorage::dispatch($alert->id, $community->id);
            }
        }
    }

    /**
     * Writes the line and queues the email of each person. A second run writes nothing twice
     *
     * @param  Community  $community  The place of the lines: for an account, the personal community that got the file
     */
    public static function tell(StorageAlert $alert, Community $community): void
    {
        $userIds = $alert->user_id !== null ? [$alert->user_id] : [
            $community->owner_id,
            ...CommunityMember::query()->where('community_id', $community->id)->where('role', KnowiiCommunityMemberRole::Admin)->orderBy('id')->get(['user_id'])->map(static fn (CommunityMember $admin): int => $admin->user_id)->all(),
        ];
        foreach (array_unique($userIds) as $userId) {
            self::tellOne($alert, $community, $userId);
        }
    }

    /**
     * Whether a line or an email about the storage is still for this person: they manage the community, and there is a limit
     */
    public static function isFor(User $user, Community $community): bool
    {
        return Features::limit($community, KnowiiLimit::Storage) !== null && CommunityRoles::isOwnerOrAdmin($user, $community);
    }

    /**
     * One person: the line, the row of the delivery log and the queued email, in one transaction, under the lock of the account.
     * The community comes first, as in every action: its deletion takes the message with it, and the new line names both. The
     * message can go at the same moment: its lock comes before the line, and then there is nothing to tell
     */
    private static function tellOne(StorageAlert $alert, Community $community, int $userId): void
    {
        $line = DB::transaction(static function () use ($alert, $community, $userId): ?Notification {
            Community::query()->whereKey($community->id)->lock('for key share')->first(['id']);
            $user = User::query()->whereKey($userId)->lock('for no key update')->first();
            if ($user === null
                || StorageAlert::query()->whereKey($alert->id)->lock('for key share')->first() === null
                || ! self::isFor($user, $community)
                || Notification::query()->where('user_id', $userId)->where('storage_alert_id', $alert->id)->exists()) {
                return null;
            }
            // One storage, one line to read. "Nearly full" says nothing any more after "full", also when its job runs late. The
            // new line is a row of its own: its email and its numbers in the export are the ones of its message
            if ($alert->percent < StorageAlert::FULL) {
                if (self::of($community)->where('percent', StorageAlert::FULL)->exists()) {
                    return null;
                }
            } else {
                Notification::query()->where('user_id', $userId)->whereNull('read_at')
                    ->whereIn('storage_alert_id', self::of($community)->where('percent', '<', StorageAlert::FULL)->select('id'))->delete();
            }

            $line = Notification::query()->create([
                'user_id' => $userId,
                'community_id' => $community->id,
                'kind' => KnowiiNotificationKind::Storage,
                'storage_alert_id' => $alert->id,
                'dedupe_key' => KnowiiNotificationKind::Storage->value.':'.$alert->id,
            ]);
            if (ModerationNotices::mailRefusal($user) === null) {
                $mail = new StorageNotice($user, $alert, $community);
                Mail::queue($mail->recordDelivery($user));
                MailDelivery::query()->where('cuid', $mail->deliveryCuid)->sole()->items()->create(['notification_id' => $line->id, 'through_item_id' => $alert->id]);
            }

            return $line;
        });

        if ($line !== null) {
            NotificationEvents::changed([$line]);
        }
    }

    /**
     * There is room again: the messages go, and their lines with them. The next time counts as the first one
     */
    private static function forget(Community $community): void
    {
        $alertIds = self::of($community)->pluck('id')->all();
        if ($alertIds === []) {
            return;
        }

        $lines = Notification::query()->whereIn('storage_alert_id', $alertIds)->get(['id', 'cuid', 'user_id', 'community_id']);
        StorageAlert::query()->whereKey($alertIds)->delete();
        NotificationEvents::changed($lines, isNews: false);
    }

    /**
     * @return Builder<StorageAlert>
     */
    private static function of(Community $community): Builder
    {
        return StorageAlert::query()->where(self::target($community));
    }

    /**
     * Whose storage it is
     *
     * @return array{community_id: int}|array{user_id: int}
     */
    private static function target(Community $community): array
    {
        return $community->visibility === KnowiiCommunityVisibility::Personal ? ['user_id' => $community->owner_id] : ['community_id' => $community->id];
    }
}
