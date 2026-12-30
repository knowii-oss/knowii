<?php

namespace App\Support;

use App\ApiRoutes;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Resources\LockedSpaceResource;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Policies\PagePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;

/**
 * Every query that finds a free preview (#1881, ADR 0086). `PagePolicy::preview` is the rule for one page, and
 * `readableBy()` is the same rule for the database. A page that is not free and one that does not exist take the same way
 * here, with the same queries and the same answer.
 *
 * @phpstan-type PreviewSpace array{cuid: string, name: string, slug: string, emoji: string, type: KnowiiSpaceType, space_group_cuid: string|null, locked: true}|array{name: string, slug: string, type: KnowiiSpaceType, locked: false}
 */
final class PreviewAccess
{
    /**
     * The free lessons and pages that the person reads in a community, in the order of its navigation and of each space.
     * Lists have no text: every column but the body
     *
     * @return Builder<Page>
     */
    public static function readableBy(User $reader, Community $community): Builder
    {
        $isOpen = in_array($community->visibility, [KnowiiCommunityVisibility::Private, KnowiiCommunityVisibility::Public], true) && $reader->belongsToCommunity($community);

        return Page::query()
            ->join('spaces', 'spaces.id', '=', 'pages.space_id')
            ->join('space_groups', 'space_groups.id', '=', 'spaces.space_group_id')
            ->where('pages.community_id', $community->id)
            ->where('pages.free_preview', true)
            ->where('pages.kind', KnowiiPageKind::Page)
            ->whereIn('spaces.type', [KnowiiSpaceType::Pages, KnowiiSpaceType::Course])
            ->where('spaces.visibility', KnowiiSpaceVisibility::Groups)
            ->when(! $isOpen, static fn (Builder $none): Builder => $none->whereRaw('false'))
            ->select(array_map(static fn (string $column): string => 'pages.'.$column, Page::LIST_COLUMNS))
            ->orderBy('space_groups.position')->orderBy('space_groups.id')
            ->orderBy('spaces.position')->orderBy('spaces.id')
            ->orderBy('pages.position')->orderBy('pages.id');
    }

    /**
     * The free ones of one space, for its lock page (design 9.6): what an address needs, and the title
     *
     * @return list<array{cuid: string, slug: string, title: string, type: string}>
     */
    public static function ofSpace(User $reader, Space $space): array
    {
        if (! PagePolicy::canHoldPreviews($space)) {
            return [];
        }

        return array_values(self::readableBy($reader, $space->community)->where('pages.space_id', $space->id)->get()
            ->map(static fn (Page $page): array => ['cuid' => $page->cuid, 'slug' => $page->slug, 'title' => $page->title, 'type' => self::typeOf($space)])->all());
    }

    /**
     * The items of a list: what an address needs, the title and the space (design 10)
     *
     * @param  Collection<int, Page>  $pages  With their spaces and the access groups of these
     * @return list<array{cuid: string, slug: string, title: string, type: string, space: PreviewSpace}>
     */
    public static function toList(User $reader, Community $community, Collection $pages): array
    {
        $spaces = self::spacesFor($reader, $community, $pages->map(static fn (Page $page): Space => $page->space));

        $items = [];
        foreach ($pages as $page) {
            $items[] = ['cuid' => $page->cuid, 'slug' => $page->slug, 'title' => $page->title, 'type' => self::typeOf($page->space), 'space' => $spaces[$page->space_id]];
        }

        return $items;
    }

    /**
     * `spaceFor()` of several spaces of a community, by id, with a fixed number of queries
     *
     * @param  iterable<Space>  $spaces  With their access groups and the ones of their space group
     * @return array<int, PreviewSpace>
     */
    public static function spacesFor(User $reader, Community $community, iterable $spaces): array
    {
        return CommunityRoles::withKnownAdmins($community, [$reader->id], static function () use ($reader, $community, $spaces): array {
            $known = [];
            foreach ($spaces as $space) {
                $known[$space->id] ??= self::spaceFor($reader, $space->setRelation('community', $community));
            }

            return $known;
        });
    }

    /**
     * The free page behind an address of a space that the person does not read; null for each other one
     */
    public static function bySlug(User $reader, Space $space, string $slug): ?Page
    {
        if (! $reader->belongsToCommunity($space->community)) {
            return null;
        }

        $page = self::found(Page::query()->where('space_id', $space->id)->where('slug', $slug))?->setRelation('space', $space);

        return $page !== null && Gate::forUser($reader)->allows('preview', $page) ? $page : null;
    }

    /**
     * The binding of `{previewPage}`: a free preview of the community of the route, for a member of it. Every other cuid gets
     * the answer of a page that does not exist, and a person who is not a member the one of a community that does not exist
     *
     * @throws ModelNotFoundException
     */
    public static function bindRoute(string $cuid, Route $route): Page
    {
        // The community of the route is still its cuid here
        $parameter = $route->parameter(ApiRoutes::PARAM_COMMUNITY);
        $community = is_string($parameter) ? Community::query()->where('cuid', $parameter)->first() : $parameter;
        $reader = request()->user();
        if (! $community instanceof Community || $reader === null || ! $reader->belongsToCommunity($community)) {
            throw (new ModelNotFoundException)->setModel(Community::class);
        }

        $page = self::found(Page::query()->where('community_id', $community->id)->where('cuid', $cuid));
        $page?->space->setRelation('community', $community);
        if ($page === null || Gate::forUser($reader)->denies('preview', $page)) {
            throw (new ModelNotFoundException)->setModel(Page::class, [$cuid]);
        }

        return $page;
    }

    /**
     * What a reader of a free preview learns of its space (design 5.1): the locked shape when the managers show the space
     * locked to them, else the words that the address of the page holds
     *
     * @return PreviewSpace
     */
    public static function spaceFor(User $reader, Space $space): array
    {
        if (Gate::forUser($reader)->allows('viewLocked', $space)) {
            /** @var array{cuid: string, name: string, slug: string, emoji: string, type: KnowiiSpaceType, space_group_cuid: string|null, locked: true} $locked */
            $locked = $space->toResource(LockedSpaceResource::class)->resolve(request());

            return $locked;
        }

        return ['name' => $space->name, 'slug' => $space->slug, 'type' => $space->type, 'locked' => false];
    }

    /**
     * How many free previews the space has
     */
    public static function countOf(Space $space): int
    {
        // Set by loadCounts for a list. A space for every member has none (UpdateSpace)
        $known = $space->getAttributes()['free_previews_count'] ?? null;
        if (is_numeric($known)) {
            return (int) $known;
        }

        return PagePolicy::canHoldPreviews($space) ? Page::query()->where('space_id', $space->id)->where('free_preview', true)->count() : 0;
    }

    /**
     * The number of each space of a list, with one query, and none when no space of the list can have one
     *
     * @param  Collection<int, Space>  $spaces  With their community
     */
    public static function loadCounts(Collection $spaces): void
    {
        $holders = $spaces->filter(static fn (Space $space): bool => PagePolicy::canHoldPreviews($space));
        $counts = $holders->isEmpty() ? collect() : Page::query()->toBase()->whereIn('space_id', $holders->modelKeys())->where('free_preview', true)
            ->groupBy('space_id')->selectRaw('space_id, count(*) AS free')->pluck('free', 'space_id');
        foreach ($spaces as $space) {
            $space->setAttribute('free_previews_count', $counts->get($space->id, 0));
        }
    }

    /**
     * The word of a page of this space
     *
     * @return 'lesson'|'page'
     */
    public static function typeOf(Space $space): string
    {
        return $space->type === KnowiiSpaceType::Course ? 'lesson' : 'page';
    }

    /**
     * One query for a page that is not free and for one that does not exist
     *
     * @param  Builder<Page>  $wanted
     */
    private static function found(Builder $wanted): ?Page
    {
        return $wanted->where('free_preview', true)->first();
    }
}
