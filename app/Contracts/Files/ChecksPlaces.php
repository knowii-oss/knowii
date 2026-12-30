<?php

namespace App\Contracts\Files;

interface ChecksPlaces
{
    /**
     * How many of the files that the rows name at this place are in its folder, whatever its mark says. The question of `--take`
     *
     * @return array{there: int, named: int, whose: string} `whose`: a sentence when the mark names another instance, or nothing
     */
    public function filesThere(string $place): array;

    /**
     * Try everything that the application does at an added place, and open it when all of it works (#1943, ADR 0100). The first check
     * writes the mark into the folder and into the database.
     *
     * A place that does not pass keeps its state: a first check leaves no mark, and a later one stores the problem for `app:health`.
     *
     * @param  bool  $take  Take a folder whose mark is not the one of the database, or which has none: the files are ours
     * @return array{problem: ?string, isFirst: bool, seconds: float} The problem in words for the operator, or null: the place is open. The seconds that the large file of the trial took
     */
    public function check(string $place, bool $take = false): array;
}
