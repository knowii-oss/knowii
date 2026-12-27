<?php

namespace App\Http\Resources;

use App\Constants;
use App\Http\Resources\Concerns\HasAuthor;
use App\Models\Post;
use App\Support\ContentPreview;
use App\Support\MentionLinks;
use Illuminate\Http\Request;

/**
 * @mixin Post
 */
class PostResource extends AbstractKnowiiJsonResource
{
    use HasAuthor;

    /**
     * WARNING: aligned with postSchema (post.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Post $post */
        $post = $this->resource;
        $deleted = $this->isDeleted();
        // What a list shows of the text (#1593). Every answer holds it: the list also shows the answers for one post
        $preview = $deleted ? ContentPreview::empty() : ContentPreview::ofHtml($this->body_html, Constants::POST_EXCERPT_LENGTH);

        return [
            'cuid' => $this->cuid,
            // A deleted post is a marker (#1344): no title, no text, no author, whatever the row holds
            'title' => $deleted ? '' : $this->title,
            'slug' => $this->slug,
            // The Markdown source is needed to edit, by a member (sendsSource)
            'body' => $this->when($this->sendsSource($request, $this->community_id), $deleted ? '' : $this->body),
            // The full text goes with an answer for one post, never with a list (#1593): null there, as for a page and an event.
            // A mention is a link for a member of the community only (MentionLinks)
            'body_html' => match (true) {
                ! $this->serializeLargeFields => null,
                $deleted => '',
                default => MentionLinks::forReader($this->body_html, $request, $this->community_id),
            },
            // The first words as plain text (POST_EXCERPT_LENGTH characters at most), without the pictures, the videos and the code blocks
            'excerpt' => $preview->excerpt,
            'images_count' => $preview->imagesCount,
            'videos_count' => $preview->videosCount,
            // The smallest version of the first picture, null without a picture and when the first one is of another site
            'thumbnail_url' => $preview->thumbnailUrl,
            'is_pinned' => $this->is_pinned,
            'pinned_at' => $this->pinned_at,
            'edited_at' => $this->edited_at,
            // null when the author deleted their account
            'author' => $deleted ? null : self::authorOf($request, $this->community_id, $this->author),
            // Comments and replies, when the query counted them
            'comments_count' => $this->whenCounted('comments'),
            'space_cuid' => $this->relationLoaded('space') ? $this->space->cuid : $this->space()->value('cuid'),
            // Count per emoji and whether the current member reacted (when the reactions are loaded)
            'reactions' => $this->when($this->relationLoaded('reactions'), fn () => $deleted ? [] : $this->reactionSummary($request->user())),
            // What the current member chose for the thread (#1475): following, muted, stopped, or null. The controllers set it
            // for a whole page with one query (NotificationFollowStates); a resource without it has no such field
            'follow_state' => $this->when($this->relationLoaded('follow'), fn () => $this->follow?->state->value),
            // Why (#1584): wrote, replied or manual, or null without a row
            'follow_reason' => $this->when($this->relationLoaded('follow'), fn () => $this->follow?->reason->value),
            'deleted_at' => $this->deleted_at,
            // A marker that a decision of the team left, for its author only ("Removed by the team. See why"): the cuid of the
            // decision. No other reader gets the key (ModerationCases::attachRemovals())
            'removal_case_cuid' => $this->when($post->removalCaseCuid !== null, $post->removalCaseCuid),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
