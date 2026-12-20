<?php

namespace App\Contracts\Chat;

use App\Models\ChatMessage;
use App\Models\ModerationCase;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface DeletesChatMessages
{
    /**
     * The author or a moderator deletes a message; it stays as a marker (#1185).
     */
    public function delete(User $user, ChatMessage $message): void;

    /**
     * The team removes a reported direct message through its decision on the open case of that message (#1394, ADR 0028
     * point 3): the person must be able to decide on the case. It stays as a marker, as a delete does.
     *
     * @throws AuthorizationException for another message, a case that is not open, or a person who may not decide on it
     */
    public function removeByDecision(User $user, ChatMessage $message, ModerationCase $case): void;
}
