<?php

namespace App\Models;

use App\Casts\TextWithAddresses;
use App\Constants;
use App\Enums\KnowiiCaptureSource;
use App\Http\Resources\ResourceCaptureResource;
use App\Support\ArticleImages;
use App\Support\CommunityResourceFiles;
use App\Support\Files\LooseFiles;
use Carbon\Carbon;
use Database\Factories\ResourceCaptureFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The captured content of one community resource (ADR 0018): Markdown only, for the members of its community.
 *
 * @property-read int $id
 * @property int $community_resource_id
 * @property string $markdown
 * @property int $word_count
 * @property int $reading_time
 * @property KnowiiCaptureSource $source
 * @property Carbon $captured_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read CommunityResource $communityResource
 *
 * @method static \Database\Factories\ResourceCaptureFactory factory($count = null, $state = [])
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\ResourceCaptureResource>(class-string<TResource>|null $resourceClass = null)
 */
#[UseResource(ResourceCaptureResource::class)]
class ResourceCapture extends Model
{
    /** @use HasFactory<ResourceCaptureFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'community_resource_id',
        'markdown',
        'word_count',
        'reading_time',
        'source',
        'captured_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_resource_id',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'markdown' => TextWithAddresses::class,
            'source' => KnowiiCaptureSource::class,
            'captured_at' => 'datetime',
            'word_count' => 'integer',
            'reading_time' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CommunityResource, covariant $this>
     */
    final public function communityResource(): BelongsTo
    {
        return $this->belongsTo(CommunityResource::class);
    }

    /**
     * The text of an article is the row of its images (#1247, #1943): the ones that a new text does not name any more go once the
     * transaction commits, and a deleted capture takes all of them
     */
    protected static function booted(): void
    {
        static::updated(static function (ResourceCapture $capture): void {
            if ($capture->wasChanged('markdown')) {
                self::letGo($capture, $capture->markdown);
            }
        });
        static::deleted(static function (ResourceCapture $capture): void {
            $resource = self::letGo($capture, '', isGone: true);
            if ($resource !== null) {
                // And the images that a capture left which was stopped: no text ever named them
                ArticleImages::endStopped($resource);
            }
        });
    }

    /**
     * @param  string  $text  The text of now
     * @param  bool  $isGone  There is no text any more, so the resource has no images
     * @return ?CommunityResource The resource, when it is still there
     */
    private static function letGo(ResourceCapture $capture, string $text, bool $isGone = false): ?CommunityResource
    {
        $resource = CommunityResource::query()->whereKey($capture->community_resource_id)->first(['id', 'cuid', 'community_id', 'captured_images_disk']);
        $before = $capture->getOriginal('markdown');
        if ($isGone && $resource !== null) {
            CommunityResourceFiles::forgetImages($resource->id);
        }
        if ($resource?->captured_images_disk !== null && is_string($before)) {
            $gone = array_diff(ArticleImages::named($resource->cuid, $before), ArticleImages::named($resource->cuid, $text));
            LooseFiles::going([$resource->captured_images_disk => array_values($gone)]);
        }

        return $resource;
    }

    /**
     * The word count and the reading time (200 words per minute, at least one minute) of a Markdown text
     *
     * @return array{word_count: int, reading_time: int}
     */
    public static function measure(string $markdown): array
    {
        $words = str_word_count(strip_tags($markdown));

        return ['word_count' => $words, 'reading_time' => max(1, (int) ceil($words / Constants::READING_WORDS_PER_MINUTE))];
    }
}
