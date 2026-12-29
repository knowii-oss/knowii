<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The administrators of the instance (ADR 0036, ADR 0090): the accounts of `COMMUNITY_RESERVED_NAMES_OWNERS`, with a verified
 * address. They give a reserved name to a community, own as many communities as they want
 * (ADR 0077), and give a plan by hand (#1910).
 */
final class InstanceAdministrators
{
    public static function has(?User $user): bool
    {
        return $user !== null && $user->hasVerifiedEmail() && in_array(mb_strtolower($user->email), self::addresses(), true);
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorize(User $user): void
    {
        if (! self::has($user)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @return list<string>
     */
    private static function addresses(): array
    {
        /** @var list<string>|null $addresses */
        $addresses = config('communities.reserved_names_owners');

        return array_values(array_map(mb_strtolower(...), array_filter($addresses ?? [], static fn (string $address): bool => trim($address) !== '')));
    }
}
