<?php

namespace App\Enums;

/**
 * What a line of the check of a program is about (#1867, design 6.5). The line has its words too: a client that does not know
 * a code still shows them.
 */
enum KnowiiProgramCheckCode: string
{
    // The door is for groups, and has none
    case NoGroup = 'no_group';
    // No group of the door opens every required step. The editor asks before the publication
    case NobodyCompletes = 'nobody_completes';
    // Some steps are closed for some of the people who can start
    case Closed = 'closed';
    // The person who asks cannot open these steps: nothing more is said of them
    case Unknown = 'unknown';
    case DraftEvent = 'draft_event';
    case CancelledEvent = 'cancelled_event';
    // The event is over and has no replay
    case PastEvent = 'past_event';
    case EmptyCourse = 'empty_course';
    case NoMinutes = 'no_minutes';
    case LongStart = 'long_start';
    // What a person whom the door does not let in can try (#1881): no lesson, or not the first one
    case NothingToTry = 'nothing_to_try';
    case ClosedStart = 'closed_start';
    // A free lesson has a quiz, which is not in the free preview
    case QuizNotFree = 'quiz_not_free';
}
