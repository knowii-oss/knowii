<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;

/**
 * The account of the page (`auth.user` of the shared page data, ADR 0005), for the member themself: the own shape of
 * UserResource (with the change of the email address that waits, #1706, ADR 0058) without the profile (the page has
 * `userProfile`), and the two values that the setup of the second factor reads. `two_factor_enabled`: a secret exists,
 * also before its confirmation (the setup form shows the confirmation step); `two_factor_confirmed_at`: the time of the
 * confirmation. WARNING: aligned with currentUserSchema (user.schema.ts) and the keys of tests/Feature/SharedPageDataTest.php
 *
 * @mixin User
 */
final class PageAccountResource extends UserResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = parent::toArray($request);
        unset($account['profile']);

        return [
            ...$account,
            'two_factor_enabled' => Features::enabled(Features::twoFactorAuthentication()) && $this->two_factor_secret !== null,
            'two_factor_confirmed_at' => $this->two_factor_confirmed_at,
        ];
    }
}
