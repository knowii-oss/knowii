<?php

namespace App\Console\Commands;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMediaServerRefusal;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRefusedException;
use App\Support\Features;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Whether the media server can stop now (#1930): deploy/server/knowii-update.sh asks before it updates the media project. It says
 * how many rooms are open, and never which ones.
 */
#[Signature('rooms:idle')]
#[Description('Say if no live room is open: exit code 0 when none is, 3 when one is, 4 when the media server does not answer')]
class RoomsIdleCommand extends Command
{
    /**
     * A room is open: the media server must go on. The update script reads this number
     */
    public const int ROOM_OPEN = 3;

    /**
     * The media server does not answer, or refuses the key or the secret. The update script reads this number too: any other one
     * says that the application itself could not answer, so its files are not the cause
     */
    public const int NO_ANSWER = 4;

    public function handle(): int
    {
        if (! Features::isConfigured(KnowiiFeature::Rooms)) {
            $this->line('This instance has no live rooms.');

            return self::SUCCESS;
        }

        try {
            $open = count(app(MediaServer::class)->rooms());
        } catch (MediaServerException $exception) {
            $this->line($exception->getMessage());

            // Two clocks that differ are no fault of the media server
            return $exception instanceof MediaServerRefusedException && $exception->reason === KnowiiMediaServerRefusal::Clock ? self::FAILURE : self::NO_ANSWER;
        }

        $this->line($open === 0 ? 'No live room is open.' : "Live rooms that are open: {$open}");

        return $open === 0 ? self::SUCCESS : self::ROOM_OPEN;
    }
}
