<?php

namespace App\Contracts\Auth;

use App\Models\User;

interface SendsMagicLinks
{
    /**
     * Email a sign-in link when an account has this address. Says nothing about whether it exists.
     *
     * @param  array<mixed>  $input
     * @param  string|null  $landing  The page of a community that the person was reading (Landing::fromSession()), kept
     *                                beside the link for the life of the link (#1612, ADR 0057). It counts when the link is
     *                                used, and only for a member of that community. Null: none
     */
    public function send(array $input, ?string $landing = null): void;

    /**
     * Email a link that confirms a sensitive action of a signed-in account (ADR 0078), in the request: the answer tells what
     * happened. One link a minute and a few a day per account, counted apart from the sign-in links: MagicLinks::PROOF_SENT,
     * MagicLinks::PROOF_TOO_SOON or MagicLinks::PROOF_DAILY_CAP
     */
    public function sendProof(User $user): string;
}
