<?php

namespace App\Http\Controllers\Inertia;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page Help (#1580): who answers a question, and where things are. For everybody, also without an account and before the check
 * of the address. It names no community: a person can show this page to somebody who helps them.
 */
class HelpController extends Controller
{
    final public function show(Request $request): Response
    {
        $user = $request->user();

        // WARNING: The props passed here must remain aligned with the props expected by Pages/Help.tsx
        return Inertia::render('Help', [
            // Only with one shared community, the page can lead to its team and to its settings. How many there are is in the shared
            // prop `communityCount`
            'onlyCommunitySlug' => static fn (): ?string => $user instanceof User ? self::onlyCommunitySlug($user) : null,
            // Whether the person is the owner or an admin of a shared community
            'runsCommunity' => static fn (): bool => $user instanceof User && self::runsCommunity($user),
        ]);
    }

    private static function onlyCommunitySlug(User $user): ?string
    {
        $communities = Community::query()->sharedWith($user)->limit(2)->get(['id', 'slug']);

        return $communities->count() === 1 ? $communities->first()?->slug : null;
    }

    private static function runsCommunity(User $user): bool
    {
        return Community::query()->sharedWith($user)->where(static fn (Builder $run): Builder => $run
            ->where('owner_id', $user->id)
            ->orWhereIn('id', CommunityMember::query()->where('user_id', $user->id)->where('role', KnowiiCommunityMemberRole::Admin)->select('community_id')))
            ->exists();
    }
}
