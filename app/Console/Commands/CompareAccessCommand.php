<?php

namespace App\Console\Commands;

use App\Support\AccessDates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The nightly comparison of the access of the members with its reasons (#1452, ADR 0088). It repairs a difference and writes
 * an error in the log: there is none when everything works.
 */
#[Signature('access:compare')]
#[Description('Compare the access of the members with its reasons, and repair a difference')]
class CompareAccessCommand extends Command
{
    public function handle(): int
    {
        $result = AccessDates::compare();

        $this->line("Access repaired: people who came in: {$result['in']}, people who went out: {$result['out']}");

        return self::SUCCESS;
    }
}
