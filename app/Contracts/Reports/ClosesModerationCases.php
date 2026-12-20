<?php

namespace App\Contracts\Reports;

interface ClosesModerationCases
{
    /**
     * Closes as `gone` every open case whose item went before a decision (#1394, ADR 0081, decision 18 of the reports
     * design): the item was deleted, became a marker, or went with its space or its account. The copy is cleared. A step
     * of `retention:prune`. Returns the number of cases that it closes, or would close in a dry run.
     */
    public function closeGone(bool $dryRun = false): int;
}
