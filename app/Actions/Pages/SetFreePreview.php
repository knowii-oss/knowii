<?php

namespace App\Actions\Pages;

use App\Constants;
use App\Contracts\Pages\SetsFreePreviews;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Policies\PagePolicy;
use App\Support\PreviewAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * The mark "Free preview" of a lesson or a page (#1881, ADR 0086). It changes neither the author nor the date of the page, and
 * a repeat changes nothing. The visibility of the space and the number of its free previews are read under the locks, in the
 * order of UpdateSpace: the community, then the space.
 */
class SetFreePreview implements SetsFreePreviews
{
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
        $changed = DB::transaction(static function () use ($page, $isFree): bool {
            $community = Community::query()->whereKey($page->community_id)->lock('for key share')->firstOrFail(['id', 'visibility']);
            $space = Space::query()->whereKey($page->space_id)->lockForUpdate()->firstOrFail()->setRelation('community', $community);
            // Somebody can delete the page meanwhile
            $current = Page::query()->whereKey($page->id)->lockForUpdate()->firstOrFail(['id', 'kind', 'free_preview']);
            if ($current->free_preview === $isFree) {
                return false;
            }
            if ($isFree) {
                self::ensureAllowed($space, $current);
            }
            // Not through the model: the date of the page stays
            Page::query()->toBase()->where('id', $current->id)->update(['free_preview' => $isFree]);

            return true;
        });

        // The lock page and the programs of the members change. Nobody loses or gets a space, so no live connection ends
        if ($changed) {
            SpaceTreeChanged::dispatch($community->cuid);
        }
    }

    /**
     * @throws BusinessException
     */
    private static function ensureAllowed(Space $space, Page $page): void
    {
        $word = PreviewAccess::typeOf($space);
        if ($page->isSection()) {
            throw new BusinessException('A section cannot be a free preview');
        }
        if (! PagePolicy::canHoldPreviews($space)) {
            throw new BusinessException('Every member can open this '.$word.' already.');
        }
        if (PreviewAccess::countOf($space) >= Constants::MAX_FREE_PREVIEWS_PER_SPACE) {
            throw new BusinessException('A space has at most '.Constants::MAX_FREE_PREVIEWS_PER_SPACE.' free previews. Take one away first.');
        }
    }
}
