<?php

namespace App\Support;

use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Whether the reader of a request is a member of a community: the owner, or a person with a membership (the rule of
 * User::belongsToCommunity()). One query per community and request. The resources ask it for what is for members only:
 * the mention links (MentionLinks) and the Markdown source of an item (AbstractKnowiiJsonResource::withSource()).
 * managesSpaces() is the same for the people who manage the spaces of the community.
 */
final class ReaderMembership
{
    // Memo of the request: the communities of which the reader is a member
    private const string REQUEST_ATTRIBUTE = 'knowii.reader-membership';

    // Memo of the request: the communities whose spaces the reader manages
    private const string MANAGES_SPACES_ATTRIBUTE = 'knowii.reader-manages-spaces';

    public static function isMember(Request $request, int $communityId): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }

        /** @var array<string, bool> $known */
        $known = $request->attributes->get(self::REQUEST_ATTRIBUTE, []);
        $key = $user->id.':'.$communityId;

        if (! array_key_exists($key, $known)) {
            $known[$key] = Community::query()
                ->whereKey($communityId)
                ->where(static fn (Builder $query) => $query
                    ->where('owner_id', $user->id)
                    ->orWhereIn('id', $user->communities()->select('communities.id')))
                ->exists();
            $request->attributes->set(self::REQUEST_ATTRIBUTE, $known);
        }

        return $known[$key];
    }

    /**
     * Whether the reader manages the spaces of the community of this space or space group (CommunityPolicy::manageSpaces):
     * false for a visitor. The policy is asked once per community and request
     */
    public static function managesSpaces(Request $request, Space|SpaceGroup $item): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }

        /** @var array<string, bool> $known */
        $known = $request->attributes->get(self::MANAGES_SPACES_ATTRIBUTE, []);
        $key = $user->id.':'.$item->community_id;

        if (! array_key_exists($key, $known)) {
            $known[$key] = Gate::forUser($user)->check('manageSpaces', $item->loadMissing('community')->community);
            $request->attributes->set(self::MANAGES_SPACES_ATTRIBUTE, $known);
        }

        return $known[$key];
    }
}
