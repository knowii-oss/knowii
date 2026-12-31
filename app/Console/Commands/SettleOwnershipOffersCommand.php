<?php

namespace App\Console\Commands;

use App\Support\OwnershipOffers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The questions about a new owner whose time is over (#1910, ADR 0035), every 5 minutes: the owner is told one time, also when two runs
 * meet. It prints one line.
 */
#[Signature('ownership:settle')]
#[Description('Tell the owners whose question about a new owner ended without an answer')]
class SettleOwnershipOffersCommand extends Command
{
    public function handle(): int
    {
        $this->line('Questions about a new owner that ended without an answer: '.OwnershipOffers::tellAll());

        return self::SUCCESS;
    }
}
