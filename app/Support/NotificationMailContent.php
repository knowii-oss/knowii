<?php

namespace App\Support;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\Community;

/**
 * What one notification email holds (#1393, ADR 0084): the items that passed every check, the oldest one first, and what the
 * delivery log keeps about them.
 */
final readonly class NotificationMailContent
{
    /**
     * @param  list<NotificationMailItem>  $items
     * @param  array<int, int>  $carried  the highest item of each line, by the id of the notification
     * @param  list<int>  $unviewable  the notifications whose page the member cannot view any more: they are deleted after the
     *                                 transaction of the claim
     */
    public function __construct(public array $items, public array $carried, public array $unviewable) {}

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * The groups of the items: the stop link of the email stops them
     *
     * @return list<KnowiiNotificationEmailGroup>
     */
    public function groups(): array
    {
        return $this->items === [] ? [] : [KnowiiNotificationEmailGroup::RepliesAndMentions];
    }

    /**
     * The community of the whole email, or null when it holds items of several ones
     */
    public function community(): ?Community
    {
        $communities = $this->communities();

        return count($communities) === 1 ? $communities[0] : null;
    }

    /**
     * @return list<Community>
     */
    public function communities(): array
    {
        $communities = [];
        foreach ($this->items as $item) {
            $communities[$item->community->id] = $item->community;
        }

        return array_values($communities);
    }
}
