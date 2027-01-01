<?php

namespace App\Actions\Events;

use App\Contracts\Events\RemovesReplays;
use App\Enums\KnowiiReplaySource;
use App\Jobs\WriteRemoval;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use App\Support\ContentFiles;
use App\Support\Removals\RemovalLine;
use App\Support\Rooms\RecordingParts;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Remove the replay of an event, or take "there is no replay" back (#1936, ADR 0096): for the people who run the event, at
 * any time. With `expected_version`, only the replay that the person saw goes (ReplayChange). Without it, nothing happens when
 * there is nothing to remove. A stored film goes with its replay, at once and for good (#1937).
 * The film of a recording takes the files of the recordings with it (#1939): with them, the next minute would make it again. A newer film of the
 * event (#1941) goes too
 */
class RemoveReplay implements RemovesReplays
{
    final public function remove(User $user, Event $event, array $input = []): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        Log::info('Processing request to remove the replay of an event', ['event' => $event->cuid]);

        /** @var array{expected_version?: string} $validated */
        $validated = Validator::make($input, [ReplayChange::FIELD_EXPECTED_VERSION => ReplayChange::EXPECTED_VERSION_RULES])->validate();

        return ReplayChange::of($user, $event, $validated['expected_version'] ?? null, static fn (Event $locked, ?Replay $replay) => $replay === null ? null : self::letGo($locked, $replay));
    }

    /**
     * In the transaction of the caller, who has the row of the event locked. After a restore the list of removals does it again
     */
    public static function letGo(Event $locked, Replay $replay): void
    {
        $files = ContentFiles::ofEvent($locked);
        if ($replay->source === KnowiiReplaySource::Recording || $locked->nextReplay !== null) {
            RecordingParts::removeWithReplay($locked);
        }
        $locked->nextReplay?->delete();
        $replay->delete();
        $files->go();
        WriteRemoval::soon(RemovalLine::replay($replay->cuid));
    }
}
