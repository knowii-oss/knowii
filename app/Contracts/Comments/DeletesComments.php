<?php

namespace App\Contracts\Comments;

use App\Models\Comment;
use App\Models\ModerationCase;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface DeletesComments
{
    /**
     * Delete a comment (#1565, ADR 0050). Input: `delete_replies` (boolean, moderators only), `ground` and
     * `note` for the comment of another person only (#1394): the author reads them in their statement.
     *
     * @param  array<mixed>  $input
     * @return Comment|null The marker that stays for the replies of other people, or null when the comment is gone
     */
    public function delete(User $user, Comment $comment, array $input = []): ?Comment;

    /**
     * The team removes the comment through its decision on the open case of that comment (#1394): the person must be
     * able to decide on the case, which holds the rule and the note. The marker rule of delete() holds.
     *
     * @throws AuthorizationException for another comment, a case that is not open, or a person who may not decide on it
     */
    public function removeByDecision(User $user, Comment $comment, ModerationCase $case, bool $withReplies = false): void;
}
