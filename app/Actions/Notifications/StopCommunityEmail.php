<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\StopsCommunityEmail;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\NotificationEmailCommunityStop;
use App\Models\User;
use App\Support\NotificationMailWaits;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * "Stop all email from this community" (#1393, ADR 0084). The gate of the notification email reads the row at the send, so a
 * stop counts for an email that waits in the queue too. A stop exists only for a member of the community: the check of the
 * membership and the write are under one lock.
 */
final class StopCommunityEmail implements StopsCommunityEmail
{
    /**
     * After a deadlock with another write of the account or of the community, the write runs again
     */
    private const int ATTEMPTS = 3;

    final public function stop(User $user, Community $community): void
    {
        $changed = self::asMember($user, $community, static fn (): bool => NotificationEmailCommunityStop::query()
            ->createOrFirst(['user_id' => $user->id, 'community_id' => $community->id])
            ->wasRecentlyCreated);
        if ($changed) {
            Log::info('The notification email of a community was stopped', ['user' => $user->cuid, 'community' => $community->cuid]);
        }
    }

    final public function turnOn(User $user, Community $community): void
    {
        $changed = self::asMember($user, $community, static fn (): bool => NotificationEmailCommunityStop::query()
            ->where('user_id', $user->id)
            ->where('community_id', $community->id)
            ->delete() > 0);
        if ($changed) {
            Log::info('The notification email of a community was turned on again', ['user' => $user->cuid, 'community' => $community->cuid]);
        }
    }

    /**
     * Writes for a member of the community, and says whether the write changed something. The account comes first, as in the
     * deletion of an account: one of the two waits for the other. Then the community and the membership, as
     * Community::removeUser() takes them: the end of the membership deletes the row that is locked here, so it waits for
     * the write and then deletes the stop, or it comes first and the write is refused.
     *
     * @param  Closure(): bool  $write
     *
     * @throws AuthorizationException
     */
    private static function asMember(User $user, Community $community, Closure $write): bool
    {
        return DB::transaction(static function () use ($user, $community, $write): bool {
            User::query()->whereKey($user->id)->lock('for key share')->first(['id']);
            Community::query()->whereKey($community->id)->lock('for key share')->first(['id']);
            $membership = CommunityMember::query()->where('community_id', $community->id)->where('user_id', $user->id)->lock('for key share')->first(['id']);
            // The owner has no row of membership. Read after the lock: a transfer can have ended meanwhile
            if ($membership === null && ! Community::query()->whereKey($community->id)->where('owner_id', $user->id)->exists()) {
                throw new AuthorizationException('Only the members of the community choose if it sends them email');
            }

            $changed = $write();
            if ($changed) {
                NotificationMailWaits::wake($user);
            }

            return $changed;
        }, self::ATTEMPTS);
    }
}
