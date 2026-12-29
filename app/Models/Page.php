<?php

namespace App\Models;

use App\Casts\TextWithAddresses;
use App\Contracts\Comments\HoldsComments;
use App\Enums\KnowiiPageKind;
use App\Http\Resources\PageResource;
use App\Support\VideoEmbed;
use App\Traits\GeneratesCuid;
use App\Traits\UsesUploads;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\PageFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A Markdown page of a page space (#1179), in the order of its position.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $space_id
 * @property KnowiiPageKind $kind A page (a lesson in a course) or a section heading (#1188)
 * @property ?int $author_id
 * @property string $title
 * @property string $slug
 * @property string $body
 * @property string $body_html
 * @property ?string $video_url Lessons of a course space: a YouTube or Vimeo address (#1188)
 * @property int $position
 * @property bool $free_preview Every member of the community reads it, also without access to its space (#1881)
 * @property bool $comments_closed Nobody adds a comment to this lesson or page, whatever its space says (#1440)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read Space $space
 * @property-read ?User $author
 * @property-read ?Quiz $quiz
 *
 * @method static \Database\Factories\PageFactory factory($count = null, $state = [])
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\PageResource>(class-string<TResource>|null $resourceClass = null)
 */
#[UseResource(PageResource::class)]
class Page extends Model implements HoldsComments
{
    use GeneratesCuid;

    /** @use HasFactory<PageFactory> */
    use HasFactory;

    use Sluggable;
    use UsesUploads;

    /**
     * The columns of a list of pages: every column but the text of the page (ADR 0073)
     *
     * @var list<string>
     */
    public const array LIST_COLUMNS = ['id', 'cuid', 'community_id', 'space_id', 'kind', 'author_id', 'title', 'slug', 'video_url', 'position', 'free_preview', 'comments_closed', 'created_at', 'updated_at'];

    /**
     * Never `free_preview` and `comments_closed`: SetFreePreview and SetCommentsClosed write them, each with a right of its own
     *
     * @var list<string>
     */
    protected $fillable = [
        'cuid',
        'community_id',
        'space_id',
        'kind',
        'author_id',
        'title',
        'slug',
        'body',
        'body_html',
        'video_url',
        'position',
    ];

    /**
     * @var array<string, bool>
     */
    protected $attributes = ['free_preview' => false, 'comments_closed' => false];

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
            'kind' => KnowiiPageKind::class,
            'position' => 'integer',
            'free_preview' => 'boolean',
            'comments_closed' => 'boolean',
        ];
    }

    final public function isSection(): bool
    {
        return $this->kind === KnowiiPageKind::Section;
    }

    /**
     * The player of the video of a lesson (#1188); null without one
     *
     * @return array{provider: 'youtube'|'vimeo', id: string, url: string, embed_url: string}|null
     */
    final public function video(): ?array
    {
        return VideoEmbed::parse($this->video_url);
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * The materials of a lesson or of a section of a course (#1336), in their order
     *
     * @return HasMany<CourseMaterial, covariant $this>
     */
    final public function materials(): HasMany
    {
        return $this->hasMany(CourseMaterial::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The quiz of a lesson of a course (#1335, ADR 0038); none for most lessons
     *
     * @return HasOne<Quiz, covariant $this>
     */
    final public function quiz(): HasOne
    {
        return $this->hasOne(Quiz::class);
    }

    /**
     * Whether the lesson has a quiz. Lists load it with `withExists('quiz')`; one page asks the database.
     */
    final public function hasQuiz(): bool
    {
        return array_key_exists('quiz_exists', $this->attributes) ? (bool) $this->attributes['quiz_exists'] : $this->quiz()->exists();
    }

    /**
     * The comments on the lesson or the page (#1440), oldest first
     *
     * @return HasMany<Comment, covariant $this>
     */
    final public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->orderBy('created_at')->orderBy('id');
    }

    public static function commentColumn(): string
    {
        return 'page_id';
    }

    public static function commentPayloadKey(): string
    {
        return 'page_cuid';
    }

    public static function commentPage(): array
    {
        return ['name' => 'pages.show', 'parameter' => 'pageSlug'];
    }

    final public function commentTitle(): string
    {
        return $this->title;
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
     * @return array<string, array<string, string>>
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
     * @param  Builder<Page>  $query
     * @param  array<mixed>  $config
     * @return Builder<Page>
     */
    final public function scopeWithUniqueSlugConstraints(Builder $query, Model $model, string $attribute, array $config, string $slug): Builder
    {
        /** @var Page $model */
        return $query->where('space_id', $model->space_id);
    }

    protected function itemForeignKey(): string
    {
        return 'page_id';
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
