<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationKind;
use App\Models\Report;
use App\Support\MailText;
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

        return $this->markdown('emails.report-handled', [
            'reported' => 'On '.ModerationStatement::dateFor($report->created_at ?? now(), $this->reader).', you reported '.$this->case->item_kind->withArticle()." in {$community}.",
            'result' => 'Result: '.$this->case->resultForReporter()->label().'.',
            'resultText' => (string) ReportResultText::of($this->case),
            'url' => ModerationMessages::urlOfReport($report),
        ])->subject(MailText::subject("Your report in {$community} was handled"));
    }
}
