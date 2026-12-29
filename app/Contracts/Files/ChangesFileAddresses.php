<?php

namespace App\Contracts\Files;

use RuntimeException;

interface ChangesFileAddresses
{
    /**
     * Gives the stored texts and their HTML the addresses of the instance (`/files/...`) in place of the ones of before
     * (`/storage/...`), or the other way with $back. In parts, with no event and no new date of a change. Safe to run again: after
     * a stop, the next run does what is left.
     *
     * With $dryRun nothing is written.
     *
     * @return array<string, array{changed: int, left: int}> For each table: the rows that were written, and the rows that still have an address to change
     *
     * @throws RuntimeException When $back, and a row names a disk that the addresses of before cannot show
     */
    public function change(bool $back = false, bool $dryRun = false): array;
}
