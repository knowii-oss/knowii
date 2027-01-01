<?php

namespace App\Actions\Pages;

use App\Constants;
use App\Contracts\Pages\SetsFreePreviews;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Policies\PagePolicy;
use App\Support\PreviewAccess;
use App\Support\ReadableSpaces;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The mark "Free preview" of a lesson or a page, one or several at once (#1881, ADR 0086). It changes neither the author nor the
 * date of a page, and a repeat changes nothing. The visibility of the spaces and the number of their free previews are read
 * under the locks, in the order of UpdateSpace: the community, then the spaces and the pages, each by id.
 */
class SetFreePreview implements SetsFreePreviews
{
    public const string CANNOT_OPEN = 'You cannot open this page any more.';

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ModelNotFoundException
     */
    final public function set(User $user, Page $page, bool $isFree): void
    {
        Gate::forUser($user)->authorize('manageFreePreview', $page);

        Log::info('Processing request to change a free preview', ['page' => $page->cuid, 'free' => $isFree]);

        $community = $page->space->community;
        // Somebody can delete the page meanwhile
        self::write($user, $community, [$page->space_id], [$page->id => $isFree], static fn () => throw (new ModelNotFoundException)->setModel(Page::class, [$page->cuid]));
    }

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ValidationException
     */
    final public function setMany(User $user, Community $community, array $input): Collection
    {
        Gate::forUser($user)->authorize('manageSpaces', $community);

        /** @var array{pages: list<array{cuid: string, free_preview: bool}>} $validated */
        $validated = Validator::make($input, [
            'pages' => ['required', 'array', 'list', 'max:'.Constants::MAX_STEPS_PER_PROGRAM],
            'pages.*' => ['array:cuid,free_preview'],
            'pages.*.cuid' => ['bail', 'required', 'string', 'regex:'.Constants::CUID_PATTERN, 'distinct'],
            'pages.*.free_preview' => ['required', 'boolean:strict'],
        ])->validate();

        Log::info('Processing request to change several free previews', ['community' => $community->cuid, 'pages' => count($validated['pages'])]);

        $found = self::readable($user, $community, array_column($validated['pages'], 'cuid'));
        $wanted = [];
        $spaceIds = [];
        $pages = new Collection;
        foreach ($validated['pages'] as $index => ['cuid' => $cuid, 'free_preview' => $isFree]) {
            $page = $found->get($cuid) ?? self::refuse('pages.'.$index, self::CANNOT_OPEN);
            $wanted[$page->id] = $isFree;
            $spaceIds[$page->space_id] = $page->space_id;
            $page->free_preview = $isFree;
            $pages->push($page->syncOriginal());
        }
        self::write($user, $community, array_values($spaceIds), $wanted, static fn (int $index) => self::refuse('pages.'.$index, self::CANNOT_OPEN));

        return $pages;
    }

    /**
     * The pages with these cuids in the spaces that the person reads, by cuid and with their space. A page that they do not read
     * takes the queries of one that does not exist
     *
     * @param  list<string>  $cuids
     * @return Collection<string, Page>
     */
    private static function readable(User $user, Community $community, array $cuids): Collection
    {
        $spaces = Space::query()->where('community_id', $community->id)->whereIn('type', array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => $type->holdsPages()))->get();
        $spaces->each(static fn (Space $space) => $space->setRelation('community', $community));
        $spaces = ReadableSpaces::among($user, $spaces);

        return Page::query()->select(Page::LIST_COLUMNS)->whereIn('space_id', $spaces->modelKeys())->whereIn('cuid', $cuids)->get()
            ->each(static fn (Page $page) => $page->setRelation('space', $spaces[$page->space_id]))->keyBy('cuid');
    }

    /**
     * Stores the marks, all or none
     *
     * @param  list<int>  $spaceIds  The spaces of the pages: a page never moves to another one
     * @param  array<int, bool>  $wanted  By the id of the page, in the order of the request
     * @param  callable(int): never  $isGone  Gets the place of a page that is deleted now, or that the person does not read any more
     *
     * @throws AuthorizationException
     * @throws BusinessException
     */
    private static function write(User $user, Community $of, array $spaceIds, array $wanted, callable $isGone): void
    {
        $changed = DB::transaction(static function () use ($user, $of, $spaceIds, $wanted, $isGone): bool {
            $community = RightOfNow::hold($of);
            $gate = Gate::forUser(RightOfNow::person($user));
            $gate->authorize('manageSpaces', $community);
            $spaces = Space::query()->whereKey($spaceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                ->filter(static fn (Space $space): bool => $gate->allows('view', $space->setRelation('community', $community)));
            $stored = Page::query()->whereKey(array_keys($wanted))->orderBy('id')->lockForUpdate()->get(['id', 'space_id', 'kind', 'free_preview'])->keyBy('id');

            $more = [];
            $less = [];
            foreach (array_keys($wanted) as $index => $id) {
                $page = $stored->get($id);
                $space = $page === null ? null : $spaces->get($page->space_id);
                if ($page === null || $space === null) {
                    $isGone($index);
                }
                if ($page->free_preview === $wanted[$id]) {
                    continue;
                }
                if ($wanted[$id]) {
                    self::ensureAllowed($space, $page, 'pages.'.$index);
                    $more[$space->id][] = $id;
                } else {
                    $less[$space->id][] = $id;
                }
            }
            foreach ($more as $spaceId => $ids) {
                self::ensureRoom($spaces[$spaceId], count($ids) - count($less[$spaceId] ?? []), isAlone: count($wanted) === 1);
            }
            foreach ([[$more, true], [$less, false]] as [$ids, $isFree]) {
                if ($ids !== []) {
                    // Not through the model: the date of the page stays
                    Page::query()->toBase()->whereIn('id', array_merge(...$ids))->update(['free_preview' => $isFree]);
                }
            }

            return $more !== [] || $less !== [];
        });

        // The lock page and the programs of the members change. Nobody loses or gets a space, so no live connection ends
        if ($changed) {
            SpaceTreeChanged::dispatch($of->cuid);
        }
    }

    /**
     * @throws BusinessException
     */
    private static function ensureAllowed(Space $space, Page $page, string $place): void
    {
        if ($page->isSection()) {
            self::refuse($place, 'A section cannot be a free preview');
        }
        if (! PagePolicy::canHoldPreviews($space)) {
            self::refuse($place, 'Every member can open this '.PreviewAccess::typeOf($space).' already.');
        }
    }

    /**
     * @throws BusinessException
     */
    private static function ensureRoom(Space $space, int $more, bool $isAlone): void
    {
        $most = Constants::MAX_FREE_PREVIEWS_PER_SPACE;
        $count = PreviewAccess::countOf($space) + $more;
        if ($more > 0 && $count > $most) {
            self::refuse('pages', $isAlone
                ? 'A space has at most '.$most.' free previews. Take one away first.'
                : $space->name.' can have '.$most.' free previews, and this makes '.$count.'. Choose '.($count - $most).' fewer.');
        }
    }

    /**
     * @throws BusinessException
     */
    private static function refuse(string $place, string $message): never
    {
        throw new BusinessException($message, errors: [$place => [$message]]);
    }
}
