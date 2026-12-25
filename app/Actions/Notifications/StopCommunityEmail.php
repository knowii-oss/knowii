<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\StopsCommunityEmail;
use App\Models\Community;
use App\Models\NotificationEmailCommunityStop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;

/**
 * "Stop all email from this community" (#1393, ADR 0084). The gate of the notification email reads the row at the send, so a
 * stop counts for an email that waits in the queue too.
 */
final class StopCommunityEmail implements StopsCommunityEmail
{
    final public function stop(User $user, Community $community): void
    {
        self::authorize($user, $community);

        $stop = NotificationEmailCommunityStop::query()->createOrFirst(['user_id' => $user->id, 'community_id' => $community->id]);
        if ($stop->wasRecentlyCreated) {
            Log::info('The notification email of a community was stopped', ['user' => $user->cuid, 'community' => $community->cuid]);
        }
    }

    final public function turnOn(User $user, Community $community): void
    {
        self::authorize($user, $community);

        $deleted = NotificationEmailCommunityStop::query()->where('user_id', $user->id)->where('community_id', $community->id)->delete();
        if ($deleted > 0) {
            Log::info('The notification email of a community was turned on again', ['user' => $user->cuid, 'community' => $community->cuid]);
        }
    }

    /**
     * @throws AuthorizationException
     */
    private static function authorize(User $user, Community $community): void
    {
        if (! $user->belongsToCommunity($community)) {
            throw new AuthorizationException('Only the members of the community choose if it sends them email');
        }
    }
}
