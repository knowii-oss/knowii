<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationKind;
use App\Models\Report;
use App\Support\ModerationMessages;
use App\Support\ModerationStatement;
use App\Support\ReportResultText;

/**
 * The result of a report, to its reporter (#1480, section 7.2 of the reports design): what they reported, the result and how
 * to contest. It never holds the title or the text of the item, its author, the rule, the note or who else reported.
 */
final class ReportHandled extends ModerationMail
{
    public function kind(): KnowiiNotificationKind
    {
        return KnowiiNotificationKind::ReportResult;
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $report = Report::query()->where('moderation_case_id', $this->case->id)->where('reporter_id', $this->reader->id)->latest('id')->firstOrFail();
        $community = $this->case->community->name;

        return $this->page(
            subject: "Your report in {$community} was handled",
            sentences: [
                'On '.ModerationStatement::dateFor($report->created_at ?? now(), $this->reader).', you reported '.$this->case->item_kind->withArticle()." in {$community}.",
                'Result: '.$this->case->resultForReporter()->label().'.',
                (string) ReportResultText::of($this->case),
            ],
            button: __('See your report'),
            url: ModerationMessages::urlOfReport($report),
            reason: __('You got this email because you sent a report. You cannot turn off this email: it tells you your rights.'),
        );
    }
}
