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
     * The letters of the scripts that write no space between two words: Thai, Lao, Burmese, Khmer, Japanese and Chinese
     */
    private const string LETTERS_WITHOUT_SPACES = "regexp_count(pages.body, '[\u0E01-\u0EDF\u1000-\u109F\u1780-\u17FF\u3040-\u30FF\u3400-\u4DBF\u4E00-\u9FFF]')";

    /**
     * The page spaces and the courses of the community that the person reads, by id
     *
     * @return Collection<int, Space>
     */
    public static function spaces(User $user, Community $community): Collection
    {
        return self::readable($user, $community, array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => $type->holdsPages()));
    }

    /**
     * @param  array<KnowiiSpaceType>  $types
     * @return Collection<int, Space>
     */
    private static function readable(User $user, Community $community, array $types): Collection
    {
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
     * What is behind an address of the community, by its slugs: a page or a lesson, or a course for the address of a space.
     * Nothing for the address of another space that the person reads: only its web address can be a step.
     *
     * @return array{courses: Collection<int, Space>, pages: Collection<int, Page>}
     *
     * @throws ModelNotFoundException<Page> The same for what the person does not read and for what does not exist
     */
    public static function at(User $user, Community $community, string $spaceSlug, ?string $pageSlug): array
    {
        $spaces = self::readable($user, $community, KnowiiSpaceType::cases());
        $space = $spaces->firstWhere('slug', $spaceSlug);
        if ($pageSlug !== null) {
            // With a space that is not there, the same query finds nothing
            $pages = self::measured(Page::query()->where('kind', KnowiiPageKind::Page)->where('space_id', $space->id ?? 0)->where('slug', $pageSlug), $spaces);

            return $pages->isEmpty() ? throw (new ModelNotFoundException)->setModel(Page::class) : ['courses' => new Collection, 'pages' => $pages];
        }

        if ($space === null) {
            throw (new ModelNotFoundException)->setModel(Page::class);
        }
        $courses = $space->type === KnowiiSpaceType::Course ? new Collection([$space]) : new Collection;
        self::countLessons($courses);

        return ['courses' => $courses, 'pages' => new Collection];
    }

    /**
     * The minutes to read a page, from its text. Null when the text does not say it: a page with a video, and a text in a
     * script without spaces, whose words cannot be counted
     */
    public static function minutes(Page $page): ?int
    {
        $words = $page->getAttribute('words');
        $letters = $page->getAttribute('letters_without_spaces');

        return $page->video_url !== null || ! is_numeric($words) || (is_numeric($letters) && $letters > $words) ? null : max(1, (int) ceil($words / Constants::READING_WORDS_PER_MINUTE));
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
            ->selectRaw(self::LETTERS_WITHOUT_SPACES.' AS letters_without_spaces')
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
