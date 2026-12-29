<?php

namespace App\Models;

use App\Casts\TextWithAddresses;
use App\Contracts\Comments\HoldsComments;
use App\Http\Resources\PostResource;
use App\Traits\GeneratesCuid;
use App\Traits\HasMentions;
use App\Traits\HasReactions;
use App\Traits\UsesUploads;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\PostFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A post in a discussion space (#1174). A post that is deleted while it still has comments of other people (by its
 * author, or with the account of its author) stays as a marker (#1344, #1565, ADR 0043, ADR 0050): no title, no text, no
 * author, `deleted_at` set (`LeavesMarkers`).
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $space_id
 * @property ?int $author_id
 * @property string $title
 * @property string $slug
 * @property string $body
 * @property string $body_html
 * @property bool $is_pinned
 * @property ?Carbon $pinned_at
 * @property ?Carbon $edited_at
 * @property ?Carbon $deleted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read Space $space
 * @property-read ?User $author
 * @property-read ?NotificationFollow $follow What the current member chose for the thread (set for a page, not stored)
 * @property-read Collection<int, Comment> $comments
 * @property-read ?int $comments_count
 * @property-read Collection<int, Reaction> $reactions
 * @property-read Collection<int, Mention> $mentions
 * @property-read ?int $mentions_count
 * @property-read ?int $reactions_count
 *
 * @method static \Database\Factories\PostFactory factory($count = null, $state = [])
 * @method static Builder<static>|Post findSimilarSlugs(string $attribute, array<mixed> $config, string $slug)
 * @method static Builder<static>|Post forSpacePage()
 * @method static Builder<static>|Post newModelQuery()
 * @method static Builder<static>|Post newQuery()
 * @method static Builder<static>|Post query()
 * @method static Builder<static>|Post whereAuthorId($value)
 * @method static Builder<static>|Post whereBody($value)
 * @method static Builder<static>|Post whereBodyHtml($value)
 * @method static Builder<static>|Post whereCommunityId($value)
 * @method static Builder<static>|Post whereCreatedAt($value)
 * @method static Builder<static>|Post whereCuid($value)
 * @method static Builder<static>|Post whereEditedAt($value)
 * @method static Builder<static>|Post whereId($value)
 * @method static Builder<static>|Post whereIsPinned($value)
 * @method static Builder<static>|Post wherePinnedAt($value)
 * @method static Builder<static>|Post whereSlug($value)
 * @method static Builder<static>|Post whereSpaceId($value)
 * @method static Builder<static>|Post whereTitle($value)
 * @method static Builder<static>|Post whereUpdatedAt($value)
 * @method static Builder<static>|Post withUniqueSlugConstraints(\Illuminate\Database\Eloquent\Model $model, string $attribute, array<mixed> $config, string $slug)
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\PostResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @mixin \Eloquent
 */
#[UseResource(PostResource::class)]
class Post extends Model implements HoldsComments
{
    use GeneratesCuid;

    /** @use HasFactory<PostFactory> */
    use HasFactory;

    use HasMentions;
    use HasReactions;
    use Sluggable;
    use UsesUploads;

    /**
     * The decision of the team that removed this post, for its author only: set on a marker by
     * ModerationCases::attachRemovals(), not stored
     */
    public ?string $removalCaseCuid = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'space_id',
        'author_id',
        'title',
        'slug',
        'body',
        'body_html',
        'is_pinned',
        'pinned_at',
        'edited_at',
        'deleted_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'space_id',
        'author_id',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'body' => TextWithAddresses::class,
            'is_pinned' => 'boolean',
            'pinned_at' => 'datetime',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * A marker keeps its row for the comments of other members, without its content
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
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * All the comments (top-level and replies), oldest first.
     *
     * @return HasMany<Comment, covariant $this>
     */
    final public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->orderBy('created_at')->orderBy('id');
    }

    public static function commentColumn(): string
    {
        return 'post_id';
    }

    public static function commentPayloadKey(): string
    {
        return 'post_cuid';
    }

    public static function commentPage(): array
    {
        return ['name' => 'posts.show', 'parameter' => 'postSlug'];
    }

    final public function commentTitle(): string
    {
        return $this->title;
    }

    /**
     * The posts that a list shows: not the markers of deleted posts, which only show on their own page.
     *
     * @param  Builder<Post>  $query
     * @return Builder<Post>
     */
    final public function scopeListed(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    /**
     * Pinned posts first, then the newest.
     *
     * @param  Builder<Post>  $query
     * @return Builder<Post>
     */
    final public function scopeForSpacePage(Builder $query): Builder
    {
        return $query->orderByDesc('is_pinned')->orderByDesc('pinned_at')->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @return array<string,array<string,string>>
     */
    final public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'title',
            ],
        ];
    }

    /**
     * Slugs only need to be unique within the space.
     *
     * @param  Builder<Post>  $query
     * @param  array<mixed>  $config
     * @return Builder<Post>
     */
    final public function scopeWithUniqueSlugConstraints(Builder $query, Model $model, string $attribute, array $config, string $slug): Builder
    {
        /** @var Post $model */
        return $query->where('space_id', $model->space_id);
    }

    /**
     * The column that points to this kind of item in the reactions and mentions tables (ADR 0014).
     */
    protected function itemForeignKey(): string
    {
        return 'post_id';
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
