<?php

namespace App\Contracts\Events;

use App\Exceptions\ConflictException;
use App\Models\Event;
use App\Models\ReplayRequest;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

interface AsksAboutReplays
{
    /**
     * This person says that they are in the replay of an event (its cuid) and did not agree (#1941). While their request is open, the answer is that one.
     *
     * @param  array<mixed>  $input
     *
     * @throws ModelNotFoundException<Event> They cannot see the replays of this event and went out of none, or there is no such event
     * @throws ConflictException|ValidationException Nothing to ask about, or too many requests
     */
    public function ask(User $user, string $event, array $input): ReplayRequest;

    /**
     * The people who run the event answer this request (its cuid).
     *
     * @param  array<mixed>  $input
     *
     * @throws ModelNotFoundException<ReplayRequest>|ModelNotFoundException<User>
     * @throws ConflictException|ValidationException|LockTimeoutException It has an answer already
     */
    public function answer(User $user, Event $event, string $request, array $input): Event;
}
