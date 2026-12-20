<?php

namespace App\Contracts\Reports;

interface ClosesModerationCases
{
    /**
     * Closes as `gone` every open case whose item went before a decision (#1394, ADR 0081, decision 18 of the reports
     * design): the item was deleted, became a marker, or went with its space or its account. The copy is cleared. A case
     * that the operator holds stays open. A step of `retention:prune`. Returns the number of cases that it closes, or would
     * close in a dry run.
     */
    public function closeGone(bool $dryRun = false): int;

    /**
     * Closes as `not_decided` every open case that nobody may decide (its author became the owner of the community) or that
     * is older than Constants::MODERATION_CASE_MAX_OPEN_DAYS (decision 25 of the reports design). The copy is cleared. A
     * case that the operator holds stays open. A step of `retention:prune`. Returns the number of cases that it closes, or
     * would close in a dry run.
     */
    public function closeNotDecided(bool $dryRun = false): int;
}
