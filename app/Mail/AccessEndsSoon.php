<?php

namespace App\Mail;

use App\Enums\KnowiiMailDeliveryStatus;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\Notification;
use App\Models\User;
use App\Support\AccessEndMails;
use App\Support\AccessEndMailWords;
use App\Support\ItemAddress;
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
 * The email before the end of an access (#1452, ADR 0088, design 4.4): the group, the end, what stays and whom to ask.
 *
 * It is queued with the account only. The claim chooses the lines under the lock of the account, on fresh data (AccessEndMails):
 * an end that moved or passed, a line that the person saw and an access that goes on leave it. It has no group: no stop link and
 * no switch in the settings. The pause, the quiet hours, the weekly budget and the stop of a community apply.
 */
class AccessEndsSoon extends NotificationMail
{
    /**
     * What the claim chose: each line with its reason. Never in the queued job
     *
     * @var ?non-empty-list<array{line: Notification, grant: AccessGroupGrant}>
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
        $this->choices = NotificationMailChoices::of($user);

        return NotificationMailGate::refusalOfAccount($user, $this->choices, $this->emailGroups(), NotificationMailHistory::of($user->id, CarbonImmutable::now(), $this->deliveryCuid));
    }

    /**
     * Refused for its moment: the lines that wait get another one. Not when the queue did not wait for the moment of this email:
     * it would not wait for the next one, and the two would call each other without an end
     */
    public function skip(string $refusal): void
    {
        parent::skip($refusal);
        if (! $this->isBeforeItsMoment() && in_array($refusal, NotificationMailGate::MOMENTS, true)) {
            AccessEndMails::queueAgain($this->user);
        }
    }

    protected function chooseContent(User $user, MailDelivery $delivery): ?string
    {
        $chosen = [];
        foreach (AccessEndMails::waiting($user, $this->choices ?? throw new LogicException('The claim asks refusal() first: NotificationMail::send()'), $delivery) as $line) {
            if ($line->accessGroupGrant !== null) {
                $chosen[] = ['line' => $line, 'grant' => $line->accessGroupGrant];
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
        return new Envelope(from: new Address(config()->string('mail.from.address'), AccessEndMailWords::sender(self::communities($this->chosen()))), subject: $this->title());
    }

    public function content(): Content
    {
        $chosen = $this->chosen();

        return new Content(view: 'emails.access-ends-soon', text: 'emails.access-ends-soon-text', with: $this->footerData() + [
            'title' => $this->title(),
            'groups' => array_map(fn (array $one): array => [
                'headline' => AccessEndMailWords::headline($one['grant'], $this->user),
                'details' => AccessEndMailWords::details($one['grant'], $this->user),
            ], $chosen),
            'communities' => array_values(self::communities($chosen)->map(static fn (Community $community): array => [
                'ask' => AccessEndMailWords::ask($community),
                'button' => AccessEndMailWords::button($community, self::communities($chosen)->count()),
                'url' => ItemAddress::ofOwnAccess($community),
            ])->all()),
            'reason' => AccessEndMailWords::reason(self::communities($chosen)),
        ]);
    }

    protected function stopNote(): string
    {
        return AccessEndMailWords::STOP_NOTE;
    }

    private function title(): string
    {
        return AccessEndMailWords::subject(array_map(fn (array $one): string => AccessEndMailWords::headline($one['grant'], $this->user), $this->chosen()));
    }

    /**
     * @param  list<array{line: Notification, grant: AccessGroupGrant}>  $chosen
     * @return Collection<int, Community>
     */
    private static function communities(array $chosen): Collection
    {
        return new Collection($chosen)->map(static fn (array $one): Community => $one['line']->community)->unique('id')->values();
    }

    /**
     * Which lines the email carries, before it goes: they wait for no other email, unless this one clearly does not go
     *
     * @param  non-empty-list<array{line: Notification, grant: AccessGroupGrant}>  $chosen
     */
    private function recordLines(MailDelivery $delivery, array $chosen): void
    {
        MailDeliveryItem::query()->where('mail_delivery_id', $delivery->id)->delete();
        $now = now();
        MailDeliveryItem::query()->insert(array_map(static fn (array $one): array => [
            'cuid' => (new Cuid2(24))->toString(), 'mail_delivery_id' => $delivery->id, 'notification_id' => $one['line']->id,
            'conversation_id' => null, 'through_item_id' => $one['grant']->id, 'created_at' => $now, 'updated_at' => $now,
        ], $chosen));
    }

    /**
     * @return non-empty-list<array{line: Notification, grant: AccessGroupGrant}>
     */
    private function chosen(): array
    {
        return $this->chosen ?? throw new LogicException('The content of this email is known after its claim: NotificationMail::send()');
    }
}
