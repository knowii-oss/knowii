<?php

namespace App\Console\Commands;

use App\Contracts\Films\FinishesFilms;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Stores the films of the recordings that are done (#1939). The scheduler runs it each minute, also while the recordings are switched off: a
 * film that is made belongs to its event.
 */
#[Signature('films:finish')]
#[Description('Store the films of the recordings that are done')]
class FinishFilmsCommand extends Command
{
    public function handle(FinishesFilms $films): int
    {
        $stored = $films->finish();
        $this->line($stored === null ? 'Another run is at work.' : "Films stored: {$stored}");

        return self::SUCCESS;
    }
}
