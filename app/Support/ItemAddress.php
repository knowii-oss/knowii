<?php

namespace App\Support;

use App\Contracts\Comments\HoldsComments;
use App\Models\ChatMessage;
use App\Models\Cohort;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\Post;
use App\Models\Space;

/**
 * The address of the page of an item, and of the item in it: the one builder of the server (#1393). The rules are the ones of
 * notificationHref() (apps/knowii/src/Components/Notifications/notification-link.ts), and one table of cases
 * (tests/Fixtures/item-addresses.json) tests both.
 */
final class ItemAddress
{
    /**
     * The query parameter that opens a thread of a chat, and the ones that name an item. WARNING: aligned with
     * notification-link.ts
     */
    public const string THREAD = 'thread';

    public const string COMMENT = 'comment';

    public const string MESSAGE = 'message';

    public static function ofPage(HoldsComments $page, Community $community, Space $space): string
    {
        ['name' => $route, 'parameter' => $parameter] = $page::commentPage();

        return route($route, ['communitySlug' => $community->slug, 'spaceSlug' => $space->slug, $parameter => $page->slug]);
    }

    /**
     * The address of a comment in its page
     */
    public static function ofComment(string $pageUrl, Comment $comment): string
    {
        return $pageUrl.self::commentAnchor($comment);
    }

    /**
     * The address of an item for an email. A reader who is signed out goes to the sign-in page first, and a browser never sends
     * the part after "#" to the server: so the query names the item too, and the page opens it with either form.
     *
     * @param  HoldsComments|null  $page  the page of a comment or of a post, the event of a message of a session (#1935), or null for
     *                                    a message of a chat space. A reply in a chat space needs its parent loaded
     */
    public static function forMail(Post|Comment|ChatMessage $item, Community $community, Space $space, ?HoldsComments $page): string
    {
        if ($item instanceof ChatMessage && $page !== null) {
            return self::ofPage($page, $community, $space).'?'.http_build_query([self::MESSAGE => $item->cuid]).self::messageAnchor($item);
        }
        if ($item instanceof ChatMessage) {
            $thread = $item->parent === null ? [] : [self::THREAD => $item->parent->cuid];
            $room = route('spaces.show', ['communitySlug' => $community->slug, 'spaceSlug' => $space->slug]);

            return $room.'?'.http_build_query([...$thread, self::MESSAGE => $item->cuid]).self::messageAnchor($item);
        }
        if ($page === null) {
            return route('spaces.show', ['communitySlug' => $community->slug, 'spaceSlug' => $space->slug]);
        }

        $url = self::ofPage($page, $community, $space);

        return $item instanceof Comment ? $url.'?'.http_build_query([self::COMMENT => $item->cuid]).self::commentAnchor($item) : $url;
    }

    /**
     * The address of a direct message for an email, in the form of forMail(): the page of the conversation, and the message in it
     */
    public static function ofDirectMessage(ChatMessage $message, Community $community, Conversation $conversation): string
    {
        return route('messages.show', ['communitySlug' => $community->slug, 'conversationCuid' => $conversation->cuid])
            .'?'.http_build_query([self::MESSAGE => $message->cuid]).self::messageAnchor($message);
    }

    /**
     * "Your access" on the page about the community (#1452): the groups of the reader. WARNING: aligned with notificationHref()
     */
    public static function ofOwnAccess(Community $community): string
    {
        return route('communities.about', ['communitySlug' => $community->slug]).'#your-access-title';
    }

    /**
     * The page of a cohort (#2063): the one with the notice, or its program for a person who is in it. WARNING: aligned with notificationHref()
     */
    public static function ofCohort(Cohort $cohort): string
    {
        return route('programs.cohort', ['communitySlug' => $cohort->community->slug, 'programSlug' => $cohort->program->slug, 'cohortSlug' => $cohort->slug]);
    }

    /**
     * WARNING: aligned with commentAnchor() (CommentSection.tsx)
     */
    private static function commentAnchor(Comment $comment): string
    {
        return '#comment-'.$comment->cuid;
    }

    /**
     * WARNING: aligned with messageAnchor() (notification-link.ts)
     */
    private static function messageAnchor(ChatMessage $message): string
    {
        return '#message-'.$message->cuid;
    }
}
