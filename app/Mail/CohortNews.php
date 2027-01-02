<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\Notification;
use App\Models\User;
use App\Support\CohortMessages;
use App\Support\ItemAddress;
use App\Support\MailText;
use App\Support\NewReportMailWords;
use App\Support\NotificationMailGate;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;
use LogicException;

/**
 * A line about a cohort, by email (#2064, ADR 0108): a place that is kept for the person, or a host who came after their entry. The subject is
 * the line in the application.
 *
 * It has a group of its own: a switch in the settings, a stop link and the one-click stop. The claim reads the line again: one that the
 * person saw, that is gone or that is not true any more sends nothing.
 */
class CohortNews extends NotificationMail
{
    public function __construct(public User $user, public Notification $line) {}

    public function account(): User
    {
        return $this->user;
    }

    /**
     * @return non-empty-list<KnowiiNotificationEmailGroup>
     */
    public function emailGroups(): array
    {
        return [KnowiiNotificationEmailGroup::Cohorts];
    }

    public function community(): Community
    {
        return $this->line->community;
    }

    public function refusal(User $user): ?string
    {
        return parent::refusal($user) ?? (CohortMessages::waits($this->line) ? null : NotificationMailGate::NOTHING_WAITS);
    }

    /**
     * Refused for its moment: the line gets another one. Not when the queue did not wait for the moment of this email: it would not wait for
     * the next one, and the two would call each other without an end
     */
    public function skip(string $refusal): void
    {
        parent::skip($refusal);
        if (! $this->isBeforeItsMoment() && in_array($refusal, NotificationMailGate::MOMENTS, true)) {
            CohortMessages::mail($this->line);
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address(config()->string('mail.from.address'), NewReportMailWords::sender(new Collection([$this->community()]))), subject: $this->title());
    }

    public function content(): Content
    {
        $cohort = $this->cohort();
        $isPlace = $this->line->kind === KnowiiNotificationKind::CohortPlace;
        $program = MailText::subject($cohort->program->title);

        return new Content(view: 'emails.cohort-news', text: 'emails.cohort-news-text', with: $this->footerData() + [
            'title' => $this->title(),
            'what' => $isPlace
                ? 'It is a group that does the program "'.$program.'" together, from '.$cohort->starts_on->format('j F Y').' to '.$cohort->ends_on->format('j F Y').'. Read who sees what you do, then enter or say "No, thank you".'
                : 'You can read who sees what you do on the page of the cohort, and leave it there at any time.',
            'button' => 'Open the cohort',
            'url' => ItemAddress::ofCohort($cohort),
            'reason' => 'You got this email because '.($isPlace ? 'a place is kept for you in' : 'you are in').' a cohort of '.MailText::subject($this->community()->name).'.',
        ]);
    }

    private function title(): string
    {
        return MailText::subject(CohortMessages::ofLine($this->line) ?? '');
    }

    private function cohort(): Cohort
    {
        return $this->line->cohort ?? throw new LogicException('The claim asks refusal() first: NotificationMail::send()');
    }
}
