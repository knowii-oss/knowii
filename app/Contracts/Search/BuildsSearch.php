<?php

namespace App\Contracts\Search;

interface BuildsSearch
{
    /**
     * Writes the words of the search that are missing or that older rules made (#123, ADR 0099): the names of the accounts, from the
     * newest account back. Each part is a small transaction, so a run can stop at any moment, and the next one goes on with what is
     * still missing. An account that a person is changing is left out: its own write makes its words, or the next run does.
     *
     * `written`: the accounts of this run. `isComplete`: every account has its words, and the lists of members read them from now
     * on. Null: another run is at work.
     *
     * @return array{written: int, isComplete: bool}|null
     */
    public function build(): ?array;
}
