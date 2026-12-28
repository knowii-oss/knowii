<?php

namespace App\Support;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiNotificationReason;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use LogicException;

/**
 * One reply or mention that a notification email holds (#1393, ADR 0084), with what the email may show around it. Only
 * NotificationMailItems makes it, after every check on fresh data: the email is built from it with no second read.
 */
final readonly class NotificationMailItem
{
    /**
     * @param  int  $notificationId  the line of the notifications that holds the item
     * @param  User  $author  the author of the item, never blocked and never deleted
     * @param  Post|CommunityResource|Event|Page|null  $page  the page that shows the item, or null for a message of a chat
     * @param  ?string  $title  the title of the page, or null when the email may not show it (deleted, under an open report, by
     *                          a person that the member blocked) and for a message of a chat
     * @param  Post|Comment|ChatMessage|Event|Page|null  $quoted  what the item answers, or null when the email may not quote it
     * @param  bool  $isRestricted  not everybody reads the space: the subject of the email holds no title
     * @param  string  $thread  the items of one thread have the same key
     * @param  KnowiiNotificationReason  $reason  why the member got the line, as Notification::reason()
     */
    public function __construct(
        public int $notificationId,
        public KnowiiNotificationKind $kind,
        public Post|Comment|ChatMessage $item,
        public User $author,
        public Community $community,
        public Space $space,
        public Post|CommunityResource|Event|Page|null $page,
        public ?string $title,
        public Post|Comment|ChatMessage|Event|Page|null $quoted,
        public bool $isRestricted,
        public string $thread,
        public KnowiiNotificationReason $reason,
    ) {}

    public function group(): KnowiiNotificationEmailGroup
    {
        return $this->kind->emailGroup() ?? throw new LogicException('No email holds a line of the kind '.$this->kind->value);
    }
}
