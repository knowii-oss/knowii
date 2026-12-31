<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The most shared communities that one account owns on the instance (ADR 0077): `COMMUNITY_MAX_OWNED`, 10 by default,
 * 0 for no limit. Personal communities do not count. The count reads the communities that the account owns now: a
 * transfer out frees a place, a transfer in takes one. The administrators of the instance
 * (InstanceAdministrators, ADR 0036) have no limit.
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
        return self::shared($user)->count();
    }

    /**
     * The shared communities that the account owns now, by name (2 before 10), for the page that deletes the account (#1910, ADR 0024): they go with it,
     * for every member. `asked` is the member who can still say yes to the question to become the owner
     *
     * @return list<array{cuid: string, name: string, slug: string, member_count: int, asked: ?string}>
     */
    public static function listOf(User $user): array
    {
        $asked = OwnershipOffers::askedBy($user);

        return array_values(self::shared($user)->withCount('users')->orderBy('id')->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(static fn (Community $community): array => [
                'cuid' => $community->cuid,
                'name' => $community->name,
                'slug' => $community->slug,
                // The owner has no row among the members
                'member_count' => ($community->users_count ?? 0) + 1,
                'asked' => $asked[$community->id] ?? null,
            ])->all());
    }

    /**
     * Whether the account owns a shared community that is not one of these
     *
     * @param  array<array-key, string>  $cuids
     */
    public static function hasOtherThan(User $user, array $cuids): bool
    {
        return self::shared($user)->whereNotIn('cuid', $cuids)->exists();
    }

    /**
     * @return Builder<Community>
     */
    private static function shared(User $user): Builder
    {
        return Community::query()->where('owner_id', $user->id)->where('visibility', '!=', KnowiiCommunityVisibility::Personal->value);
    }

    /**
     * Whether the account may not own one more shared community
     */
    public static function reached(User $user): bool
    {
        $max = self::maxOf($user);

        return $max !== null && self::sharedCount($user) >= $max;
    }

    /**
     * The most shared communities that this account can own, or null without a limit
     */
    public static function maxOf(User $user): ?int
    {
        $max = self::max();

        return $max === 0 || InstanceAdministrators::has($user) ? null : $max;
    }

    /**
     * The words of a refused create, for the account itself. Null while the account may create one more
     */
    public static function messageFor(User $user): ?string
    {
        return self::reached($user) ? 'You own '.self::communities().', which is the most that one account can own here.' : null;
    }

    /**
     * The most communities, with the word after the number
     */
    private static function communities(): string
    {
        $max = self::max();

        return $max.' '.($max === 1 ? 'community' : 'communities');
    }
}
