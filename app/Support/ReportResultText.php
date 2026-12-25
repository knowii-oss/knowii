<?php

namespace App\Support;

use App\Enums\KnowiiReportResult;
use App\Models\ModerationCase;

/**
 * What a reporter reads below the result of their report (#1480, ADR 0081): who decided, or why nobody did, and how to
 * contest. It is the one source of these sentences, for the page "Your reports", the API and the email. The words of the
 * result itself are KnowiiReportResult::label().
 *
 * It says nothing about the item, its author, the rule, the note, who decided or who else reported.
 */
final class ReportResultText
{
    /**
     * Null while the case is open: there is no result to explain
     */
    public static function of(ModerationCase $case): ?string
    {
        $what = match ($case->resultForReporter()) {
            KnowiiReportResult::Open, KnowiiReportResult::Withdrawn => null,
            KnowiiReportResult::Gone => 'The '.$case->item_kind->label().' went before the team decided.',
            KnowiiReportResult::NotDecided => 'The team did not decide.',
            KnowiiReportResult::Removed, KnowiiReportResult::Kept, KnowiiReportResult::RemovedFromCommunity, KnowiiReportResult::KeptMemberRemoved => ModerationStatement::DECIDED_BY_A_PERSON,
        };

        return $what === null ? null : $what.' '.ModerationStatement::howToContest();
    }
}
