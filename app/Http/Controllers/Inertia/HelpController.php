<?php

namespace App\Http\Controllers\Inertia;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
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
            // Whether the person can open the settings of a shared community (CommunityController::settings)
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
            ->orWhereIn('id', self::memberships($user, KnowiiCommunityMemberRole::Admin))
            // A moderator, when the community gives the moderators one of the two rights that have a part of the settings
            ->orWhere(static fn (Builder $moderated): Builder => $moderated
                ->whereIn('id', self::memberships($user, KnowiiCommunityMemberRole::Moderator))
                ->where(static fn (Builder $right): Builder => $right
                    ->where('moderator_permissions->'.KnowiiModeratorPermission::ManageSpaces->value, true)
                    ->orWhere('moderator_permissions->'.KnowiiModeratorPermission::ManageMembers->value, true))))
            ->exists();
    }

    /**
     * The ids of the communities in which the person has the role
     *
     * @return Builder<CommunityMember>
     */
    private static function memberships(User $user, KnowiiCommunityMemberRole $role): Builder
    {
        return CommunityMember::query()->where('user_id', $user->id)->where('role', $role)->select('community_id');
    }
}
