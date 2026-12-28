<?php

namespace App\Contracts\Comments;

use App\Models\Comment;
use App\Models\Community;
use App\Models\Space;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An item that holds comments: one nullable column of `comments` points to each kind (ADR 0014). What is the same for each
 * kind (the actions, the pages of comments, the live updates, the addresses, the emails) reads it from here, so a new kind
 * says it once, in its model. The rules of one kind are in CommentRefusals, and in its policy (`view` and `comment`).
 *
 * @phpstan-require-extends Model
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $space_id
 * @property string $slug
 * @property-read Community $community
 * @property-read Space $space
 */
interface HoldsComments
{
    /**
     * All the comments (top-level and replies), oldest first
     *
     * @return HasMany<Comment, covariant Model>
     */
    public function comments(): HasMany;

    /**
     * The column of `comments` that points to the item
     *
     * @return 'post_id'|'community_resource_id'|'event_id'|'page_id'
     */
    public static function commentColumn(): string;

    /**
     * The key of the item in the live updates of its comments. WARNING: aligned with use-socket.ts (libs/common)
     *
     * @return 'post_cuid'|'resource_cuid'|'event_cuid'|'page_cuid'
     */
    public static function commentPayloadKey(): string;

    /**
     * The route of the page that shows the item with its comments, and the parameter that takes its slug
     *
     * @return array{name: string, parameter: string}
     */
    public static function commentPage(): array;

    /**
     * The name of the item, for the places that name the page of a comment
     */
    public function commentTitle(): string;
}
