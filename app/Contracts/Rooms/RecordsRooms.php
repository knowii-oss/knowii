<?php

namespace App\Contracts\Rooms;

use App\Models\Event;
use App\Models\Recording;
use App\Models\User;

interface RecordsRooms
{
    /**
     * Start to record the open live room of an event (#1939, ADR 0094): the people who run the room.
     *
     * @return array{Recording, bool} The recording, and whether it is new
     */
    public function start(User $user, Event $event): array;

    /**
     * Stop the recording of the open room. Nothing happens when none runs.
     */
    public function stop(User $user, Event $event): void;

    /**
     * "Not this time": the open session is not recorded, although the event plans a replay. Nothing happens while a recording runs.
     */
    public function skip(User $user, Event $event): void;

    /**
     * Say whether you may be recorded, from your place in the room (ADR 0095 and 0101). A no is confirmed by the recorder.
     *
     * @param  array<mixed>  $input  `recorded`: true or false. `place` and `number`: which place, and which answer of it. With a yes,
     *                               `notice_version`, and `screen` (`recording`, `track`, `sound`) for a shared screen
     * @return bool|null Whether the member is in a recording now. Null: nothing is recorded now
     */
    public function answer(User $user, Event $event, array $input): ?bool;
}
