<?php

namespace App\Jobs;

use App\Constants;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFeature;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\MediaServerUnavailableException;
use App\Support\Features;
use App\Support\Rooms\MediaServerPause;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Ends rooms on the media server (#1931, ADR 0092), after their sessions ended or went with their event. It runs also while the
 * live rooms are switched off: what is open ends then. Without an answer it is tried again, and after that `rooms:settle` ends each
 * room that has no open session.
 */
class EndRooms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = CheckRoomPlaces::TRIES;

    /**
     * @param  list<string>  $rooms  The names on the media server
     * @param  array<string, string>  $recordings  The recordings that the recorder can still hold, with the room of each: it closes their
     *                                             files before the room goes (#1939)
     */
    public function __construct(public readonly array $rooms, public readonly array $recordings = [])
    {
        $this->onQueue(Constants::QUEUE_BROADCASTS);
        $this->afterCommit();
    }

    final public function handle(): void
    {
        // The operator took the settings away: there is no media server to ask
        if (! Features::isConfigured(KnowiiFeature::Rooms)) {
            return;
        }
        foreach ($this->recordings as $name => $room) {
            Recordings::letGo($name, $room);
        }
        if (MediaServerPause::isOn()) {
            CheckRoomPlaces::tryAgain($this, $this->attempts());

            return;
        }

        foreach ($this->rooms as $room) {
            try {
                app(MediaServer::class)->endRoom($room);
            } catch (MediaServerRejectedException) {
                RoomSessions::leaveAlone($room);
            } catch (MediaServerException $exception) {
                if ($exception instanceof MediaServerUnavailableException) {
                    MediaServerPause::start();
                }
                CheckRoomPlaces::tryAgain($this, $this->attempts());

                return;
            }
        }
    }
}
