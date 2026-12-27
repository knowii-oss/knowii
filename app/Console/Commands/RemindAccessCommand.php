<?php

namespace App\Console\Commands;

use App\Support\AccessReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The reminders before the end of an access (#1452, ADR 0088), every 5 minutes. A reminder goes once for each end, also when two
 * runs meet, and none goes for an end that passed. It prints one line.
 */
#[Signature('access:remind')]
#[Description('Remind the members whose access ends soon')]
class RemindAccessCommand extends Command
{
    public function handle(): int
    {
        $this->line('People reminded of the end of an access: '.AccessReminders::send());

        return self::SUCCESS;
    }
}
