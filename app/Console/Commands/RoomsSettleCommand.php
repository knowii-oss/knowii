<?php

namespace App\Console\Commands;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFeature;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\PersonWithoutAnswerException;
use App\Models\Recording;
use App\Models\ReplayRequest;
use App\Models\RoomSession;
use App\Support\Features;
use App\Support\Films\FilmMaking;
use App\Support\Rooms\MediaRoom;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomSessions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * The live rooms, every minute (#1931, ADR 0092): each session that is open here or on the media server. It takes out who may not be
 * there any more, ends what is over, and ends a room that has no open session. So a job or a message of the media server that never
 * came changes nothing for longer than a minute.
 *
 * It runs also while the feature is off: what is open ends then. Without the settings, it ends the rows and calls nobody. It prints
 * one line, with numbers only.
 */
#[Signature('rooms:settle')]
#[Description('Check the open live rooms: who may be there, and which ones are over')]
class RoomsSettleCommand extends Command
{
    /**
     * A room this young can be of a session that opens now
     */
    private const int YOUNG_SECONDS = 60;

    public function handle(): int
    {
        // The recordings and their files, then the films that are made of them (#1939). A person can ask about a film that was never recorded here
        if (Recordings::exist() || Recording::query()->exists() || RecordingParts::areThere() || ReplayRequest::query()->whereNull('answered_at')->exists()) {
            // No error of one of them holds back the others, and the days of the replays last
            rescue(Recordings::finishEnded(...));
            rescue(RecordingParts::tidy(...));
            // A recorder that nobody asks stops after four minutes, so each one is asked before the media server has to answer
            rescue(Recordings::askActive(...));
            rescue(Recordings::askBefore(...));
            rescue(FilmMaking::settle(...));
        }
        $sessions = RoomSession::query()->open()->orderBy('id')->get();
        /** @var list<string> $namesBefore */
        $namesBefore = $sessions->pluck('room_name')->all();
        $open = [];
        foreach ($sessions as $session) {
            if (! RoomSessions::endIfOver($session)) {
                $open[] = $session;
            }
        }
        if (! Features::isConfigured(KnowiiFeature::Rooms)) {
            $this->line("Live rooms: {$sessions->count()} ended. This instance has no media server.");

            return self::SUCCESS;
        }

        try {
            $rooms = app(MediaServer::class)->rooms();
            $names = array_column($rooms, 'name');
            while ($open !== []) {
                try {
                    RoomSessions::settle($open[0], $names);
                } catch (MediaServerRejectedException|PersonWithoutAnswerException) {
                    // About this session only: the others still get their look, and its note stays (RoomPlaces::check)
                } catch (LockTimeoutException) {
                    // The lock is of this session too: another process changes it now
                    rescue(static fn () => RoomNote::keep($open[0]));
                }
                array_shift($open);
            }
            $ended = self::endRoomsWithoutSession($rooms, $namesBefore);
        } catch (MediaServerException $exception) {
            // Nobody is forgotten until the media server answers again
            foreach ($open as $session) {
                rescue(static fn () => RoomNote::keep($session));
            }
            $this->line('Live rooms: '.count($open).' not checked. '.$exception->getMessage());

            return self::SUCCESS;
        }

        $now = RoomSession::query()->open()->count();
        $this->line("Live rooms open: {$now}, ended: ".($sessions->count() - min($now, $sessions->count())).", rooms without a session: {$ended}");

        return self::SUCCESS;
    }

    /**
     * @param  list<MediaRoom>  $rooms
     * @param  list<string>  $namesBefore  The rooms of the sessions that were open when the command started: the end of one has its own job
     *
     * @throws MediaServerException
     */
    private static function endRoomsWithoutSession(array $rooms, array $namesBefore): int
    {
        // Read after the list: a session that opened meanwhile is there
        $known = RoomSession::query()->open()->pluck('room_name')->all();
        $ended = 0;
        foreach ($rooms as $room) {
            if (in_array($room->name, $known, true) || in_array($room->name, $namesBefore, true) || $room->madeAt->gt(now()->subSeconds(self::YOUNG_SECONDS)) || RoomSessions::isLeftAlone($room->name)) {
                continue;
            }
            try {
                app(MediaServer::class)->endRoom($room->name);
                $ended++;
            } catch (MediaServerRejectedException) {
                RoomSessions::leaveAlone($room->name);
            }
        }

        return $ended;
    }
}
