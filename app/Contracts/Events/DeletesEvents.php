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
     * and `note`, for the event of another host, and for an event with an open case about another person that this person may
     * decide on, also when the event is theirs now (#1394): the author of the case reads them in a statement.
     *
     * @param  array<mixed>  $input
     *
     * @throws BusinessException for a delete without a rule of an event that members still expect: cancel it first
     */
    public function delete(User $user, Event $event, array $input = []): void;

    /**
     * The team removes the event through its decision on the open case of that event (#1394): the person must be able to
     * decide on the case, which holds the rule and the note, as the event is now (the rank above its host of today).
     *
     * @throws AuthorizationException for another event, a case that is not open, or a person who may not decide on it
     */
    public function removeByDecision(User $user, Event $event, ModerationCase $case): void;
}
