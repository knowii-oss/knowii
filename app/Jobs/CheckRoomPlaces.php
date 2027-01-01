<?php

namespace App\Jobs;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerUnavailableException;
use App\Exceptions\PersonWithoutAnswerException;
use App\Models\RoomSession;
use App\Support\Features;
use App\Support\Rooms\MediaServerPause;
use App\Support\Rooms\RoomSessions;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Looks at one open session again (#1931, ADR 0093): who may still be there, and whether it goes on (RoomSessions::settle). An
 * access that changed, a person who came or went: the job is the same, and it asks the database and the media server of now.
 *
 * Jobs that wait for the same session are one. Its lock goes before the job reads, so a change that is stored later sends a new
 * one. Send it after the commit, never inside a transaction: the lock is a row when the cache is the database.
 *
 * Without an answer of the media server it is tried again after TRY_AGAIN_SECONDS, then it ends without a failed job:
 * `rooms:settle` goes on each minute. A try that comes in the pause after such a call asks nobody (MediaServerPause), so the worker
 * of the live updates waits for one call at a time.
 */
class CheckRoomPlaces implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const array TRY_AGAIN_SECONDS = [1, 5, 15];

    /**
     * The first run and one for each pause
     */
    public const int TRIES = 4;

    public int $tries = self::TRIES;

    /**
     * A job that got lost keeps nobody else out for longer
     */
    public int $uniqueFor = 60;

    /**
     * @param  bool  $isSecondLook  The look after a removal: it asks for no third one
     * @param  string  $for  A look at a moment of its own, for the small groups (ADR 0106). A look of now never takes its place
     */
    public function __construct(public readonly string $session, public readonly bool $isSecondLook = false, public readonly string $for = '')
    {
        $this->onQueue(Constants::QUEUE_BROADCASTS);
    }

    final public function uniqueId(): string
    {
        return $this->session.($this->isSecondLook ? ':second' : '').($this->for === '' ? '' : ':'.$this->for);
    }

    final public function handle(): void
    {
        if (! Features::exists(KnowiiFeature::Rooms)) {
            return;
        }
        $session = RoomSession::query()->open()->where('cuid', $this->session)->first();
        if ($session === null) {
            return;
        }

        if (MediaServerPause::isOn()) {
            self::tryAgain($this, $this->attempts(), $session->cuid);

            return;
        }

        try {
            RoomSessions::settle($session, looksAgain: ! $this->isSecondLook);
        } catch (MediaServerException|LockTimeoutException $exception) {
            if ($exception instanceof MediaServerUnavailableException || $exception instanceof PersonWithoutAnswerException) {
                MediaServerPause::start();
            }
            self::tryAgain($this, $this->attempts(), $session->cuid);
        }
    }

    /**
     * The pause of the next try, or one line for the operator after the last one. It names the session, never a person
     */
    public static function tryAgain(self|EndRooms $job, int $attempt, ?string $session = null): void
    {
        $pause = self::TRY_AGAIN_SECONDS[$attempt - 1] ?? null;
        if ($pause !== null) {
            $job->release($pause);

            return;
        }
        Log::error('The media server does not answer about a live room. The next check comes within a minute.', $session === null ? [] : ['session' => $session]);
    }
}
