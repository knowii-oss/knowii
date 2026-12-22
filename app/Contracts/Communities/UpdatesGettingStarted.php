<?php

namespace App\Contracts\Communities;

use App\Models\Community;
use App\Models\User;
use App\Support\GettingStartedCard;

interface UpdatesGettingStarted
{
    /**
     * The member hides, shows again or finishes their "Getting started" card in the community (#1398, ADR 0083).
     *
     * @param  array<mixed>  $input
     */
    public function update(User $user, Community $community, array $input): GettingStartedCard;

    /**
     * The card that a page shows to the member, or null. A page load that finds every step of an open card done finishes
     * the card, and shows it one last time (#1398, design 3.18.3).
     */
    public function showOnPage(User $user, Community $community): ?GettingStartedCard;
}
