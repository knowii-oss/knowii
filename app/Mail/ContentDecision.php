<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationKind;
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
        $statement = ModerationStatement::of($this->case, $this->reader, withText: true);
        $note = $this->case->note;

        return $this->page(
            subject: ModerationMessages::ofDecision($this->case),
            sentences: array_values(array_filter([
                $statement['decision'],
                $statement['about'],
                $statement['rule'],
                $note === null ? null : 'Note of the team: '.$note,
                $statement['origin'],
                $statement['effect'],
                $statement['contest'],
            ], static fn (?string $sentence): bool => $sentence !== null)),
            button: __('See the decision'),
            url: ModerationMessages::urlOfDecision($this->case),
            reason: __('You got this email because the team of :community decided about your content or your membership. You cannot turn off this email: it tells you your rights.', ['community' => $this->case->community->name]),
        );
    }
}
