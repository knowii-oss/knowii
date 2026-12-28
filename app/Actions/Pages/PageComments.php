<?php

namespace App\Actions\Pages;

use App\Exceptions\BusinessException;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Support\LessonCommentAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * The refusals of the comments of a lesson or of a page (#1440, ADR 0097), before the rules of the comments themselves
 * (CommentPolicy, PagePolicy::comment), in this order:
 *
 * 1. A section heading has no comments, and a person who cannot read the space learns nothing: the answer of a page that does
 *    not exist (404). A free preview opens the lesson only, never its comments. On the API, `SpaceAccess` answers before.
 * 2. A quiz that gives a grade comes first (403, LessonCommentAccess).
 * 3. A person who is not a member of the community is refused (403).
 * 4. When the comments are off, nobody adds one, nor a reaction (422). The ones that are there stay: their authors change and
 *    delete them.
 */
final class PageComments
{
    public const string QUIZ_MESSAGE = 'Answer the quiz first. The comments can give its answers away.';

    public const string NOT_A_MEMBER_MESSAGE = 'Only the members of the community comment a page';

    public const string FOR_MEMBERS_MESSAGE = 'The comments of this lesson are for the members who answered its quiz';

    public const string OFF_MESSAGE = 'Comments are off here.';

    /**
     * @throws ModelNotFoundException<Page>
     * @throws AuthorizationException
     */
    public static function assertReadable(?User $user, Page $page): void
    {
        if ($page->isSection() || ! Gate::forUser($user)->allows('view', $page->space)) {
            throw (new ModelNotFoundException)->setModel(Page::class, [$page->cuid]);
        }
        self::assertOpenFor($user, $page);
    }

    /**
     * @param  bool  $adds  whether the person adds something: a comment, a reply or a reaction
     *
     * @throws ModelNotFoundException<Page>
     * @throws AuthorizationException
     * @throws BusinessException
     */
    public static function assertAllowed(User $user, Page $page, bool $adds): void
    {
        self::assertReadable($user, $page);
        if (! $user->belongsToCommunity($page->space->community)) {
            throw new AuthorizationException(self::NOT_A_MEMBER_MESSAGE);
        }
        if ($adds) {
            self::assertOn($page->space, $page);
        }
    }

    /**
     * In the transaction that adds a comment, on the rows as they are now: a switch and a quiz that change at this moment wait
     * for the comment, and the comment waits for them. The space before the page, as UpdateSpace and SetFreePreview. Shared
     * locks: comments do not wait for each other
     *
     * @throws ModelNotFoundException<Page>
     * @throws AuthorizationException
     * @throws BusinessException
     */
    public static function assertStillAllowed(User $user, Page $page): void
    {
        $space = Space::query()->whereKey($page->space_id)->sharedLock()->firstOrFail(['id', 'comments_enabled']);
        $now = Page::query()->whereKey($page->id)->sharedLock()->firstOrFail(['id', 'comments_closed']);
        self::assertOn($space, $now);
        self::assertOpenFor($user, $page);
    }

    /**
     * @throws AuthorizationException
     */
    private static function assertOpenFor(?User $user, Page $page): void
    {
        if (LessonCommentAccess::isOpenFor($user, $page)) {
            return;
        }

        throw new AuthorizationException($user !== null && $user->belongsToCommunity($page->space->community) ? self::QUIZ_MESSAGE : self::FOR_MEMBERS_MESSAGE);
    }

    /**
     * @throws BusinessException
     */
    private static function assertOn(Space $space, Page $page): void
    {
        if (! $space->comments_enabled || $page->comments_closed) {
            throw new BusinessException(self::OFF_MESSAGE);
        }
    }
}
