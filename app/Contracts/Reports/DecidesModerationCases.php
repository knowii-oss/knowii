<?php

namespace App\Contracts\Reports;

use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;

interface DecidesModerationCases
{
    /**
     * A person of the team decides on an open case (#1394, slice R2b of the reports design): keep the item or remove it,
     * and remove its author from the community or not. Returns the decided case.
     *
     * The fields: content_action (kept, removed), delete_replies, remove_member, ground, note
     *
     * @param  array<mixed>  $input
     */
    public function decide(User $user, Community $community, ModerationCase $case, array $input): ModerationCase;
}
