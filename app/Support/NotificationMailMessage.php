<?php

namespace App\Support;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;

/**
 * One direct message that a notification email holds (#1393, ADR 0084). It has no line in the notifications, no space and no
 * title: the read marker of the conversation says what the member did not see. Only NotificationMailItems makes it, after
 * every check on fresh data, like a NotificationMailItem.
 */
final readonly class NotificationMailMessage
{
    /**
     * The items of one conversation have the same key
     */
    public string $thread;

    /**
     * @param  User  $author  the author of the message, never blocked and never deleted
     */
    public function __construct(public Conversation $conversation, public ChatMessage $item, public User $author, public Community $community)
    {
        $this->thread = 'conversation:'.$conversation->id;
    }

    public function group(): KnowiiNotificationEmailGroup
    {
        return KnowiiNotificationEmailGroup::DirectMessages;
    }
}
