<?php

namespace App\Console\Commands;

use App\Support\AccessDates;
use App\Support\SchedulerActivity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The starts and the ends of the access of the members (#1452, ADR 0088), every minute. A run that comes late, or twice, gives
 * the same result. It prints one line. The end of a run is also the sign of the scheduler for `app:health`.
 */
#[Signature('access:settle')]
#[Description('End the access whose end passed, and open the access whose start came')]
class SettleAccessCommand extends Command
{
    public function handle(): int
    {
        $result = AccessDates::settle();
        SchedulerActivity::record();

        $this->line("Access ended: {$result['ended']} (people who went out: {$result['out']}), started: {$result['started']} (people who came in: {$result['in']})");

        return self::SUCCESS;
    }
}
