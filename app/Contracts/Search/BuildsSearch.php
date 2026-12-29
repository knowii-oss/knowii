<?php

namespace App\Contracts\Search;

interface BuildsSearch
{
    /**
     * Writes the words of the search that are missing or that older rules made (#123, ADR 0099): the names of the accounts, then the
     * posts, the lessons and pages, and the comments, each from the newest one back. It also takes away the words of a text that is gone.
     * Each part is a small transaction, so a run can stop at any moment, and the next one goes on with what is still missing. An
     * account or a text that a person is changing is left out: its own write makes its words, or the next run does.
     *
     * `accounts` and `texts`: how many got their words in this run. `removed`: how many texts lost theirs. `isComplete`: nothing was
     * left out, so the searches read the words from now on (SearchBuilds). Null: another run is at work.
     *
     * @return array{accounts: int, texts: int, removed: int, isComplete: bool}|null
     */
    public function build(): ?array;
}
