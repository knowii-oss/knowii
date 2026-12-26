<?php

namespace App\Contracts\Pages;

use App\Models\Page;
use App\Models\User;

/**
 * Makes a lesson or a page a free preview, or takes it back (#1881, ADR 0086)
 */
interface SetsFreePreviews
{
    public function set(User $user, Page $page, bool $isFree): void;
}
