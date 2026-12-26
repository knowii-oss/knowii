<?php

namespace App\Mail;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\User;
use App\Support\NewReportMails;
use App\Support\NewReportMailWords;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailGate;
use App\Support\NotificationMailHistory;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;
use LogicException;
use Visus\Cuid2\Cuid2;

/**
 * The email about new reports, to a person who may decide on them (#1480, ADR 0081): the reasons and the place of each report,
 * and the page of its case. It never says who reported, who wrote the item, its title or its text.
 *
 * It is queued with the account only. The claim chooses the lines under the lock of the account, on fresh data (NewReportMails):
 * a line that the person saw, a closed case and a right that is gone leave it. It has no group: no stop link and no switch in
 * the settings. The pause, the quiet hours, the weekly budget and the stop of a community apply.
 */
class NewReports extends NotificationMail
{
    /**
     * What the claim chose: each line with its case. Never in the queued job
     *
     * @var ?non-empty-list<array{line: Notification, case: ModerationCase}>
     */
    private ?array $chosen = null;

    /**
     * What the last refusal() read, just before chooseContent(). Never in the queued job
     */
    private ?NotificationMailChoices $choices = null;

    public function __construct(public User $user) {}

    public function account(): User
    {
        return $this->user;
    }

    /**
     * @return list<never>
     */
    public function emailGroups(): array
    {
        return [];
    }

    public function community(): ?Community
    {
        $communities = $this->chosen === null ? new Collection : self::communities($this->chosen);

        return $communities->count() === 1 ? $communities->first() : null;
    }

    public function refusal(User $user): ?string
    {
        $now = CarbonImmutable::now();
        $this->choices = NotificationMailChoices::of($user);
        $history = NotificationMailHistory::of($user->id, $now, $this->deliveryCuid);

        return NotificationMailGate::refusalOfAccount($user, $this->choices, $this->emailGroups(), $history)
            ?? (NewReportMails::withinLimits($now, $history)->equalTo($now) ? null : NotificationMailGate::REPORT_LIMIT);
    }

    /**
     * Refused for its moment: the lines that wait get another one. Not when the queue did not wait for the moment of this email:
     * it would not wait for the next one, and the two would call each other without an end
     */
    public function skip(string $refusal): void
    {
        parent::skip($refusal);
        if (! $this->isBeforeItsMoment() && in_array($refusal, [...NotificationMailGate::MOMENTS, NotificationMailGate::REPORT_LIMIT], true)) {
            NewReportMails::queueAgain($this->user);
        }
    }

    protected function chooseContent(User $user, MailDelivery $delivery): ?string
    {
        $chosen = [];
        foreach (NewReportMails::waiting($user, $this->choices ?? throw new LogicException('The claim asks refusal() first: NotificationMail::send()'), $delivery) as $line) {
            if ($line->moderationCase !== null) {
                $chosen[] = ['line' => $line, 'case' => $line->moderationCase];
            }
        }
        if ($chosen === []) {
            return NotificationMailGate::NOTHING_WAITS;
        }

        if ($delivery->status !== KnowiiMailDeliveryStatus::Unsure) {
            $this->recordLines($delivery, $chosen);
        }
        $this->chosen = $chosen;

        return null;
    }

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address(config()->string('mail.from.address'), NewReportMailWords::sender(self::communities($this->chosen()))), subject: $this->title());
    }

    public function content(): Content
    {
        $chosen = $this->chosen();
        $shown = array_slice($chosen, 0, Constants::NOTIFICATION_MAIL_ITEMS_SHOWN);

        return new Content(view: 'emails.new-reports', text: 'emails.new-reports-text', with: $this->footerData() + [
            'title' => $this->title(),
            'reports' => array_map(fn (array $one): array => [
                'headline' => $headline = NewReportMailWords::headline($one['line'], $one['case']),
                'button' => NewReportMailWords::button($headline, $time = NewReportMailWords::time($one['line'], $this->user), count($chosen)),
                'place' => NewReportMailWords::place($one['case']->item_kind, $one['case']->community, $time, $this->user),
                'url' => route('moderation-cases.show', ['communitySlug' => $one['case']->community->slug, 'moderationCase' => $one['case']->cuid]),
            ], $shown),
            'button' => NewReportMailWords::BUTTON,
            'more' => self::more(array_slice($chosen, Constants::NOTIFICATION_MAIL_ITEMS_SHOWN)),
            'reason' => NewReportMailWords::reason(self::communities($chosen)),
        ]);
    }

    protected function stopNote(): string
    {
        return NewReportMailWords::STOP_NOTE;
    }

    private function title(): string
    {
        $chosen = $this->chosen();

        return NewReportMailWords::subject(array_map(static fn (array $one): string => NewReportMailWords::headline($one['line'], $one['case']), $chosen), self::communities($chosen));
    }

    /**
     * What the email does not show: a link to the queue of each community
     *
     * @param  list<array{line: Notification, case: ModerationCase}>  $left
     * @return list<array{label: string, url: string}>
     */
    private static function more(array $left): array
    {
        $links = [];
        foreach (self::communities($left) as $community) {
            $count = count(array_filter($left, static fn (array $one): bool => $one['case']->community_id === $community->id));
            $links[] = ['label' => NewReportMailWords::more($count, $community), 'url' => route('moderation-cases.index', ['communitySlug' => $community->slug])];
        }

        return $links;
    }

    /**
     * @param  list<array{line: Notification, case: ModerationCase}>  $chosen
     * @return Collection<int, Community>
     */
    private static function communities(array $chosen): Collection
    {
        return new Collection($chosen)->map(static fn (array $one): Community => $one['case']->community)->unique('id')->values();
    }

    /**
     * Which lines the email carries, before it goes: they wait for no other email, unless this one clearly does not go
     *
     * @param  non-empty-list<array{line: Notification, case: ModerationCase}>  $chosen
     */
    private function recordLines(MailDelivery $delivery, array $chosen): void
    {
        MailDeliveryItem::query()->where('mail_delivery_id', $delivery->id)->delete();
        $now = now();
        MailDeliveryItem::query()->insert(array_map(static fn (array $one): array => [
            'cuid' => (new Cuid2(24))->toString(), 'mail_delivery_id' => $delivery->id, 'notification_id' => $one['line']->id,
            'conversation_id' => null, 'through_item_id' => $one['case']->id, 'created_at' => $now, 'updated_at' => $now,
        ], $chosen));
    }

    /**
     * @return non-empty-list<array{line: Notification, case: ModerationCase}>
     */
    private function chosen(): array
    {
        return $this->chosen ?? throw new LogicException('The content of this email is known after its claim: NotificationMail::send()');
    }
}
