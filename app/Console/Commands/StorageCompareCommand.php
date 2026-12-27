<?php

namespace App\Console\Commands;

use App\Contracts\Uploads\ComparesStorage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Compares the storage of the communities with the files on the disks (#1909, ADR 0089). It runs each night, and it changes
 * nothing.
 */
#[Signature('storage:compare')]
#[Description('Compare the rows of the files with the files on the disks, and log what is different')]
class StorageCompareCommand extends Command
{
    public function handle(ComparesStorage $compares): int
    {
        $counts = $compares->compare();

        $this->table(['Difference', 'Count'], [
            ['Rows without a file', $counts['missing_files']],
            ['Files without a row', $counts['files_without_row']],
            ['Rows with another size', $counts['other_sizes']],
        ]);

        return self::SUCCESS;
    }
}
