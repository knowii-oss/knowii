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
#[Signature('storage:compare {--with-new : Compare what is younger than one day too, for an instance that was just restored}')]
#[Description('Compare the rows of the files with the files on the disks, and log what is different')]
class StorageCompareCommand extends Command
{
    public function handle(ComparesStorage $compares): int
    {
        $found = $compares->compare($this->option('with-new') === true);

        $this->table(['Difference', 'Count'], [
            ['Rows without a file', $found['missing_files']],
            ['Files without a row', $found['files_without_row']],
            ['Rows with another size', $found['other_sizes']],
        ]);
        foreach ($found['at_added_places'] ?? [] as $place => $lists) {
            foreach (['missing_files' => 'Rows without a file', 'files_without_row' => 'Files without a row'] as $kind => $words) {
                if (isset($lists[$kind])) {
                    $this->line("{$words} at the place \"{$place}\":");
                }
                foreach ($lists[$kind] ?? [] as $path) {
                    $this->line("  {$path}");
                }
            }
        }
        foreach ($found['only_read'] ?? [] as $place => $problem) {
            $this->warn("Files without a row at the place \"{$place}\" can be files of another instance, so they have no list. {$problem}");
        }
        foreach ($found['not_compared'] ?? [] as $place => $problem) {
            $this->error("Not compared: {$place}. {$problem}");
        }

        return ($found['not_compared'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
    }
}
