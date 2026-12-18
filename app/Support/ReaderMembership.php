<?php

namespace App\Support;

use App\Models\Community;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Whether the reader of a request is a member of a community: the owner, or a person with a membership (the rule of
 * User::belongsToCommunity()). One query per community and request. The resources ask it for what is for members only:
 * the mention links (MentionLinks) and the Markdown source of an item (AbstractKnowiiJsonResource::withSource()).
 */
final class ReaderMembership
{
    // Memo of the request: the communities of which the reader is a member
    private const string REQUEST_ATTRIBUTE = 'knowii.reader-membership';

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
}
