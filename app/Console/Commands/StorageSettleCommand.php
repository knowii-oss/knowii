<?php

namespace App\Console\Commands;

use App\Contracts\Files\SettlesFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The end of each delete, every minute (#1943, ADR 0100). It prints one line, with numbers only.
 */
#[Signature('storage:settle')]
#[Description('Delete the files of deleted content that their place could not delete yet')]
class StorageSettleCommand extends Command
{
    public function handle(SettlesFiles $settles): int
    {
        $result = $settles->settle();

        $this->line("Deleted: {$result['gone']} files or folders, and {$result['pages']} web pages that no community shares. Still to go: {$result['waiting']}.");

        return self::SUCCESS;
    }
}
