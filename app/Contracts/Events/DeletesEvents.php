<?php

namespace App\Contracts\Events;

use App\Exceptions\BusinessException;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface DeletesEvents
{
    /**
     * Delete an event (#1513, ADR 0053): the host, and the moderators of the space who rank above the host. Input: `ground`
     * and `note`, for the event of another host only (#1394): the host reads them in their statement.
     *
     * @param  array<mixed>  $input
     *
     * @throws BusinessException for an event that members still expect: cancel it first
     */
    public function delete(User $user, Event $event, array $input = []): void;

    /**
     * The team removes the event through its decision on the open case of that event (#1394): the person must be able to
     * decide on the case, which holds the rule and the note.
     *
     * @throws AuthorizationException for another event, a case that is not open, or a person who may not decide on it
     * @throws BusinessException for an event that members still expect: cancel it first
     */
    public function removeByDecision(User $user, Event $event, ModerationCase $case): void;
}
