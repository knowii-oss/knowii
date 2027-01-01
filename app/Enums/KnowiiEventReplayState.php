<?php

namespace App\Enums;

/**
 * What the members read about the replay of an event (#1936, ADR 0096): Event::replayState() says it, and it is never
 * stored. A replay that is not published changes nothing here, but for a planned one whose film failed.
 * WARNING: aligned with eventReplayStateSchema (event.schema.ts)
 */
enum KnowiiEventReplayState: string
{
    case Published = 'published';
    // The members had it, and it is made again (#1941). It comes back by itself, or a person publishes it (FinishFilms)
    case Again = 'again';
    // The host said that a replay will exist, and it is not late
    case Planned = 'planned';
    // The team said that there is none, also with "Not this time" in the live room, or the planned one did not come in time, or its film failed
    case Unavailable = 'unavailable';
    // Nobody spoke of a replay, or its session went by without a recording
    case Absent = 'absent';
}
