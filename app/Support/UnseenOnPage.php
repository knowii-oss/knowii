<?php

namespace App\Support;

use App\Constants;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lines about a page and its comments that the member did not see yet, the newest ones first (#1393, ADR 0042 point 10).
 *
 * The server cannot see the tab, so a page never marks a line as seen: it gives these lines in the prop
 * `unseenNotifications`, and NotificationsProvider (front end) marks them when the tab is visible. The prop is a closure: a
 * partial reload, which does not ask for it, does not read them.
 */
final class UnseenOnPage
{
    /**
     * `updated_at` moves when something joins the line: the client marks each state of a line once
     *
     * @return list<array{cuid: string, updated_at: string}>
     */
    public static function of(?User $user, Post|CommunityResource|Event $item): array
    {
        if ($user === null) {
            return [];
        }
        $column = match (true) {
            $item instanceof Post => 'post_id',
            $item instanceof CommunityResource => 'community_resource_id',
            $item instanceof Event => 'event_id',
        };

        return array_values(Notification::query()
            ->where('user_id', $user->id)
            ->whereNull('seen_at')
            ->where(static fn (Builder $query) => $query
                ->whereIn('comment_id', Comment::query()->where($column, $item->id)->select('id'))
                // A mention in the post, or a new post
                ->when($item instanceof Post, static fn (Builder $post) => $post->orWhere('post_id', $item->id)))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(Constants::NOTIFICATIONS_SEEN_MAX)
            ->get(['id', 'cuid', 'updated_at'])
            ->map(static fn (Notification $line): array => ['cuid' => $line->cuid, 'updated_at' => $line->updated_at->toIso8601ZuluString()])
            ->all());
    }
}
