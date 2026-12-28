<?php

namespace App\Models;

use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Resources\SpaceResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\SpaceFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A place in a community where members do one kind of thing. Its type decides what it holds (#1173, ADR 0012).
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $space_group_id
 * @property string $name
 * @property string $slug
 * @property ?string $description
 * @property ?string $emoji
 * @property ?string $url The page that a link space opens (#1294, ADR 0026); null for the other types
 * @property KnowiiSpaceType $type
 * @property KnowiiSpaceVisibility $visibility
 * @property-read Collection<int, AccessGroup> $accessGroups
 * @property KnowiiSpacePostingPolicy $posting_policy
 * @property ?KnowiiSpaceNotificationLevel $default_notification_level What the members who did not choose get (#1475); null: the built-in default of the kind of space
 * @property int $position
 * @property ?Carbon $last_content_at When content was last added (#1476); chat messages do not count: a chat space has its own cursor
 * @property bool $comments_enabled People can comment on the lessons of the course, or on the pages (#1440); false for the other types
 * @property bool $show_locked The members without access see the space with a lock (#1421, ADR 0082); true only on a "groups" space
 * @property-read ?SpaceLockScreen $lockScreen
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read SpaceGroup $spaceGroup
 * @property-read Collection<int, Post> $posts
 * @property-read ?int $posts_count
 * @property-read Collection<int, CommunityResource> $resources
 * @property-read ?int $resources_count
 * @property-read Collection<int, Event> $events
 *
 * @method static \Database\Factories\SpaceFactory factory($count = null, $state = [])
 * @method static Builder<static>|Space findSimilarSlugs(string $attribute, array<mixed> $config, string $slug)
 * @method static Builder<static>|Space newModelQuery()
 * @method static Builder<static>|Space newQuery()
 * @method static Builder<static>|Space query()
 * @method static Builder<static>|Space whereCommunityId($value)
 * @method static Builder<static>|Space whereCreatedAt($value)
 * @method static Builder<static>|Space whereCuid($value)
 * @method static Builder<static>|Space whereDescription($value)
 * @method static Builder<static>|Space whereEmoji($value)
 * @method static Builder<static>|Space whereId($value)
 * @method static Builder<static>|Space whereName($value)
 * @method static Builder<static>|Space wherePosition($value)
 * @method static Builder<static>|Space wherePostingPolicy($value)
 * @method static Builder<static>|Space whereSlug($value)
 * @method static Builder<static>|Space whereSpaceGroupId($value)
 * @method static Builder<static>|Space whereType($value)
 * @method static Builder<static>|Space whereUpdatedAt($value)
 * @method static Builder<static>|Space whereUrl($value)
 * @method static Builder<static>|Space whereVisibility($value)
 * @method static Builder<static>|Space withUniqueSlugConstraints(\Illuminate\Database\Eloquent\Model $model, string $attribute, array<mixed> $config, string $slug)
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\SpaceResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @property-read ?int $access_groups_count
 * @property-read Collection<int, ChatMessage> $chatMessages
 * @property-read ?int $chat_messages_count
 * @property-read ?int $events_count
 * @property-read Collection<int, CourseMaterial> $materials
 * @property-read ?int $materials_count
 * @property-read Collection<int, ChatMessage> $messages
 * @property-read ?int $messages_count
 * @property-read Collection<int, Page> $pages
 * @property-read ?int $pages_count
 *
 * @method static Builder<static>|Space whereDefaultNotificationLevel($value)
 * @method static Builder<static>|Space whereLastContentAt($value)
 * @method static Builder<static>|Space whereShowLocked($value)
 *
 * @mixin \Eloquent
 */
#[UseResource(SpaceResource::class)]
class Space extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<SpaceFactory> */
    use HasFactory;

    use Sluggable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'name',
        'slug',
        'description',
        'emoji',
        'url',
        'type',
        'visibility',
        'posting_policy',
        'default_notification_level',
        'show_locked',
        'comments_enabled',
        'position',
        'community_id',
        'space_group_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'space_group_id',
        // Read by the navigation only (has_new, #1476)
        'last_content_at',
    ];

    /**
     * The defaults of the columns, for a model that is not saved yet: a new space starts hidden (#1421)
     *
     * @var array<string, bool>
     */
    protected $attributes = [
        'show_locked' => false,
        'comments_enabled' => false,
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'type' => KnowiiSpaceType::class,
            'visibility' => KnowiiSpaceVisibility::class,
            'posting_policy' => KnowiiSpacePostingPolicy::class,
            'default_notification_level' => KnowiiSpaceNotificationLevel::class,
            'position' => 'integer',
            'last_content_at' => 'datetime',
            'show_locked' => 'boolean',
            'comments_enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * The access groups that open the space when its visibility is "groups" (#1241, ADR 0025).
     *
     * @return BelongsToMany<AccessGroup, covariant $this>
     */
    final public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class, 'access_group_space');
    }

    /**
     * The ids of every access group that opens the space: the groups of the space itself and the groups of its space
     * group (#1422, ADR 0041). This is the ONE place that knows the reading rule of a "groups" space: the policy, the
     * navigation and every other read go through it. A space added to a space group is open at once; a space moved
     * out of it is closed at once.
     *
     * @return list<int>
     */
    final public function openingAccessGroupIds(): array
    {
        return array_values(array_unique([
            ...$this->accessGroups->modelKeys(),
            ...$this->spaceGroup->accessGroups->modelKeys(),
        ]));
    }

    /**
     * @return BelongsTo<SpaceGroup, covariant $this>
     */
    final public function spaceGroup(): BelongsTo
    {
        return $this->belongsTo(SpaceGroup::class);
    }

    /**
     * @return HasMany<Post, covariant $this>
     */
    final public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    /**
     * The messages of a chat space (#1185), with the replies of the threads
     *
     * @return HasMany<ChatMessage, covariant $this>
     */
    final public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * The same as chatMessages(), named after the route parameter {message}, for scoped bindings
     *
     * @return HasMany<ChatMessage, covariant $this>
     */
    final public function messages(): HasMany
    {
        return $this->chatMessages();
    }

    /**
     * The materials of a course space (#1336), in their order. Named after the route parameter, for scoped bindings.
     *
     * @return HasMany<CourseMaterial, covariant $this>
     */
    final public function materials(): HasMany
    {
        return $this->hasMany(CourseMaterial::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The pages of a page space (#1179), in their order
     *
     * @return HasMany<Page, covariant $this>
     */
    final public function pages(): HasMany
    {
        return $this->hasMany(Page::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The resources of a resources space (ADR 0015). Named after the route parameter, for scoped bindings.
     *
     * @return HasMany<CommunityResource, covariant $this>
     */
    final public function resources(): HasMany
    {
        return $this->hasMany(CommunityResource::class);
    }

    /**
     * The events of an events space (#1513, ADR 0053). Named after the route parameter {event}, for scoped bindings.
     *
     * @return HasMany<Event, covariant $this>
     */
    final public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * What the members without access read when the space shows locked (#1421, ADR 0082). Null until a manager writes it.
     *
     * @return HasOne<SpaceLockScreen, covariant $this>
     */
    final public function lockScreen(): HasOne
    {
        return $this->hasOne(SpaceLockScreen::class);
    }

    /**
     * Whether the space already holds a resource that points to this URL.
     */
    final public function containsResourceWithUrl(string $url): bool
    {
        return $this->resources()
            ->whereHas('resource', fn (Builder $query) => $query->where('url', $url))
            ->exists();
    }

    /**
     * The slug is derived from the name, and unique within the community.
     *
     * @return array<string,array<string,string>>
     */
    final public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'name',
            ],
        ];
    }

    /**
     * Slugs only need to be unique within the community of the space (cviebrock/eloquent-sluggable hook).
     *
     * @param  Builder<Space>  $query
     * @param  array<mixed>  $config
     * @return Builder<Space>
     */
    final public function scopeWithUniqueSlugConstraints(Builder $query, Model $model, string $attribute, array $config, string $slug): Builder
    {
        /** @var Space $model */
        return $query->where('community_id', $model->community_id);
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
