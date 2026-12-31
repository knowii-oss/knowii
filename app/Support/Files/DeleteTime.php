<?php

namespace App\Support\Files;

use Closure;
use Illuminate\Container\Attributes\Scoped;

/**
 * How long one request, or one job, works on the files of its deletes (#1943): one time for all of them, because the delete of an account
 * deletes communities, and a community deletes the pages that it alone shared. `storage:settle` goes on with the rest.
 */
#[Scoped]
final class DeleteTime
{
    /**
     * In billionths of a second
     */
    private int $left = 5_000_000_000;

    private ?int $end = null;

    /**
     * @param  Closure(int): void  $work  It gets the moment when it has to stop (as LooseFiles::in)
     */
    public function run(Closure $work): void
    {
        if ($this->end !== null) {
            // The files of a page go in the time of the pages
            $work($this->end);

            return;
        }
        $start = (int) hrtime(true);
        $this->end = $start + $this->left;
        try {
            $work($this->end);
        } finally {
            $this->end = null;
            $this->left = max(0, $this->left - ((int) hrtime(true) - $start));
        }
    }
}
