<?php

namespace App\Contracts\Rooms;

use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRejectedException;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderHealth;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecorderState;
use InvalidArgumentException;

/**
 * What the application asks of the recorder (#1938, ADR 0094). The platform decides when it stores and who said yes. The recorder
 * stores what the last list of the platform holds (ADR 0101), and nothing else.
 *
 * The order: start() enters the room and stores nothing, people() gives the first list, the mark shows on every screen, then store()
 * begins. The number of this first list is taken after start() has answered. The application asks state() each minute: a recorder that
 * nobody asks for four minutes stops by itself. The page documentation/architecture/recorder.md has every answer.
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
     * Say who may be stored, as a whole list. After this call nothing of anybody else is stored, and their files are closed. The
     * highest number of a recording counts, in whatever order the lists come, also after a start that failed. It does not wait until
     * the recorder is in the room, and it is no question about the recording: only state() keeps it alive
     *
     * @param  positive-int  $number
     * @param  list<RecordedPerson>  $people
     *
     * @throws RecorderRejectedException Newer: a list with a higher number counts already. Unknown or Ended: nothing is stored
     * @throws RecorderException|InvalidArgumentException
     */
    public function people(string $recording, int $number, array $people): void;

    /**
     * Store from now on, when the recorder has the list with this number or a newer one. A second call changes nothing
     *
     * @param  int  $list  Its number was taken after start() had answered. 0 is "without a list": then nobody is stored
     *
     * @throws RecorderRejectedException The recorder does not know the recording, it has ended, or the list is not there
     * @throws RecorderException|InvalidArgumentException
     */
    public function store(string $recording, int $list): RecorderState;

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
