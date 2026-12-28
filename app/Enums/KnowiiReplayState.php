<?php

namespace App\Enums;

/**
 * The state of the row of a replay (#1936, ADR 0096), for the people who run the event. What the members read is
 * KnowiiEventReplayState. WARNING: aligned with a check of the table `replays`
 */
enum KnowiiReplayState: string
{
    case Uploading = 'uploading';
    // The recording or the file is there, and nothing makes the film yet
    case Waiting = 'waiting';
    case Making = 'making';
    // It can be watched. Members see it once it is published
    case Ready = 'ready';
    case Failed = 'failed';
    // The team said that there is no replay
    case None = 'none';
}
