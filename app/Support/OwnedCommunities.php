<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Models\User;

/**
 * The most shared communities that one account owns on the instance (ADR 0077): `COMMUNITY_MAX_OWNED`, 10 by default,
 * 0 for no limit. Personal communities do not count. The count reads the communities that the account owns now: a
 * transfer out frees a place, a transfer in takes one. The administrators of the instance (the accounts of
 * `COMMUNITY_RESERVED_NAMES_OWNERS`, with a verified address, ADR 0036) have no limit.
 */
final class OwnedCommunities
{
    public const int DEFAULT_MAX = 10;

    /**
     * The limit of the instance. Only an explicit 0 means no limit: an absent, empty or wrong value (not a whole number
     * of 0 or more) gives the default
     */
    public static function max(): int
    {
        $value = config('communities.max_owned');
        if (is_int($value)) {
            return $value >= 0 ? $value : self::DEFAULT_MAX;
        }

        return is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1 ? (int) trim($value) : self::DEFAULT_MAX;
    }

    /**
     * The shared communities that the account owns now
     */
    public static function sharedCount(User $user): int
    {
        return $user->ownedCommunities()->where('visibility', '!=', KnowiiCommunityVisibility::Personal->value)->count();
    }

    /**
     * Whether the account may not own one more shared community
     */
    public static function reached(User $user): bool
    {
        $max = self::max();

        return $max > 0 && ! ReservedCommunityNames::canBeUsedBy($user) && self::sharedCount($user) >= $max;
    }

    /**
     * The words of a refused create, for the account itself. Null while the account may create one more
     */
    public static function messageFor(User $user): ?string
    {
        return self::reached($user) ? 'You own '.self::communities().', which is the most that one account can own here.' : null;
    }

    /**
     * The words of a refused transfer to a member who owns the most communities already
     */
    public static function transferMessage(): string
    {
        return 'This member owns '.self::communities().', which is the most that one account can own here.';
    }

    private static function communities(): string
    {
        $max = self::max();

        return $max.' '.($max === 1 ? 'community' : 'communities');
    }
}
