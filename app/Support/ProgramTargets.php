<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What a person can add to a program (#1863, ADR 0085): the pages and the lessons that they read themselves. The picker and
 * the save of a path take the spaces from here, so the picker offers nothing that a save refuses.
 *
 * Everything starts from the spaces that the person reads. A space that they do not read is in no list, in no number and in
 * no error, and a course that they do not read takes the same queries as one that does not exist.
 */
final class ProgramTargets
{
    /**
     * The words of a text for a person who reads it: the marks of Markdown that stand alone are none. With the text of the
     * page in the database, so a course of many lessons loads no text
     */
    private const string WORDS = "regexp_count(pages.body, '\\S*[[:alnum:]]\\S*')";

    /**
     * The page spaces and the courses of the community that the person reads, by id
     *
     * @return Collection<int, Space>
     */
    public static function spaces(User $user, Community $community): Collection
    {
        $types = array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => $type->holdsPages());
        $spaces = Space::query()->where('community_id', $community->id)->whereIn('type', $types)->get();
        $spaces->each(static fn (Space $space) => $space->setRelation('community', $community));

        return ReadableSpaces::among($user, $spaces);
    }

    /**
     * The courses and the pages whose title has this text, the ones that start with it first. Without a text: the courses,
     * and the pages that changed last; the lessons are in their courses then.
     *
     * @return array{courses: Collection<int, Space>, pages: Collection<int, Page>} At most MAX_PROGRAM_TARGETS together
     */
    public static function search(User $user, Community $community, ?string $search): array
    {
        $spaces = self::spaces($user, $community);

        $courses = $spaces->where('type', KnowiiSpaceType::Course)
            ->filter(static fn (Space $space): bool => $search === null || mb_stripos($space->name, $search) !== false)
            ->sortBy(static fn (Space $space): array => [$search !== null && mb_stripos($space->name, $search) !== 0, mb_strtolower($space->name), $space->id])
            ->take(Constants::MAX_PROGRAM_TARGET_COURSES);
        self::countLessons($courses);

        $like = $search === null ? null : addcslashes($search, '%_\\');
        $pages = Page::query()
            ->where('kind', KnowiiPageKind::Page)
            ->whereIn('space_id', ($like === null ? $spaces->where('type', KnowiiSpaceType::Pages) : $spaces)->modelKeys())
            ->when($like === null, static fn (Builder $query) => $query->orderByDesc('updated_at'))
            ->when($like !== null, static fn (Builder $query) => $query->whereRaw('title ILIKE ?', ['%'.$like.'%'])->orderByRaw('title ILIKE ? DESC', [$like.'%'])->orderBy('title'))
            ->orderBy('id')
            ->limit(Constants::MAX_PROGRAM_TARGETS - $courses->count());

        return ['courses' => $courses->values(), 'pages' => self::measured($pages, $spaces)];
    }

    /**
     * A course with its sections and its lessons (`pages`), in their order
     *
     * @throws ModelNotFoundException<Space> The same for a course that the person does not read, a space that is not a course and a cuid of nothing
     */
    public static function course(User $user, Community $community, string $cuid): Space
    {
        $spaces = self::spaces($user, $community);
        $course = $spaces->where('type', KnowiiSpaceType::Course)->firstWhere('cuid', $cuid);
        if ($course === null) {
            throw (new ModelNotFoundException)->setModel(Space::class, [$cuid]);
        }

        return $course->setRelation('pages', self::measured(Page::query()->where('space_id', $course->id)->orderBy('position')->orderBy('id'), $spaces));
    }

    /**
     * The minutes to read a page, from its text. Null for a page with a video: the text says nothing of its time
     */
    public static function minutes(Page $page): ?int
    {
        $words = $page->getAttribute('words');

        return $page->video_url !== null || ! is_numeric($words) ? null : max(1, (int) ceil($words / Constants::READING_WORDS_PER_MINUTE));
    }

    /**
     * The pages of the query, with their words counted and their space, and without their text
     *
     * @param  Builder<Page>  $pages
     * @param  Collection<int, Space>  $spaces  By id
     * @return Collection<int, Page>
     */
    private static function measured(Builder $pages, Collection $spaces): Collection
    {
        // The limit is inside: the words of the other pages are not counted
        return Page::query()
            ->fromSub($pages->select([...Page::LIST_COLUMNS, 'body']), 'pages')
            ->select(Page::LIST_COLUMNS)
            ->selectRaw(self::WORDS.' AS words')
            ->get()
            ->each(static fn (Page $page) => $page->setRelation('space', $spaces[$page->space_id]));
    }

    /**
     * @param  Collection<int, Space>  $courses
     */
    private static function countLessons(Collection $courses): void
    {
        $counts = Page::query()->toBase()->whereIn('space_id', $courses->modelKeys())->where('kind', KnowiiPageKind::Page)
            ->groupBy('space_id')->selectRaw('space_id, count(*) AS lessons')->pluck('lessons', 'space_id');
        $courses->each(static fn (Space $course) => $course->setAttribute('lessons_count', $counts->get($course->id, 0)));
    }
}
