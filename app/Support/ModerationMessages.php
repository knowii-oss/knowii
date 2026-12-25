<?php

namespace App\Support;

use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportReason;
use App\Enums\KnowiiReportResult;
use App\Http\Controllers\Inertia\UserReportsPageController;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Report;

/**
 * The words of a line about a report or a decision on a report (#1480, ADR 0081), the one source of these words: the bell, the list, the
 * "Catch up" card, the API and the subject of the email to the author read them here.
 *
 * The line of the author says what was removed, without its title. The line of a reporter says the result, without the title,
 * the author or the rule. The line of the team about a new report says the reasons and the place, without the title or the
 * author, and never who reported. No line names a person.
 */
final class ModerationMessages
{
    /**
     * The words of the line, or null for a line of another kind
     */
    public static function ofLine(Notification $notification): ?string
    {
        $case = $notification->moderationCase;

        return match (true) {
            $case === null => null,
            $notification->kind === KnowiiNotificationKind::ModerationDecision => self::ofDecision($case),
            $notification->kind === KnowiiNotificationKind::ReportResult => self::ofResult($case),
            $notification->kind === KnowiiNotificationKind::ReportNew => self::ofNewReport($case, $notification->reportReasons),
            default => null,
        };
    }

    /**
     * For the author: what the decision removed
     */
    public static function ofDecision(ModerationCase $case): string
    {
        $community = $case->community->name;
        if ($case->content_action?->removes() !== true) {
            return "You were removed from {$community}";
        }

        return 'Your '.$case->item_kind->label()." in {$community} was removed".($case->member_removed ? ', and you were removed from the community' : '');
    }

    /**
     * For a reporter: the result
     */
    public static function ofResult(ModerationCase $case): string
    {
        return 'Your report on '.$case->item_kind->withArticle().' in '.$case->community->name.' was handled: '.self::resultInASentence($case->resultForReporter());
    }

    /**
     * For a person who may decide: "Report: Spam, Harassment or hate in Open discussion". An item whose space is gone gives the
     * name of the community
     *
     * @param  list<KnowiiReportReason>  $reasons  the ones of ModerationNotices::reportReasons()
     */
    public static function ofNewReport(ModerationCase $case, array $reasons): string
    {
        $place = match ($case->item_kind) {
            KnowiiReportItemKind::DirectMessage => 'in a direct message',
            KnowiiReportItemKind::Profile => 'on a profile',
            default => 'in '.($case->space->name ?? $case->community->name),
        };

        return ($reasons === [] ? 'New report' : 'Report: '.implode(', ', array_map(static fn (KnowiiReportReason $reason): string => $reason->label(), $reasons))).' '.$place;
    }

    /**
     * The decision on the page "Your reports". The query is in alphabetical order, so that the router keeps the fragment
     */
    public static function urlOfDecision(ModerationCase $case): string
    {
        return route('user-reports.index', [UserReportsPageController::DECISION_QUERY_PARAM => $case->cuid, UserReportsPageController::VIEW_QUERY_PARAM => 'decisions']).'#decision-'.$case->cuid;
    }

    /**
     * The report on the page "Your reports"
     */
    public static function urlOfReport(Report $report): string
    {
        return route('user-reports.index', [UserReportsPageController::REPORT_QUERY_PARAM => $report->cuid]).'#report-'.$report->cuid;
    }

    /**
     * The words of the result after a colon: "no longer there"
     */
    private static function resultInASentence(KnowiiReportResult $result): string
    {
        return lcfirst($result->label());
    }
}
