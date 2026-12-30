<?php

namespace App\Jobs;

use App\Constants;
use App\Exceptions\MediaServerException;
use App\Models\Recording;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The next step of one recording at its moment (#1939): the end of the countdown, and the minute after the last person who can run the
 * room left. It looks at the rows and the servers of now, so a late one, or a second one, changes nothing more. `rooms:settle` takes the
 * step of a job that never came.
 */
class AdvanceRecording implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * @param  string  $recording  Its cuid
     */
    public function __construct(public readonly string $recording)
    {
        $this->onQueue(Constants::QUEUE_BROADCASTS);
    }

    final public function handle(): void
    {
        $recording = Recording::query()->active()->where('cuid', $this->recording)->first();
        if ($recording === null) {
            return;
        }
        Recordings::advance($recording);
        $session = $recording->roomSession;
        if ($session->ended_at === null) {
            try {
                RoomSessions::settle($session);
            } catch (MediaServerException|LockTimeoutException) {
                // The next check comes within a minute
            }
        }
    }
}
