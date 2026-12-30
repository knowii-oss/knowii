<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\Community;
use App\Models\MemberAlert;
use App\Models\User;
use App\Support\MailText;
use App\Support\MemberAlertMessages;
use App\Support\MemberAlerts;
use App\Support\NewReportMailWords;
use App\Support\NotificationMailGate;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/**
 * A community is nearly full or full (#1910, ADR 0090): to its owner and its admins, with the page "Plan". The subject is the first
 * sentence of the line in the application.
 *
 * It has a group of its own: a switch in the settings, a stop link and the one-click stop. The claim reads the message again: a line that
 * the person saw, a plan with another number, a role that is gone and a community that has places again send nothing.
 */
class MemberPlaces extends NotificationMail
{
    public function __construct(public User $user, public MemberAlert $alert) {}

    public function account(): User
    {
        return $this->user;
    }

    /**
     * @return non-empty-list<KnowiiNotificationEmailGroup>
     */
    public function emailGroups(): array
    {
        return [KnowiiNotificationEmailGroup::MemberPlaces];
    }

    public function community(): Community
    {
        return $this->alert->community;
    }

    public function refusal(User $user): ?string
    {
        return parent::refusal($user) ?? (MemberAlerts::waits($user, $this->alert) ? null : NotificationMailGate::NOTHING_WAITS);
    }

    /**
     * Refused for its moment: the message gets another one. Not when the queue did not wait for the moment of this email: it would not wait
     * for the next one, and the two would call each other without an end
     */
    public function skip(string $refusal): void
    {
        parent::skip($refusal);
        if (! $this->isBeforeItsMoment() && in_array($refusal, NotificationMailGate::MOMENTS, true)) {
            MemberAlerts::mailAgain($this->user, $this->alert);
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address(config()->string('mail.from.address'), NewReportMailWords::sender(new Collection([$this->community()]))), subject: $this->title());
    }

    public function content(): Content
    {
        return new Content(view: 'emails.member-places', text: 'emails.member-places-text', with: $this->footerData() + [
            'title' => $this->title(),
            'whatChanges' => MemberAlertMessages::whatChanges($this->alert),
            'button' => MemberAlertMessages::SEE_THE_PLANS,
            'url' => route('communities.plan', ['communitySlug' => $this->community()->slug]),
            'reason' => 'You got this email because you are the owner or an admin of '.MailText::subject($this->community()->name).'. You get it one time for this number of places.',
        ]);
    }

    private function title(): string
    {
        return MemberAlertMessages::title($this->alert, MailText::subject($this->community()->name));
    }
}
