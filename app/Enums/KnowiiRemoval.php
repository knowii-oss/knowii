<?php

namespace App\Enums;

/**
 * What a line of the list of removals is about (#1941, ADR 0104, point 14). The value is the first word of the name of its file
 */
enum KnowiiRemoval: string
{
    /**
     * A person deleted their account, with what they chose about their texts and the replays
     */
    case Account = 'account';
    /**
     * A person went out of the recordings and the replay of an event
     */
    case Person = 'person';
    /**
     * The people who run an event removed its replay
     */
    case Replay = 'replay';
    /**
     * "I did not agree" got an answer
     */
    case Request = 'request';
}
