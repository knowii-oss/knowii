<?php

namespace App\Contracts\Rooms;

use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRejectedException;
use App\Support\Rooms\RecorderHealth;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecorderState;
use InvalidArgumentException;

/**
 * What the application asks of the recorder (#1938, ADR 0094). The platform decides when it stores and who said yes. The recorder
 * stores the tracks of the people whose attribute says yes, on the media server, and nobody else.
 *
 * The order: start() enters the room and stores nothing, the mark shows on every screen, then store() begins. The application asks
 * state() each minute: a recorder that nobody asks for ten minutes stops by itself. The page documentation/architecture/recorder.md
 * has every answer.
 *
 * Every call throws RecorderException when it gets no answer or a refusal. No call is tried again here. Two implementations:
 * App\Support\Rooms\HttpRecorder, and Tests\Fakes\FakeRecorder in memory. The same test runs against both
 * (tests/Unit/RecorderContractTest.php).
 */
interface Recorder
{
    /**
     * Enter a room, and store nothing yet. A second call for the same recording gives the state of the first
     *
     * @throws RecorderException
     */
    public function start(RecorderStart $start): RecorderState;

    /**
     * Store from now on. A second call changes nothing
     *
     * @throws RecorderRejectedException The recorder does not know the recording, or it has ended
     * @throws RecorderException|InvalidArgumentException
     */
    public function store(string $recording): RecorderState;

    /**
     * The state, or null when the recorder does not know the recording: it never began, or the recorder started again since. Then
     * its list says what is there (App\Support\Rooms\RecordingList)
     *
     * @throws RecorderException|InvalidArgumentException
     */
    public function state(string $recording): ?RecorderState;

    /**
     * Stop, and close every file. A second call gives the last state, and null means the same as for state()
     *
     * @throws RecorderException|InvalidArgumentException
     */
    public function stop(string $recording): ?RecorderState;

    /**
     * @throws RecorderException
     */
    public function health(): RecorderHealth;
}
