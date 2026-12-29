<?php

namespace App\Support;

use App\Enums\KnowiiReportItemKind;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Post;
use App\Models\User;
use App\Support\Files\TextAddresses;
use Carbon\Carbon;

/**
 * An item that a member can report (#1394, ADR 0081), as App\Support\ReportableItems finds it: what a report needs to
 * know about it, the same way for every kind.
 */
final readonly class ReportableItem
{
    /**
     * @param  Post|Comment|ChatMessage|CommunityResource|Event|User  $model  The item; the user for a profile
     * @param  ?int  $authorId  The author at this moment, the host for an event: null for a deleted account and for a
     *                          resource without a curator
     * @param  bool  $isMarker  A marker of a deleted item, or the line "left the conversation": nothing to report
     * @param  ?string  $title  The title of a post or of an event, the name of a resource or of a member
     * @param  string  $copy  The text that the reporters see now, as plain text
     * @param  ?Carbon  $editedAt  The time of the last edit of a post, a comment or a message. Null for an item that never
     *                             changed; always null for a resource, an event and a profile, which have no time of edit
     * @param  bool  $hasEditTime  Whether the kind has a time of edit: without one, a change is found by a comparison of the copy
     * @param  ?string  $pageUrl  The address of the page that shows the item, built by the application. Null for a direct
     *                            message: only the participants of its conversation open it
     */
    public function __construct(
        public KnowiiReportItemKind $kind,
        public Post|Comment|ChatMessage|CommunityResource|Event|User $model,
        public Community $community,
        public ?int $spaceId,
        public ?int $conversationId,
        public ?int $authorId,
        public bool $isMarker,
        public ?string $title,
        public string $copy,
        public ?Carbon $editedAt,
        public bool $hasEditTime,
        public ?string $pageUrl,
    ) {}

    public function cuid(): string
    {
        return $this->model->cuid;
    }

    /**
     * The item column of `moderation_cases` and its value
     *
     * @return array<string, int>
     */
    public function column(): array
    {
        return [$this->kind->column() => $this->model->id];
    }

    /**
     * The title as a case keeps it in its copy: 255 characters at most
     */
    public function copyTitle(): ?string
    {
        return $this->title !== null ? mb_substr($this->title, 0, 255) : null;
    }

    /**
     * Whether the item changed since a copy of it was made at the given time (ADR 0081, point 14): for a post, a comment
     * and a message, an edit after that time; for a resource, an event and a profile, which have no time of edit, a copy
     * built now that differs from the given title or text. A report after "Keep" and the case page of the team use the same rule.
     */
    public function changedSince(?string $title, ?string $copy, Carbon $at): bool
    {
        if ($this->hasEditTime) {
            return $this->editedAt !== null && $this->editedAt->greaterThan($at);
        }

        // A copy can have the address of an image as it was before ADR 0098, or the text of a field that keeps it (a profile, a resource)
        return $title !== $this->copyTitle() || $copy === null || TextAddresses::renew($copy) !== TextAddresses::renew($this->copy);
    }

    /**
     * Whether the owner of the community wrote the item, curates it, hosts it, or is the member of the profile: its team
     * cannot decide on it (decision 7 of the reports design)
     */
    public function isOwnersContent(): bool
    {
        return $this->authorId !== null && $this->authorId === $this->community->owner_id;
    }
}
