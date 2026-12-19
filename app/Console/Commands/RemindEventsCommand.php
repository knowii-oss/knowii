<?php

namespace App\Console\Commands;

use App\Contracts\Events\RemindsEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The reminders of the events (#1482, ADR 0080), every minute: the members who said Yes get a line 24 hours and 1 hour
 * before the start. Each reminder of an event goes once. It prints one line: how many reminders were queued and how many
 * were skipped because their time had passed.
 */
#[Signature('events:remind')]
#[Description('Queue the reminders of the events that start in 24 hours or in 1 hour, for the members who said Yes')]
class RemindEventsCommand extends Command
{
    public function handle(RemindsEvents $reminders): int
    {
        $result = $reminders->remind();

        $this->line("Event reminders queued: {$result['queued']}, skipped: {$result['skipped']}");

        return self::SUCCESS;
    }
}
