<?php

namespace App\Enums;

/**
 * How a request about a replay ended (#1941, ADR 0104, point 11): the people who run the event answered, or the replay is not there any more.
 *
 * WARNING: aligned with replay_requests_answer_check (2027_01_19_100000_create_replay_requests_table) and endOfRequest (user-recording.schema.ts)
 */
enum KnowiiReplayAnswer: string
{
    case TakenOut = 'taken_out';
    case NotInIt = 'not_in_it';
    // No answer: what this person saw is not there any more. It was deleted, or a link took its place
    case Gone = 'gone';
}
