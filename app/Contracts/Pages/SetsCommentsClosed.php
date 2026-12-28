<?php

namespace App\Contracts\Pages;

use App\Exceptions\BusinessException;
use App\Models\Page;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface SetsCommentsClosed
{
    /**
     * Turn the comments of one lesson or page off, or on again (#1440). A repeat changes nothing
     *
     * @throws AuthorizationException
     * @throws BusinessException for a section heading
     */
    public function set(User $user, Page $page, bool $isClosed): void;
}
