<?php

namespace App\Mail;

use App\Constants;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\Notification;
use App\Models\User;
use App\Support\ItemAddress;
use App\Support\MailText;
use App\Support\NotificationAccess;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailContent;
use App\Support\NotificationMailGate;
use App\Support\NotificationMailHistory;
use App\Support\NotificationMailItem;
use App\Support\NotificationMailItems;
use App\Support\NotificationMailMessage;
use App\Support\NotificationMailWaits;
use App\Support\NotificationMailWords;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\DB;
use LogicException;
use Visus\Cuid2\Cuid2;

/**
 * The email about what needs the member and what the member did not see (#1393, ADR 0084, design 5.6 and 6.2): the replies, the
 * mentions and the direct messages of all the communities together.
 *
 * It is queued with the account only: no item, no text. The claim chooses the items under the lock of the account, on fresh
 * data, and writes which ones the email carries. The email is then built from these items with no second read. So its groups,
 * its community and its stop link are known at the claim, not before.
 */
class NeedsYou extends NotificationMail
{
    /**
     * The groups that this email can hold
     *
     * @var non-empty-list<KnowiiNotificationEmailGroup>
     */
    public const array GROUPS = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];

    /**
     * What the claim chose. Never in the queued job
     */
    private ?NotificationMailContent $chosen = null;

    /**
     * What the last refusal() read. The claim calls it under the lock of the account, just before chooseContent(). Never in the
     * queued job
     *
     * @var array{NotificationMailChoices, NotificationMailHistory}|null
     */
    private ?array $read = null;

    public function __construct(public User $user) {}

    public function account(): User
    {
        return $this->user;
    }

    /**
     * The groups of the items; before the claim, every group that the email can hold
     *
     * @return non-empty-list<KnowiiNotificationEmailGroup>
     */
    public function emailGroups(): array
    {
        $groups = $this->chosen?->groups() ?? [];

        return $groups === [] ? self::GROUPS : $groups;
    }

    public function community(): ?Community
    {
        return $this->chosen?->community();
    }

    /**
     * The part of the account, then the groups: the email leaves out the items of a group that is off, so it is refused only
     * when every group is off
     */
    public function refusal(User $user): ?string
    {
        $this->read = [$choices, $history] = [NotificationMailChoices::of($user), NotificationMailHistory::of($user->id, CarbonImmutable::now(), $this->deliveryCuid)];

        return NotificationMailGate::refusalOfAccount($user, $choices, self::GROUPS, $history)
            ?? NotificationMailGate::refusalOfEveryGroup($choices, self::GROUPS);
    }

    protected function chooseContent(User $user, MailDelivery $delivery): ?string
    {
        $now = CarbonImmutable::now();
        [$choices, $history] = $this->read ?? throw new LogicException('The claim asks refusal() first: NotificationMail::send()');
        // Read before the choice and written after it, without a lock in between: the record of the items locks their
        // conversations, and the row that waits always comes after a conversation (ADR 0084, point 36)
        $state = NotificationMailWaits::stateOf($user);
        $isRepeat = $delivery->status === KnowiiMailDeliveryStatus::Unsure;

        $content = NotificationMailItems::choose($user, $choices, $now, $delivery->id, $isRepeat);
        if ($content->unviewable !== []) {
            DB::afterCommit(static fn (): int => NotificationAccess::prune(Notification::query()->whereIn('id', $content->unviewable)));
        }
        if ($content->isEmpty()) {
            return NotificationMailGate::NOTHING_WAITS;
        }

        // The item that made the planner queue the email can be seen since then: the ones that are left have their own moment
        $moment = $isRepeat ? $now : $history->nextMoment($content->items[0]->item->created_at->toImmutable(), $now, $choices);
        if ($moment === null || $moment->greaterThan($now)) {
            // The moment itself, never a wake-up: the planner can see an older item that this email may not hold
            if ($moment !== null) {
                NotificationMailWaits::moveFrom($user, $state, $moment);
            }

            return NotificationMailGate::NOT_YET;
        }

        if (! $isRepeat) {
            $this->recordItems($delivery, $content);
        }
        // What comes after this email waits for the next moment
        $next = $history->withRhythmMail($now)->nextMoment($now, $now, $choices);
        if ($next !== null) {
            NotificationMailWaits::moveFrom($user, $state, $next);
        }
        $this->chosen = $content;

        return null;
    }

    /**
     * {@inheritDoc}
     *
     * An email that is refused for its moment only: the planner computes the next one
     */
    public function skip(string $refusal): void
    {
        parent::skip($refusal);
        if (in_array($refusal, NotificationMailGate::MOMENTS, true)) {
            NotificationMailWaits::wake($this->user);
        }
    }

    public function envelope(): Envelope
    {
        $chosen = $this->chosen();

        return new Envelope(from: new Address(config()->string('mail.from.address'), NotificationMailWords::sender($chosen)), subject: NotificationMailWords::subject($chosen));
    }

    public function content(): Content
    {
        $chosen = $this->chosen();
        $shown = array_slice($chosen->items, 0, Constants::NOTIFICATION_MAIL_ITEMS_SHOWN);
        $threads = [];
        foreach ($shown as $item) {
            $threads[$item->thread][] = $item;
        }
        $communities = count($chosen->communities());

        return new Content(view: 'emails.needs-you', text: 'emails.needs-you-text', with: $this->footerData() + [
            'title' => NotificationMailWords::subject($chosen),
            'threads' => array_values(array_map(static fn (array $items): array => self::thread($items, $communities > 1), $threads)),
            'more' => self::more(array_slice($chosen->items, Constants::NOTIFICATION_MAIL_ITEMS_SHOWN)),
        ]);
    }

    /**
     * What the views show of one thread: one title, one place, its items, then why the member got them
     *
     * @param  non-empty-list<NotificationMailItem|NotificationMailMessage>  $items
     * @return array{title: ?string, place: string, items: list<array{headline: string, quote: ?string, quoteLabel: string, text: list<string>, button: string, url: string}>, answer: ?string, reasons: list<string>}
     */
    private static function thread(array $items, bool $withCommunity): array
    {
        $rows = [];
        $quoted = null;
        foreach ($items as $item) {
            $isMessage = $item instanceof NotificationMailMessage;
            $quote = $isMessage ? null : NotificationMailWords::quote($item);
            $rows[] = [
                'headline' => NotificationMailWords::headline($item),
                // Three replies to one post: the start of the post is there once
                'quote' => $quote === $quoted ? null : $quote,
                'quoteLabel' => $isMessage ? '' : NotificationMailWords::quoteLabel($item),
                'text' => NotificationMailWords::text($item),
                'button' => NotificationMailWords::button($item),
                'url' => $isMessage
                    ? ItemAddress::ofDirectMessage($item->item, $item->community, $item->conversation)
                    : ItemAddress::forMail($item->item, $item->community, $item->space, $item->page),
            ];
            $quoted = $quote;
        }

        $title = $items[0] instanceof NotificationMailMessage ? null : $items[0]->title;

        return [
            'title' => $title === null ? null : MailText::subject($title),
            'place' => NotificationMailWords::place($items[0], $withCommunity),
            'items' => $rows,
            'answer' => NotificationMailWords::answer($items[0]),
            'reasons' => array_values(array_unique(array_map(NotificationMailWords::reason(...), $items))),
        ];
    }

    /**
     * What the email does not show, with the page that shows it: the replies and the mentions are in the notifications, the
     * messages in the "Messages" of their community
     *
     * @param  list<NotificationMailItem|NotificationMailMessage>  $left
     * @return list<array{label: string, url: string}>
     */
    private static function more(array $left): array
    {
        $messages = [];
        foreach ($left as $item) {
            if ($item instanceof NotificationMailMessage) {
                $messages[$item->community->id][] = $item;
            }
        }
        $lines = count($left) - array_sum(array_map(count(...), $messages));
        $more = $lines === 0 ? [] : [['label' => NotificationMailWords::more($lines), 'url' => route('notifications.index')]];
        foreach ($messages as $ofCommunity) {
            $community = $ofCommunity[0]->community;
            $more[] = ['label' => NotificationMailWords::moreMessages(count($ofCommunity), $community), 'url' => route('messages.index', ['communitySlug' => $community->slug])];
        }

        return $more;
    }

    /**
     * Which items the email carries, before it goes: they wait for no other email, unless this one clearly does not go
     */
    private function recordItems(MailDelivery $delivery, NotificationMailContent $content): void
    {
        if ($delivery->status === KnowiiMailDeliveryStatus::Failed) {
            MailDeliveryItem::query()->where('mail_delivery_id', $delivery->id)->delete();
        }
        $now = now();
        $row = static fn (?int $notificationId, ?int $conversationId, int $through): array => [
            'cuid' => (new Cuid2(24))->toString(), 'mail_delivery_id' => $delivery->id, 'notification_id' => $notificationId,
            'conversation_id' => $conversationId, 'through_item_id' => $through, 'created_at' => $now, 'updated_at' => $now,
        ];
        // In the order of the ids, as a leave takes the conversations: the insert locks them one after the other
        $conversations = $content->carriedMessages;
        ksort($conversations);
        $rows = [];
        foreach ($content->carried as $notificationId => $through) {
            $rows[] = $row($notificationId, null, $through);
        }
        foreach ($conversations as $conversationId => $through) {
            $rows[] = $row(null, $conversationId, $through);
        }
        MailDeliveryItem::query()->insert($rows);
    }

    private function chosen(): NotificationMailContent
    {
        return $this->chosen ?? throw new LogicException('The content of this email is known after its claim: NotificationMail::send()');
    }
}
