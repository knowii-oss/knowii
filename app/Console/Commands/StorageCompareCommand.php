<?php

namespace App\Console\Commands;

use App\Contracts\Uploads\ComparesStorage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Compares the storage of the communities with the files on the disks (#1909, ADR 0089). It runs each night, and it changes
 * nothing. Exit code 1: a place is closed, so nobody knows whether its files are there (#1943).
 */
#[Signature('storage:compare')]
#[Description('Compare the rows of the files with the files on the disks, and log what is different')]
class StorageCompareCommand extends Command
{
    public function handle(ComparesStorage $compares): int
    {
        $found = $compares->compare();

        $this->table(['Difference', 'Count'], [
            ['Rows without a file', $found['missing_files']],
            ['Files without a row', $found['files_without_row']],
            ['Rows with another size', $found['other_sizes']],
        ]);
        foreach ($found['at_added_places'] ?? [] as $place => $paths) {
            $this->line("Files without a row at the place \"{$place}\":");
            foreach ($paths as $path) {
                $this->line("  {$path}");
            }
        }
        foreach ($found['not_compared'] ?? [] as $place => $problem) {
            $this->error("Not compared: {$place}. {$problem}");
        }

        return ($found['not_compared'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
    }
}
