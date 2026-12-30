<?php

namespace App\Support;

use App\Enums\KnowiiPageKind;
use App\Models\Page;
use App\Models\Quiz;
use App\Models\QuizResult;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Who reads the comments of a lesson with a quiz (#1440, ADR 0097). The comments can give the answers of a quiz away, so a quiz
 * that gives a grade keeps them for the members who answered it once, and for the people who manage the pages. One attempt is
 * enough: its review shows the right answers. A quiz without a pass mark is a self-check, and keeps nothing.
 *
 * It is one part of `PagePolicy::viewComments`, which also asks for the access to the space. The answers are read again each
 * time: other questions delete the results of the members (SaveQuiz), and a lesson can get a quiz later.
 */
final class LessonCommentAccess
{
    public static function isOpenFor(?User $user, Page $page): bool
    {
        if ($user === null) {
            return self::gradedQuizzes([$page->id]) === [];
        }

        return self::closedAmong([[$user, $page]]) === [];
    }

    /**
     * The pairs of a person and a page whose comments this person does not read because of a quiz, with the keys of key(). A
     * fixed number of queries for the quizzes, the results and the roles, whatever the number of pairs. The pages need their
     * space and its community, and the persons their communities
     *
     * @param  list<array{0: User, 1: Page}>  $pairs
     * @return array<string, true>
     */
    public static function closedAmong(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }
        $quizzes = self::gradedQuizzes(array_values(array_unique(array_map(static fn (array $pair): int => $pair[1]->id, $pairs))));
        if ($quizzes === []) {
            return [];
        }

        $answered = QuizResult::query()
            ->whereIntegerInRaw('quiz_id', array_values($quizzes))
            ->whereIntegerInRaw('user_id', array_values(array_unique(array_map(static fn (array $pair): int => $pair[0]->id, $pairs))))
            ->get(['user_id', 'quiz_id'])
            ->mapWithKeys(static fn (QuizResult $result): array => [$result->user_id.':'.$result->quiz_id => true]);

        // Who did not open the comments with an attempt: their role decides
        $others = array_values(array_filter($pairs, static fn (array $pair): bool => isset($quizzes[$pair[1]->id]) && ! self::hasOpened($pair[0], $pair[1], $answered->has($pair[0]->id.':'.$quizzes[$pair[1]->id]))));
        if ($others === []) {
            return [];
        }
        $communities = [];
        $userIds = [];
        foreach ($others as [$user, $page]) {
            $communities[$page->space->community_id] = $page->space->community;
            $userIds[$user->id] = $user->id;
        }

        return CommunityRoles::withKnownAdminsIn($communities, array_values($userIds), static function () use ($others): array {
            $closed = [];
            // The right is the one on the space: it is asked once for a person and a space, whatever the number of its lessons (#123)
            $manages = [];
            foreach ($others as [$user, $page]) {
                if (! ($manages[self::key($user->id, $page->space_id)] ??= Gate::forUser($user)->allows('managePages', $page->space))) {
                    $closed[self::key($user->id, $page->id)] = true;
                }
            }

            return $closed;
        });
    }

    /**
     * The lessons and pages of these spaces whose comments the person reads, by id: `PagePolicy::viewComments` for a set, for the search
     * (#123). It names what is open, so a page that it does not know stays closed. A fixed number of queries
     *
     * @param  Collection<int, Space>  $readable  The spaces that the person reads (ReadableSpaces), by id, with their community
     * @return list<int>
     */
    public static function openIn(User $reader, Collection $readable): array
    {
        $holders = $readable->filter(static fn (Space $space): bool => $space->type->holdsPages())->keys()->all();
        /** @var array<int, int> $pages  The space of each page */
        $pages = $holders === [] ? [] : Page::query()->toBase()->whereIn('space_id', $holders)->where('kind', KnowiiPageKind::Page)->pluck('space_id', 'id')->all();

        $pairs = [];
        foreach (array_keys(self::gradedQuizzes(array_keys($pages))) as $id) {
            $page = (new Page)->forceFill(['id' => $id, 'space_id' => $pages[$id]]);
            $pairs[] = [$reader, $page->setRelation('space', $readable->get($pages[$id]))];
        }
        $closed = self::closedAmong($pairs);

        return array_values(array_filter(array_keys($pages), static fn (int $id): bool => ! isset($closed[self::key($reader->id, $id)])));
    }

    public static function key(int $userId, int $pageId): string
    {
        return $userId.':'.$pageId;
    }

    /**
     * A result stays when its member leaves the community: it opens nothing then
     */
    private static function hasOpened(User $user, Page $page, bool $hasAnswered): bool
    {
        return $hasAnswered && $user->belongsToCommunity($page->space->community);
    }

    /**
     * The quizzes that give a grade, by the id of their page
     *
     * @param  list<int>  $pageIds  The numbers go into the query itself: a community can have more lessons than a query can have values
     * @return array<int, int>
     */
    private static function gradedQuizzes(array $pageIds): array
    {
        /** @var Collection<int, Quiz> $quizzes */
        $quizzes = Quiz::query()->whereIntegerInRaw('page_id', $pageIds)->where('pass_mark', '>', 0)->get(['id', 'page_id']);

        return $quizzes->mapWithKeys(static fn (Quiz $quiz): array => [$quiz->page_id => $quiz->id])->all();
    }
}
