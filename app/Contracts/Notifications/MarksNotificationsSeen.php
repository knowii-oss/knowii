<?php

namespace App\Contracts\Notifications;

use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Post;
use App\Models\User;

interface MarksNotificationsSeen
{
    /**
     * The lines were on screen: set `seen_at` on the rows of the member. Rows that do not exist, or that belong to
     * another member, are ignored.
     *
     * @param  array<mixed>  $input  notification_cuids: 1 to 100 cuids
     */
    public function seen(User $user, array $input): void;

    /**
     * The member loads the page of a post, of a resource or of an event: the rows about its comments, and about the post
     * itself, are seen (not read).
     */
    public function seenOn(User $user, Post|CommunityResource|Event $item): void;
}
