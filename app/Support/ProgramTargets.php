<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramStepType;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\ResourceCapture;
use App\Models\Space;
use App\Models\User;
use App\Support\MarkdownVideos\VideoEmbedRenderer;
use App\Support\Rooms\RoomSessions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What a person can add to a program (#1863, #1865, ADR 0085): the courses, the lessons, the pages, the events, the resources
 * and the spaces that they read themselves, each by the reading rule of its kind. The picker and the save of a path both ask
 * here, so the picker offers nothing that a save refuses.
 *
 * Everything starts from the spaces that the person reads. A space that they do not read is in no list, in no number and in
 * no error, and what they do not read takes the same queries as what does not exist.
 *
 * @phpstan-type ProgramTargetsFound array{courses: Collection<int, Space>, pages: Collection<int, Page>, events: Collection<int, Event>, resources: Collection<int, CommunityResource>, spaces: Collection<int, Space>}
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
     * Whether a page has a video: the one of the lesson, or one in its text. It asks the HTML that the reader of the page gets, so
     * the two always agree (#1206)
     */
    private const string HAS_VIDEO = "(pages.video_url IS NOT NULL OR strpos(pages.body_html, '".VideoEmbedRenderer::START."') > 0)";

    /**
     * Whether the credential of the person can read things of this kind: a personal API token needs the ability of the read of
     * the kind itself (KnowiiProgramStepType::readAbility), and a session has them all. The one rule for what a token gets of
     * a target: the steps of a program, the picker, the save and the marks all ask here
     */
    public static function canRead(User $user, KnowiiProgramStepType $type): bool
    {
        $ability = $type->readAbility();

        return $ability === null || InvitationGrants::tokenAllows($user, $ability);
    }

    /**
     * Every space of the community that the person reads, by id. Not a link space: its address is a step of its own
     *
     * @return Collection<int, Space>
     */
    private static function spaces(User $user, Community $community): Collection
    {
        $spaces = Space::query()->where('community_id', $community->id)->where('type', '!=', KnowiiSpaceType::Link)->get();
        $spaces->each(static fn (Space $space) => $space->setRelation('community', $community));

        return ReadableSpaces::among($user, $spaces);
    }

    /**
     * The spaces of these types. Nothing without the ability to read what is in them
     *
     * @param  Collection<int, Space>  $spaces
     * @param  list<KnowiiSpaceType>  $types
     * @return Collection<int, Space>
     */
    private static function of(User $user, KnowiiProgramStepType $ability, Collection $spaces, array $types): Collection
    {
        return self::canRead($user, $ability) ? $spaces->filter(static fn (Space $space): bool => in_array($space->type, $types, true)) : new Collection;
    }

    /**
     * The courses that this person can make a program from (CreatesProgramFromCourse): they read them, and the lessons fit in a
     * program. Their number, and the first one by its name. Null without one
     *
     * WARNING: aligned with CourseForProgram (program.schema.ts)
     *
     * @return array{count: int, name: string, slug: string}|null
     */
    public static function courseForProgram(User $user, Community $community): ?array
    {
        $courses = self::withName(self::of($user, KnowiiProgramStepType::Course, self::spaces($user, $community), [KnowiiSpaceType::Course]), null);
        if ($courses->isEmpty()) {
            return null;
        }
        $fit = Page::query()->toBase()->whereIn('space_id', $courses->modelKeys())->where('kind', KnowiiPageKind::Page)
            ->groupBy('space_id')->havingRaw('count(*) <= ?', [Constants::MAX_STEPS_PER_PROGRAM])->pluck('space_id')->all();
        $courses = $courses->filter(static fn (Space $course): bool => in_array($course->id, $fit, true));
        $first = $courses->first();

        return $first === null ? null : ['count' => $courses->count(), 'name' => $first->name, 'slug' => $first->slug];
    }

    /**
     * What the person asks for by its cuid, for the save of a path. Each row is locked against a delete until the steps are
     * written, in the order of ProgramLocks: the spaces, the pages, the events, the resources, each by id. A target that the
     * person cannot read is not in the answer, and takes the queries of one that does not exist
     *
     * @param  array<string, list<string>>  $cuids  By the type of the target, as the body of a path has it
     * @return array<string, Collection<string, Page>|Collection<string, Space>|Collection<string, Event>|Collection<string, CommunityResource>> By the type, then by cuid
     */
    public static function named(User $user, Community $community, array $cuids): array
    {
        if ($cuids === []) {
            return [];
        }
        $spaces = self::spaces($user, $community);
        $asked = static fn (KnowiiProgramStepType $type): array => $cuids[$type->value] ?? [];
        [$page, $course, $event, $resource, $space] = [KnowiiProgramStepType::Page, KnowiiProgramStepType::Course, KnowiiProgramStepType::Event, KnowiiProgramStepType::Resource, KnowiiProgramStepType::Space];

        $found = [];
        if ($asked($course) !== [] || $asked($space) !== []) {
            $courses = self::of($user, $course, $spaces, [KnowiiSpaceType::Course])->whereIn('cuid', $asked($course));
            $whole = self::of($user, $space, $spaces, self::wholeSpaces())->whereIn('cuid', $asked($space));
            $there = Space::query()->whereKey([...$courses->modelKeys(), ...$whole->modelKeys()])->orderBy('id')->lock('for key share')->pluck('id')->all();
            $found[$course->value] = $courses->whereIn('id', $there)->keyBy('cuid');
            $found[$space->value] = $whole->whereIn('id', $there)->keyBy('cuid');
        }
        if ($asked($page) !== []) {
            $found[$page->value] = Page::query()->select(Page::LIST_COLUMNS)->whereIn('space_id', self::of($user, $page, $spaces, self::withPages())->modelKeys())
                ->whereIn('cuid', $asked($page))->orderBy('id')->lock('for key share')->get()->keyBy('cuid');
        }
        if ($asked($event) !== []) {
            $found[$event->value] = Event::query()->whereIn('space_id', self::of($user, $event, $spaces, [KnowiiSpaceType::Events])->modelKeys())->visibleTo($user, $community)
                ->whereIn('cuid', $asked($event))->orderBy('id')->lock('for key share')->get()->keyBy('cuid');
        }
        if ($asked($resource) !== []) {
            $found[$resource->value] = CommunityResource::query()->whereIn('space_id', self::of($user, $resource, $spaces, [KnowiiSpaceType::Resources])->modelKeys())
                ->whereIn('cuid', $asked($resource))->orderBy('id')->lock('for key share')->get()->keyBy('cuid');
        }

        return $found;
    }

    /**
     * @return list<KnowiiSpaceType>
     */
    private static function withPages(): array
    {
        return array_values(array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => $type->holdsPages()));
    }

    /**
     * The types of a space that is a step as a whole. A course is one too, with its own word
     *
     * @return list<KnowiiSpaceType>
     */
    private static function wholeSpaces(): array
    {
        return array_values(array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => $type !== KnowiiSpaceType::Course && $type !== KnowiiSpaceType::Link));
    }

    /**
     * What has this text in its title, the ones that start with it first: the courses, the pages, the events, the resources
     * and the spaces. Without a text: the courses, the pages that changed last, the next events, the newest resources and the
     * spaces; the lessons are in their courses then. A cancelled event is not offered: nobody can do it
     *
     * @return ProgramTargetsFound The courses and the pages are at most MAX_PROGRAM_TARGETS together
     */
    public static function search(User $user, Community $community, ?string $search): array
    {
        $spaces = self::spaces($user, $community);
        $courses = self::withName(self::of($user, KnowiiProgramStepType::Course, $spaces, [KnowiiSpaceType::Course]), $search)->take(Constants::MAX_PROGRAM_TARGET_COURSES);
        self::countLessons($courses);

        $like = $search === null ? null : addcslashes($search, '%_\\');
        $pages = Page::query()
            ->where('kind', KnowiiPageKind::Page)
            ->whereIn('space_id', self::of($user, KnowiiProgramStepType::Page, $spaces, $like === null ? [KnowiiSpaceType::Pages] : self::withPages())->modelKeys())
            ->when($like === null, static fn (Builder $query) => $query->orderByDesc('updated_at'))
            ->when($like !== null, static fn (Builder $query) => $query->whereRaw('title ILIKE ?', ['%'.$like.'%'])->orderByRaw('title ILIKE ? DESC', [$like.'%'])->orderBy('title'))
            ->orderBy('id')
            ->limit(Constants::MAX_PROGRAM_TARGETS - $courses->count());

        $now = now();
        $events = self::eventsOf($user, $community, $spaces)->where('state', '!=', KnowiiEventState::Cancelled)
            ->when($like !== null, static fn (Builder $query) => $query->whereRaw('title ILIKE ?', ['%'.$like.'%'])->orderByRaw('title ILIKE ? DESC', [$like.'%']))
            // The next one first, then the one that was last
            ->orderByRaw('ends_at >= ? DESC', [$now])->orderByRaw('CASE WHEN ends_at >= ? THEN starts_at END', [$now])->orderByDesc('starts_at')->orderBy('id')
            ->limit(Constants::MAX_PROGRAM_TARGETS_OF_A_KIND);
        $resources = self::resourcesOf($user, $spaces)
            ->when($like === null, static fn (Builder $query) => $query->orderByDesc('created_at'))
            ->when($like !== null, static fn (Builder $query) => $query->whereRaw('name ILIKE ?', ['%'.$like.'%'])->orderByRaw('name ILIKE ? DESC', [$like.'%'])->orderBy('name'))
            ->orderBy('id')
            ->limit(Constants::MAX_PROGRAM_TARGETS_OF_A_KIND);

        return [
            'courses' => $courses->values(),
            'pages' => self::measured($pages, $spaces),
            'events' => self::inSpaces(self::found($events, $community), $spaces),
            'resources' => self::inSpaces($resources->get(), $spaces),
            'spaces' => self::withName(self::of($user, KnowiiProgramStepType::Space, $spaces, self::wholeSpaces()), $search)->take(Constants::MAX_PROGRAM_TARGETS_OF_A_KIND)->values(),
        ];
    }

    /**
     * The spaces with this text in their name, the ones that start with it first
     *
     * @param  Collection<int, Space>  $spaces
     * @return Collection<int, Space>
     */
    private static function withName(Collection $spaces, ?string $search): Collection
    {
        return $spaces
            ->filter(static fn (Space $space): bool => $search === null || mb_stripos($space->name, $search) !== false)
            ->sortBy(static fn (Space $space): array => [$search !== null && mb_stripos($space->name, $search) !== 0, mb_strtolower($space->name), $space->id]);
    }

    /**
     * The events that the person can see: a draft for its host, the owner and the admins only
     *
     * @param  Collection<int, Space>  $spaces
     * @return Builder<Event>
     */
    private static function eventsOf(User $user, Community $community, Collection $spaces): Builder
    {
        return Event::query()->with('replay')->whereIn('space_id', self::of($user, KnowiiProgramStepType::Event, $spaces, [KnowiiSpaceType::Events])->modelKeys())->visibleTo($user, $community);
    }

    /**
     * These events, with what says whether a replay comes
     *
     * @param  Builder<Event>  $events
     * @return Collection<int, Event>
     */
    private static function found(Builder $events, Community $community): Collection
    {
        $found = $events->get()->each(static fn (Event $event): Event => $event->setRelation('community', $community));
        RoomSessions::preload($found);

        return $found;
    }

    /**
     * The resources that the person reads, with the time of their saved copy
     *
     * @param  Collection<int, Space>  $spaces
     * @return Builder<CommunityResource>
     */
    private static function resourcesOf(User $user, Collection $spaces): Builder
    {
        return CommunityResource::query()->whereIn('space_id', self::of($user, KnowiiProgramStepType::Resource, $spaces, [KnowiiSpaceType::Resources])->modelKeys())
            ->select('community_resources.*')
            ->addSelect(['reading_time' => ResourceCapture::query()->select('reading_time')->whereColumn('community_resource_id', 'community_resources.id')->limit(1)]);
    }

    /**
     * @template T of Event|CommunityResource
     *
     * @param  Collection<int, T>  $items
     * @param  Collection<int, Space>  $spaces  By id
     * @return Collection<int, T>
     */
    private static function inSpaces(Collection $items, Collection $spaces): Collection
    {
        return $items->each(static fn (Event|CommunityResource $item) => $item->setRelation('space', $spaces[$item->space_id]));
    }

    /**
     * A course with its sections and its lessons (`pages`), in their order
     *
     * @throws ModelNotFoundException<Space> The same for a course that the person does not read, a space that is not a course and a cuid of nothing
     */
    public static function course(User $user, Community $community, string $cuid): Space
    {
        $spaces = self::spaces($user, $community);
        $course = self::of($user, KnowiiProgramStepType::Course, $spaces, [KnowiiSpaceType::Course])->firstWhere('cuid', $cuid);
        if ($course === null) {
            throw (new ModelNotFoundException)->setModel(Space::class, [$cuid]);
        }

        return $course->setRelation('pages', self::measured(Page::query()->where('space_id', $course->id)->orderBy('position')->orderBy('id'), $spaces));
    }

    /**
     * The sections of a course with their lessons, in their order. The lessons before the first section heading are in a
     * section without a title; a section without a lesson has nothing to add, so it is not in the list
     *
     * @param  Space  $course  As `course` gives it
     * @return list<array{title: string|null, lessons: non-empty-list<Page>}>
     */
    public static function sections(Space $course): array
    {
        $sections = [];
        $title = null;
        $lessons = [];
        // An end after the last page closes the last section
        foreach ([...$course->pages, null] as $page) {
            if ($page !== null && ! $page->isSection()) {
                $lessons[] = $page;

                continue;
            }
            if ($lessons !== []) {
                $sections[] = ['title' => $title, 'lessons' => $lessons];
            }
            $title = $page?->title;
            $lessons = [];
        }

        return $sections;
    }

    /**
     * What is behind an address of the community, by its slugs: a page or a lesson, an event, a resource, a course or another
     * space
     *
     * @param  array{page: string|null, event: string|null, resource: string|null}  $item  The slug of the item. None: the space itself
     * @return ProgramTargetsFound With one item
     *
     * @throws ModelNotFoundException<Page> The same for what the person does not read and for what does not exist
     */
    public static function at(User $user, Community $community, string $spaceSlug, array $item): array
    {
        $spaces = self::spaces($user, $community);
        $space = $spaces->firstWhere('slug', $spaceSlug);
        // With a space that is not there, the same query finds nothing
        $in = new Collection($space === null ? [] : [$space->id => $space]);
        $found = ['courses' => new Collection, 'pages' => new Collection, 'events' => new Collection, 'resources' => new Collection, 'spaces' => new Collection];

        if ($item['page'] !== null) {
            $found['pages'] = self::measured(Page::query()->where('kind', KnowiiPageKind::Page)->whereIn('space_id', self::of($user, KnowiiProgramStepType::Page, $in, self::withPages())->modelKeys())->where('slug', $item['page']), $spaces);
        } elseif ($item['event'] !== null) {
            $found['events'] = self::inSpaces(self::found(self::eventsOf($user, $community, $in)->where('slug', $item['event']), $community), $spaces);
        } elseif ($item['resource'] !== null) {
            $found['resources'] = self::inSpaces(self::resourcesOf($user, $in)->where('slug', $item['resource'])->get(), $spaces);
        } else {
            $found['courses'] = self::of($user, KnowiiProgramStepType::Course, $in, [KnowiiSpaceType::Course]);
            $found['spaces'] = self::of($user, KnowiiProgramStepType::Space, $in, self::wholeSpaces());
            self::countLessons($found['courses']);
        }
        if (array_all($found, static fn (Collection $of): bool => $of->isEmpty())) {
            throw (new ModelNotFoundException)->setModel(Page::class);
        }

        return ['courses' => $found['courses']->values(), 'pages' => $found['pages'], 'events' => $found['events'], 'resources' => $found['resources'], 'spaces' => $found['spaces']->values()];
    }

    /**
     * The minutes to read a page, from its text. Null when the text does not say it: a page with a video of its own or in its text, and a text in a
     * script without spaces, whose words cannot be counted
     */
    public static function minutes(Page $page): ?int
    {
        $words = $page->getAttribute('words');
        $letters = $page->getAttribute('letters_without_spaces');

        return $page->getAttribute('has_video') !== false || ! is_numeric($words) || (is_numeric($letters) && $letters > $words) ? null : max(1, (int) ceil($words / Constants::READING_WORDS_PER_MINUTE));
    }

    /**
     * How long an event lasts. Null for one of more than a day, which no step holds
     */
    public static function minutesOfEvent(Event $event): ?int
    {
        $minutes = max(1, (int) round($event->starts_at->diffInMinutes($event->ends_at)));

        return $minutes > Constants::MAX_PROGRAM_STEP_MINUTES ? null : $minutes;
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
            ->fromSub($pages->select([...Page::LIST_COLUMNS, 'body', 'body_html']), 'pages')
            ->select(Page::LIST_COLUMNS)
            ->selectRaw(self::WORDS.' AS words')
            ->selectRaw(self::LETTERS_WITHOUT_SPACES.' AS letters_without_spaces')
            ->selectRaw(self::HAS_VIDEO.' AS has_video')
            ->get()
            ->each(static fn (Page $page) => $page->setRelation('space', $spaces[$page->space_id]));
    }

    /**
     * @param  Collection<int, Space>  $courses
     */
    private static function countLessons(Collection $courses): void
    {
        if ($courses->isEmpty()) {
            return;
        }
        // The minutes as `minutes` gives them for one page. None for the course when one of its lessons says none
        $counts = Page::query()->toBase()->whereIn('space_id', $courses->modelKeys())->where('kind', KnowiiPageKind::Page)
            ->groupBy('space_id')->selectRaw('space_id, count(*) AS lessons')
            ->selectRaw('CASE WHEN bool_and(NOT '.self::HAS_VIDEO.' AND '.self::LETTERS_WITHOUT_SPACES.' <= '.self::WORDS.') THEN sum(greatest(1, ceil('.self::WORDS.'::numeric / ?))) END AS minutes', [Constants::READING_WORDS_PER_MINUTE])
            ->get()->keyBy('space_id');
        $courses->each(static function (Space $course) use ($counts): void {
            $count = $counts->get($course->id);
            $course->setAttribute('lessons_count', $count->lessons ?? 0);
            $course->setAttribute('lessons_minutes', $count?->minutes);
        });
    }
}
