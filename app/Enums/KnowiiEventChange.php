<?php

namespace App\Enums;

/**
 * What a line of the kind `event_changed` says (#1482, ADR 0080): stored in `notifications.event_change`, as a code, so
 * that the client writes the sentence. The last change of the event wins.
 */
enum KnowiiEventChange: string
{
    // The start or the end moved: "Moved: <title>. New time: <start>"
    case Moved = 'moved';
    // The meeting address or the place changed: "Place or meeting address changed: <title>"
    case Details = 'details';
    // "Cancelled: <title>"
    case Cancelled = 'cancelled';
    // A cancelled event is published again: "Back on: <title>"
    case Restored = 'restored';

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
