<?php

namespace App\Models;

use App\Casts\TextWithAddresses;
use App\Http\Resources\SpaceLockScreenResource;
use App\Traits\GeneratesCuid;
use App\Traits\UsesUploads;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the managers of a space for access groups write for the members without access (#1421, ADR 0082): a title, a
 * Markdown text, an image and the ways in. One per space; it goes with its space. The members without access read it
 * only when the space shows locked (`spaces.show_locked`); with the switch off it is a draft.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $space_id
 * @property ?string $title Null: the name of the space
 * @property ?string $body The Markdown source, for the writers of the lock screen only
 * @property ?string $body_html Rendered without mention links and without video players
 * @property ?int $image_upload_id
 * @property ?string $image_alt Empty: a decorative image
 * @property list<array{name: string, text: string, url: string}> $ways_in In their order, 5 at most
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read Space $space
 * @property-read ?Upload $image
 * @property-read Collection<int, UploadUsage> $uploadUsages
 * @property-read ?int $upload_usages_count
 *
 * @method static Builder<static> newModelQuery()
 * @method static Builder<static> newQuery()
 * @method static Builder<static> query()
 * @method static Builder<static>|SpaceLockScreen whereBody($value)
 * @method static Builder<static>|SpaceLockScreen whereBodyHtml($value)
 * @method static Builder<static>|SpaceLockScreen whereCommunityId($value)
 * @method static Builder<static>|SpaceLockScreen whereCreatedAt($value)
 * @method static Builder<static>|SpaceLockScreen whereCuid($value)
 * @method static Builder<static>|SpaceLockScreen whereId($value)
 * @method static Builder<static>|SpaceLockScreen whereImageAlt($value)
 * @method static Builder<static>|SpaceLockScreen whereImageUploadId($value)
 * @method static Builder<static>|SpaceLockScreen whereSpaceId($value)
 * @method static Builder<static>|SpaceLockScreen whereTitle($value)
 * @method static Builder<static>|SpaceLockScreen whereUpdatedAt($value)
 * @method static Builder<static>|SpaceLockScreen whereWaysIn($value)
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\SpaceLockScreenResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @mixin \Eloquent
 */
#[UseResource(SpaceLockScreenResource::class)]
class SpaceLockScreen extends Model
{
    use GeneratesCuid;
    use UsesUploads;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'space_id',
        'title',
        'body',
        'body_html',
        'image_upload_id',
        'image_alt',
        'ways_in',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'space_id',
        'image_upload_id',
    ];

    /**
     * The default of the column, for a model that is not saved yet
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'ways_in' => '[]',
    ];

    /**
     * The stored lock screen of the space with its image, or an empty one that is not saved; its space is the one given
     */
    public static function ofSpace(Space $space): self
    {
        $lockScreen = $space->lockScreen()->with('image')->first() ?? new self(['community_id' => $space->community_id, 'space_id' => $space->id]);

        return $lockScreen->setRelation('space', $space);
    }

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'body' => TextWithAddresses::class,
            'ways_in' => 'array',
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
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    /**
     * @return BelongsTo<Upload, covariant $this>
     */
    final public function image(): BelongsTo
    {
        return $this->belongsTo(Upload::class, 'image_upload_id');
    }

    /**
     * Record the uploads that the lock screen shows: the images of the text and the image, so that `uploads:prune` keeps
     * them. syncUploadUsages() deletes every row first, so the image comes after it.
     */
    final public function syncUploads(): void
    {
        $this->syncUploadUsages($this->body ?? '');
        if ($this->image_upload_id !== null) {
            $this->uploadUsages()->firstOrCreate(['upload_id' => $this->image_upload_id]);
        }
    }

    protected function itemForeignKey(): string
    {
        return 'space_lock_screen_id';
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
