<?php

namespace App\Contracts\Files;

interface SettlesFiles
{
    /**
     * The scheduler starts the next run after a minute
     */
    public const int SECONDS = 40;

    /**
     * Goes on with the files that have to go (#1943, ADR 0100): the ones that a delete could not take, because their place was away or
     * because its process stopped, and the second look at the ones that are gone. A place that is closed, or that belongs to another
     * instance, is left alone. Before them, the web pages that no community shares any more. Two runs at the same moment do no harm.
     *
     * @return array{gone: int, waiting: int, pages: int} The files that went now, the ones that can still be there, and the pages that
     *                                                    went
     */
    public function settle(int $seconds = self::SECONDS): array;
}
