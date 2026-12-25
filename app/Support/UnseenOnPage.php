<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiNotificationKind;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Post;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * The lines about a page and the comments that it shows, which the member did not see yet, the newest ones first (#1393,
 * #1853, ADR 0042 point 10). A line belongs to the page of comments that shows its last comment.
 *
 * The server cannot see the tab, so a page never marks a line as seen: it gives these lines, in the prop
 * `unseenNotifications` for the first page of comments and in `metadata.unseenNotifications` of the API for each page, and
 * NotificationsProvider (front end) marks them when the tab is visible. The prop is a closure: a partial reload, which does
 * not ask for it, does not read them.
 */
final class UnseenOnPage
{
    /**
     * The lines of the page of the item, with the lines about a post itself (a mention in it, or a new post)
     *
     * @param  list<int>|null  $shown  the comments that the page shows, or null for all of them (CommentThread::page())
     * @return list<array{cuid: string, updated_at: string}>
     */
    public static function of(?User $user, Post|CommunityResource|Event $item, ?array $shown = null): array
    {
        return $user === null ? [] : self::lines($user, $item, $shown, $item instanceof Post);
    }

    /**
     * The lines of one page of comments, for the API. With a token, they need the ability of the notifications
     *
     * @param  list<int>|null  $shown  the comments of the page, or null when it holds all of them
     * @return list<array{cuid: string, updated_at: string}>
     */
    public static function ofComments(Request $request, Post|CommunityResource|Event $item, ?array $shown): array
    {
        $user = $request->user();
        if ($user === null) {
            return [];
        }
        // A TransientToken (web session) or none, despite the PHPDoc of HasApiTokens
        /** @var PersonalAccessToken|TransientToken|null $token */
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken && ! $token->can('notifications:read') ? [] : self::lines($user, $item, $shown, false);
    }

    /**
     * @param  list<int>|null  $shown
     * @return list<array{cuid: string, updated_at: string}>
     */
    private static function lines(User $user, Post|CommunityResource|Event $item, ?array $shown, bool $withPost): array
    {
        $column = match (true) {
            $item instanceof Post => 'post_id',
            $item instanceof CommunityResource => 'community_resource_id',
            $item instanceof Event => 'event_id',
        };

        return self::linesOf($user, static fn (Builder $query) => $query
            ->when(
                $shown === null,
                static fn (Builder $all) => $all->whereIn('comment_id', Comment::query()->where($column, $item->id)->select('id')),
                static fn (Builder $some) => $some->whereIn('id', NotificationLines::endingOn($user, $column, $item->id, $shown ?? [])),
            )
            ->when($withPost, static fn (Builder $post) => $post->orWhere('post_id', $item->id)));
    }

    /**
     * The line about a new report, on the page of its case (#1480): a person who opens the case from the queue saw it
     *
     * @return list<array{cuid: string, updated_at: string}>
     */
    public static function ofCase(User $user, ModerationCase $case): array
    {
        return self::linesOf($user, static fn (Builder $query) => $query->where('moderation_case_id', $case->id)->where('kind', KnowiiNotificationKind::ReportNew));
    }

    /**
     * `updated_at` moves when something joins the line: the client marks each state of a line once
     *
     * @param  Closure(Builder<Notification>): Builder<Notification>  $about
     * @return list<array{cuid: string, updated_at: string}>
     */
    private static function linesOf(User $user, Closure $about): array
    {
        return array_values(Notification::query()
            ->where('user_id', $user->id)
            ->whereNull('seen_at')
            ->where($about)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(Constants::NOTIFICATIONS_SEEN_MAX)
            ->get(['id', 'cuid', 'updated_at'])
            ->map(static fn (Notification $line): array => ['cuid' => $line->cuid, 'updated_at' => $line->updated_at->toIso8601ZuluString()])
            ->all());
    }
}
