<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationKind;
use App\Support\MailText;
use App\Support\ModerationMessages;
use App\Support\ModerationStatement;

/**
 * The statement of a decision, to the author of the content (#1480, section 11.3 of the reports design): the sentences of
 * App\Support\ModerationStatement and the note of the team. The copy of the content stays in the account: removed content does
 * not travel by email. It never says who reported or who decided.
 */
final class ContentDecision extends ModerationMail
{
    public function kind(): KnowiiNotificationKind
    {
        return KnowiiNotificationKind::ModerationDecision;
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        return $this->markdown('emails.content-decision', [
            'statement' => ModerationStatement::of($this->case, $this->reader, withText: true),
            'note' => $this->case->note,
            'community' => $this->case->community->name,
            'url' => ModerationMessages::urlOfDecision($this->case),
        ])->subject(MailText::subject(ModerationMessages::ofDecision($this->case)));
    }
}
