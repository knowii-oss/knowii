<?php

namespace App\Models;

use App\Casts\TextWithAddresses;
use App\Http\Resources\CommentResource;
use App\Traits\GeneratesCuid;
use App\Traits\HasMentions;
use App\Traits\HasReactions;
use App\Traits\UsesUploads;
use Carbon\Carbon;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment on a post (#1175), on a resource of a resources space (#1034), on an event of an events space (#1516) or on a
 * lesson or a page (#1440): exactly one of post_id, community_resource_id, event_id and page_id is set (ADR 0014). A reply has a parent (a top-level
 * comment): one level of nesting only.
 * A comment that is deleted while it still has replies of other people (by its author, or with the account of its
 * author) stays as a marker (#1344, #1565, ADR 0043, ADR 0050): no text, no author, `deleted_at` set (`LeavesMarkers`).
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property ?int $post_id
 * @property ?int $community_resource_id
 * @property ?int $event_id
 * @property ?int $page_id
 * @property ?int $author_id
 * @property ?int $parent_id
 * @property string $body
 * @property string $body_html
 * @property ?Carbon $edited_at
 * @property ?Carbon $deleted_at
 * @property ?Carbon $settled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read ?Post $post
 * @property-read ?CommunityResource $communityResource
 * @property-read ?Event $event
 * @property-read ?Page $page
 * @property-read ?User $author
 * @property-read ?Comment $parent
 * @property-read Collection<int, Comment> $replies
 * @property-read Collection<int, Reaction> $reactions
 * @property-read Collection<int, Mention> $mentions
 * @property-read ?int $mentions_count
 * @property-read ?int $reactions_count
 * @property-read ?int $replies_count
 *
 * @method static \Database\Factories\CommentFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereAuthorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereBody($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereBodyHtml($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereCommunityId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereCuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereEditedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereEventId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereParentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment wherePostId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Comment whereUpdatedAt($value)
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\CommentResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @mixin \Eloquent
 */
#[UseResource(CommentResource::class)]
class Comment extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<CommentFactory> */
    use HasFactory;

    use HasMentions;
    use HasReactions;
    use UsesUploads;

    /**
     * The decision of the team that removed this comment, for its author only: set on a marker by
     * ModerationCases::attachRemovals(), not stored
     */
    public ?string $removalCaseCuid = null;

    /**
     * Whether the reader may delete the comment: set for the comments of an answer (ItemDeleteRights), not stored
     */
    public ?bool $canDelete = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'post_id',
        'community_resource_id',
        'event_id',
        'page_id',
        'author_id',
        'parent_id',
        'body',
        'body_html',
        'edited_at',
        'deleted_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'post_id',
        'community_resource_id',
        'event_id',
        'page_id',
        'author_id',
        'parent_id',
        'settled_at',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'body' => TextWithAddresses::class,
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
            // When somebody of the team said that the thread needs no answer (#1440): only SettleLessonQuestion writes it
            'settled_at' => 'datetime',
        ];
    }

    /**
     * A marker keeps its row for its replies, without its content
     */
    final public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<Post, covariant $this>
     */
    final public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * @return BelongsTo<CommunityResource, covariant $this>
     */
    final public function communityResource(): BelongsTo
    {
        return $this->belongsTo(CommunityResource::class);
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<Page, covariant $this>
     */
    final public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }

    /**
     * The item the comment is about: a post, a resource, an event (#1516), or a lesson or a page (#1440).
     */
    final public function subject(): Post|CommunityResource|Event|Page
    {
        /** @var Post|CommunityResource|Event|Page */
        return $this->post ?? $this->communityResource ?? $this->event ?? $this->page;
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return BelongsTo<Comment, covariant $this>
     */
    final public function parent(): BelongsTo
    {
        return $this->belongsTo(Comment::class, 'parent_id');
    }

    /**
     * @return HasMany<Comment, covariant $this>
     */
    final public function replies(): HasMany
    {
        return $this->hasMany(Comment::class, 'parent_id')->orderBy('created_at')->orderBy('id');
    }

    /**
     * The column that points to this kind of item in the reactions and mentions tables (ADR 0014).
     */
    protected function itemForeignKey(): string
    {
        return 'comment_id';
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
