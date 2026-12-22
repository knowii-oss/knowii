<?php

namespace App\Contracts\Posts;

use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface DeletesPosts
{
    /**
     * Delete a post (#1565, ADR 0050). Input: `delete_comments` (boolean, moderators only), `ground` and
     * `note` for the post of another person only (#1394): the author reads them in their statement.
     *
     * @param  array<mixed>  $input
     * @return Post|null The marker that stays for the comments of other people, or null when the post is gone
     */
    public function delete(User $user, Post $post, array $input = []): ?Post;

    /**
     * The team removes the post through its decision on the open case of that post (#1394): the person must be able to decide
     * on the case, which holds the rule and the note. The marker rule of delete() holds.
     *
     * @throws AuthorizationException for another post, a case that is not open, or a person who may not decide on it
     */
    public function removeByDecision(User $user, Post $post, ModerationCase $case, bool $withComments = false): void;
}
