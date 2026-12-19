<?php

namespace App\Contracts\Conversations;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;

interface LeavesConversations
{
    /**
     * The participant leaves the group conversation: they no longer read it, and the others read that they left
     */
    public function leave(User $user, Conversation $conversation): void;

    /**
     * A person who is no longer a member of the community (they left it, or a manager removed them) leaves its group
     * conversations by the rule of a leave, with the same line. Their one-to-one conversations stay. Runs in the
     * transaction of the caller when there is one.
     */
    public function forFormerMember(User $user, Community $community): void;

    /**
     * The account is deleted: it leaves every conversation by the rule of a leave, without a line. Runs in the
     * transaction of the deletion.
     */
    public function forDeletedAccount(User $user): void;
}
