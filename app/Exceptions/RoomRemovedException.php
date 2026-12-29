<?php

namespace App\Exceptions;

use App\Models\Event;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The 404 of the live rooms for a person whom the team removed from the open session, and who still sees the event (#1934). The
 * answer says so, in these words. Everybody else reads the standard text of a 404
 *
 * @extends ModelNotFoundException<Event>
 */
final class RoomRemovedException extends ModelNotFoundException
{
    public const string WORDS = 'The team removed you from this session.';

    public static function from(Event $event): self
    {
        $exception = new self;

        return $exception->setModel(Event::class, [$event->cuid]);
    }
}
