<?php

namespace App\Contracts\Pages;

use App\Models\Community;
use App\Models\Page;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Makes lessons and pages free previews, and takes that back (#1881, ADR 0086)
 */
interface SetsFreePreviews
{
    public function set(User $user, Page $page, bool $isFree): void;

    /**
     * Several at once, also of several spaces: all changes are stored, or none
     *
     * @param  array<mixed>  $input  `pages`: the `cuid` of each page, with its mark
     * @return Collection<int, Page> The pages as they are now, in the order of the request, with their space
     */
    public function setMany(User $user, Community $community, array $input): Collection;
}
