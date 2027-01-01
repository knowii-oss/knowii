<?php

namespace App\Contracts\Events;

use App\Exceptions\ConflictException;
use App\Exceptions\MediaServerException;
use App\Models\Event;
use App\Models\ReplayRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

interface TakesPeopleOut
{
    /**
     * This person takes themselves out of every recording and of the replay of an event (#1941). Their own yes is the right: they need no
     * access to the event any more. A second time changes nothing.
     *
     * @param  string  $event  The cuid of the event
     *
     * @throws ModelNotFoundException<Event> They said yes to no recording of it, or there is no such event
     * @throws ConflictException They are recorded at this moment
     * @throws MediaServerException|LockTimeoutException Nobody can say whether they are recorded now
     */
    public function takeOutOneself(User $user, string $event): void;

    /**
     * The people who run the event take somebody out who asked them. Only a person who is in the replay.
     *
     * @param  ?ReplayRequest  $asked  The request of somebody else that this answers, in the same transaction
     *
     * @throws ModelNotFoundException<User> This person is not in the replay
     * @throws ConflictException The request has an answer already
     * @throws LockTimeoutException
     */
    public function takeOut(User $user, Event $event, string $personCuid, ?ReplayRequest $asked = null): Event;

    /**
     * The operator of the instance takes a person out who asked them (`replays:take-out`). The person reads it as `takeOut`
     *
     * @throws LockTimeoutException
     */
    public function takeOutFor(User $person, Event $event): void;

    /**
     * After a restore: this person went out at this moment, and the database does not know it (ApplyRemovals). Only a yes from before the
     * moment ends, and the 7 days of a film begin then. When they are over, the film is deleted now.
     */
    public function takeOutAgain(User $person, Event $event, CarbonImmutable $at, bool $isByTeam): void;

    /**
     * This account is deleted now, with "Take me out" as the answer: the person goes out of each stored film, in the transaction of the
     * caller, who has the row of the account locked. A film that cannot be made again is deleted, without the 7 days.
     */
    public function takeOutWithAccount(User $user): void;
}
