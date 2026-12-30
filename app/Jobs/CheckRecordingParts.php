<?php

namespace App\Jobs;

use App\Models\Recording;
use App\Support\Rooms\RecordingParts;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Compares the files of a recording that is over with the proofs (#1939): RecordingParts::check. `rooms:settle` sends it again until it
 * is done.
 */
class CheckRecordingParts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    /**
     * @param  string  $recording  Its cuid
     */
    public function __construct(public readonly string $recording)
    {
        $this->afterCommit();
    }

    final public function uniqueId(): string
    {
        return $this->recording;
    }

    final public function handle(): void
    {
        $recording = Recording::query()->where('cuid', $this->recording)->first();
        if ($recording !== null) {
            RecordingParts::check($recording);
        }
    }
}
