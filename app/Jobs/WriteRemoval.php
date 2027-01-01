<?php

namespace App\Jobs;

use App\Support\Removals\ApplyRemovals;
use App\Support\Removals\RemovalLine;
use App\Support\Removals\RemovalList;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Writes one line of the list of removals (#1941, RemovalList). It is queued in the transaction that deletes or takes out, so a stop after the
 * commit loses no line. It is tried until the line is there, however long the disk refuses.
 *
 * It writes nothing about what is still there: a queue that is not in the database has the job before the commit, or without one. A line of a
 * deletion that did not happen would delete the account at the next start.
 */
class WriteRemoval implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // How often it looks for the end of a transaction
    private const int LOOKS = 10;

    /**
     * No limit
     */
    public int $tries = 0;

    public int $backoff = 60;

    public function __construct(public readonly RemovalLine $line)
    {
        $this->beforeCommit();
    }

    final public function handle(): void
    {
        // With a queue that works at once, this is still inside the transaction
        DB::afterCommit(function (): void {
            if (! ApplyRemovals::isOpen($this->line)) {
                RemovalList::write($this->line);
            } elseif ($this->attempts() < self::LOOKS) {
                $this->release($this->backoff);
            }
        });
    }
}
