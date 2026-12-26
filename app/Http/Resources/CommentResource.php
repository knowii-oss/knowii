<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasAuthor;
use App\Models\Comment;
use App\Support\MentionLinks;
use Illuminate\Http\Request;

/**
 * @mixin Comment
 */
class CommentResource extends AbstractKnowiiJsonResource
{
    use HasAuthor;

    /**
     * WARNING: aligned with commentSchema (comment.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Comment $comment */
        $comment = $this->resource;
        $deleted = $this->isDeleted();

        return [
            'cuid' => $this->cuid,
            // A deleted comment is a marker (#1344): no text, no author, whatever the row holds
            // The Markdown source: in the API for the members, on a page for the author only; null for any other reader
            'body' => $deleted ? '' : ($this->sendsSourceOfListedItem($request, $this->community_id, $this->author_id) ? $this->body : null),
            // A mention is a link for a member of the community only (MentionLinks)
            'body_html' => $deleted ? '' : MentionLinks::forReader($this->body_html, $request, $this->community_id),
            'edited_at' => $this->edited_at,
            'author' => $deleted ? null : self::authorOf($request, $this->community_id, $this->author),
            'parent_cuid' => $this->parent_id === null ? null : ($this->relationLoaded('parent') ? $this->parent?->cuid : $this->parent()->value('cuid')),
            'replies' => self::collection($this->whenLoaded('replies')),
            // Count per emoji and whether the current member reacted (when the reactions are loaded)
            'reactions' => $this->when($this->relationLoaded('reactions'), fn () => $deleted ? [] : $this->reactionSummary($request->user())),
            'deleted_at' => $this->deleted_at,
            // A marker that a decision of the team left, for its author only ("Removed by the team. See why"): the cuid of the
            // decision. No other reader gets the key (ModerationCases::attachRemovals())
            'removal_case_cuid' => $this->when($comment->removalCaseCuid !== null, $comment->removalCaseCuid),
            // Whether the reader may delete it: their own comment, or a comment of a person below their rank in a space that they
            // moderate (#1394). False for a marker, which goes only with its replies. Set for a whole page (ItemDeleteRights)
            'can_delete' => $this->when($comment->canDelete !== null, $comment->canDelete),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
