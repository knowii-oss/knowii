<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasAuthor;
use App\Models\ChatMessage;
use App\Support\MentionLinks;
use Illuminate\Http\Request;

/**
 * A chat message (#1185). WARNING: aligned with chatMessageSchema (chat-message.schema.ts)
 *
 * @mixin ChatMessage
 */
class ChatMessageResource extends AbstractKnowiiJsonResource
{
    use HasAuthor;

    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        $deleted = $this->isDeleted();

        return [
            'cuid' => $this->cuid,
            // A deleted message is a marker: no text, no author
            // The Markdown source: in the API for the members, on a page for the author only; null for any other reader (a
            // signed-in person who is not a member reads a public chat space)
            'body' => $deleted ? null : ($this->sendsSourceOfListedItem($request, $this->community_id, $this->author_id) ? $this->body : null),
            // A mention is a link for a member of the community only (MentionLinks): a signed-in person who is not a member
            // reads a public chat space
            'body_html' => $deleted ? null : MentionLinks::forReader($this->body_html, $request, $this->community_id),
            'author' => $deleted ? null : self::authorOf($request, $this->community_id, $this->author),
            // `left`: a line that says that the author left the group conversation (ADR 0028), without a text. Null for a message
            'notice' => $this->notice,
            'parent_cuid' => $this->parent_id === null ? null : ($this->relationLoaded('parent') ? $this->parent?->cuid : $this->parent()->value('cuid')),
            'reply_count' => $this->reply_count,
            'last_reply_at' => $this->last_reply_at,
            'edited_at' => $this->edited_at,
            // What the current member chose for the thread of a first-level message (#1475): following, muted, stopped, or
            // null. The controllers set it for a page of first-level messages with one query (NotificationFollowStates)
            'follow_state' => $this->when($this->relationLoaded('follow'), fn () => $this->follow?->state->value),
            // Why (#1584): wrote, replied or manual, or null without a row
            'follow_reason' => $this->when($this->relationLoaded('follow'), fn () => $this->follow?->reason->value),
            // Whether the reader may delete it: their own message, or a message of a person below their rank in a space that
            // they moderate (#1394). The controllers set it for a whole page with one query (ItemDeleteRights)
            'can_delete' => $this->when($this->canDelete !== null, fn () => $this->canDelete),
            // The live session of a message of an event (#1935): the page of the event parts the messages with it
            'session' => $this->when($this->session !== null, fn () => ['cuid' => $this->session?->cuid, 'opened_at' => $this->session?->opened_at]),
            'deleted_at' => $this->deleted_at,
            'reactions' => $this->when($this->relationLoaded('reactions'), fn () => $deleted ? [] : $this->reactionSummary($request->user())),
            'created_at' => $this->created_at,
        ];
    }
}
