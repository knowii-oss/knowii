<?php

namespace App\Console\Commands;

use App\Contracts\Files\ChangesFileAddresses;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Gives the stored texts the addresses of the instance for their images (#1945, ADR 0098). The migration does it. Run the command
 * when a worker of the version of before wrote a text after it, and with --back before a return to that version.
 */
#[Signature('files:addresses {--dry-run : Count the rows, without writing anything} {--back : Give the texts the addresses of before again}')]
#[Description('Give the stored texts the addresses of the instance for their images')]
class FileAddressesCommand extends Command
{
    public function handle(ChangesFileAddresses $addresses): int
    {
        $dryRun = (bool) $this->option('dry-run');
        try {
            $counts = $addresses->change((bool) $this->option('back'), $dryRun);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        foreach ($counts as $table => $count) {
            $rows[] = [$table, $count['changed'], $count['left']];
        }
        $this->table(['Texts', 'Changed', $dryRun ? 'To do' : 'Left'], $rows);

        $left = array_sum(array_column($counts, 'left'));
        if ($left > 0 && ! $dryRun) {
            $this->error("{$left} rows came during the run. Run the command again.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
