<?php

namespace App\Actions\Events;

use App\Contracts\Events\RemovesReplays;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Remove the replay of an event, or take "there is no replay" back (#1936, ADR 0096): for the people who run the event, at
 * any time. Nothing happens when there is nothing to remove
 */
class RemoveReplay implements RemovesReplays
{
    final public function remove(User $user, Event $event): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        Log::info('Processing request to remove the replay of an event', ['event' => $event->cuid]);

        return ReplayChange::of($user, $event, static function (Event $locked, ?Replay $replay): void {
            $replay?->delete();
        });
    }
}
