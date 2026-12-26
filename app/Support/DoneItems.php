<?php

namespace App\Support;

use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\ProgramMark;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a member did: the one writer of `lesson_progress` and of `program_marks` (#1864, ADR 0085, point 10). A lesson goes to
 * the first table, a page and the step of a web address to the second one, so an item has one state for every program. Each
 * change also writes, or takes back, the day of completion of the programs that hold the item.
 *
 * The caller checks what the person may mark. To take back asks nothing: the rows are the person's own.
 */
final class DoneItems
{
    /**
     * Mark these items as done. An item that is done already keeps its date. A page that somebody deleted meanwhile is left
     * out
     *
     * @param  list<Page>  $lessons  Pages of a course space
     * @param  list<int>  $pageIds  Pages of another space
     * @param  list<int>  $stepIds  Steps of web addresses. The caller holds their programs (ProgramLocks), so they stay
     * @return list<int> The ids of the pages, lessons too, that are done now
     */
    public static function add(User $user, int $communityId, array $lessons, array $pageIds = [], array $stepIds = []): array
    {
        return DB::transaction(static function () use ($user, $communityId, $lessons, $pageIds, $stepIds): array {
            ProgramLocks::member($user, $communityId);
            $lessonIds = array_map(static fn (Page $lesson): int => $lesson->id, $lessons);
            $programs = ProgramLocks::startedWith($user, [...$lessonIds, ...$pageIds], $stepIds);
            $left = ProgramLocks::pages([...$lessonIds, ...$pageIds]);
            $lessons = array_values(array_filter($lessons, static fn (Page $lesson): bool => in_array($lesson->id, $left, true)));
            $pageIds = array_values(array_intersect($pageIds, $left));

            $at = now()->startOfSecond();
            $owner = ['user_id' => $user->id, 'community_id' => $communityId];
            if ($lessons !== []) {
                LessonProgress::query()->insertOrIgnore(array_map(static fn (Page $lesson): array => [
                    ...$owner, 'space_id' => $lesson->space_id, 'page_id' => $lesson->id, 'completed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                ], $lessons));
            }
            $marks = [
                ...array_map(static fn (int $id): array => [...$owner, 'page_id' => $id, 'program_step_id' => null, 'marked_at' => $at], $pageIds),
                ...array_map(static fn (int $id): array => [...$owner, 'page_id' => null, 'program_step_id' => $id, 'marked_at' => $at], $stepIds),
            ];
            if ($marks !== []) {
                ProgramMark::query()->insertOrIgnore($marks);
            }

            ProgramCompletion::settle($user, $programs, $at);

            return $left;
        }, ProgramLocks::ATTEMPTS);
    }

    /**
     * Take back these items: the person's own rows, also for a lesson or a page that is closed for them now
     *
     * @param  list<int>  $lessonIds
     * @param  list<int>  $pageIds
     * @param  list<int>  $stepIds
     */
    public static function remove(User $user, int $communityId, array $lessonIds, array $pageIds = [], array $stepIds = []): void
    {
        DB::transaction(static function () use ($user, $communityId, $lessonIds, $pageIds, $stepIds): void {
            ProgramLocks::member($user, $communityId);
            $programs = ProgramLocks::startedWith($user, [...$lessonIds, ...$pageIds], $stepIds);

            $lessons = LessonProgress::query()->where('user_id', $user->id)->whereIn('page_id', $lessonIds);
            $marks = ProgramMark::query()->where('user_id', $user->id)
                ->where(static fn ($mark) => $mark->whereIn('page_id', $pageIds)->orWhereIn('program_step_id', $stepIds));
            /** @var Collection<int, string> $moments */
            $moments = (clone $lessons)->toBase()->pluck('completed_at')->merge((clone $marks)->toBase()->pluck('marked_at'))->unique()->values();
            $lessons->delete();
            $marks->delete();

            ProgramCompletion::takeBack($user, $programs, array_values($moments->all()));
        }, ProgramLocks::ATTEMPTS);
    }
}
