<?php

namespace App\Listeners;

use App\Support\SchedulerActivity;
use Illuminate\Console\Events\CommandStarting;
use Throwable;

/**
 * Notes the start of the scheduler for `app:health` (#1452): a scheduler that starts again after a stop has some minutes for
 * its first run. It never throws: a cache that does not answer does not stop the scheduler. The listeners of the app are found
 * by their `handle...` methods.
 */
class RecordSchedulerStart
{
    final public function handleCommandStarting(CommandStarting $event): void
    {
        if ($event->command !== 'schedule:work') {
            return;
        }

        try {
            SchedulerActivity::record();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
