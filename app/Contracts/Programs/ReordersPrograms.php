<?php

namespace App\Contracts\Programs;

use App\Models\Community;
use App\Models\User;

interface ReordersPrograms
{
    /**
     * Set the order of the programs of a community (#1868)
     *
     * @param  array<mixed>  $input  `programs`: the cuid of every program that is not archived, exactly once
     */
    public function reorder(User $user, Community $community, array $input): void;
}
