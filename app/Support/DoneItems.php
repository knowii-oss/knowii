<?php

namespace App\Support;

use App\Models\LessonProgress;
use App\Models\ProgramMark;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a member did: the one writer of `lesson_progress` and of `program_marks` (#1864, ADR 0085, point 10). A lesson goes to
 * the first table, every other item to the second one, so an item has one state for every program. Each change also writes, or
 * takes back, the day of completion of the programs that hold the item.
 *
 * The caller checks what the person may mark. To take back asks nothing: the rows are the person's own.
 */
final class DoneItems
{
    /**
     * Mark these items as done. An item that is done already keeps its date. An item that somebody deleted meanwhile is left
     * out
     *
     * @param  DoableItems  $items  The caller holds the programs of the steps of web addresses and of the results of stages
     *                              (ProgramLocks), so these stay
     * @return DoableItems The ones that are done now
     */
    public static function add(User $user, int $communityId, DoableItems $items): DoableItems
    {
        return DB::transaction(static function () use ($user, $communityId, $items): DoableItems {
            ProgramLocks::member($user, $communityId);
            $programs = ProgramLocks::startedWith($user, $items);
            [$left, $spaceOfLesson] = ProgramLocks::items($items);

            $at = now()->startOfSecond();
            $owner = ['user_id' => $user->id, 'community_id' => $communityId];
            if ($left->lessons !== []) {
                LessonProgress::query()->insertOrIgnore(array_map(static fn (int $id): array => [
                    ...$owner, 'space_id' => $spaceOfLesson[$id], 'page_id' => $id, 'completed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                ], $left->lessons));
            }
            foreach ($left->marks as $column => $ids) {
                ProgramMark::query()->insertOrIgnore(array_map(static fn (int $id): array => [...$owner, $column => $id, 'marked_at' => $at], $ids));
            }
            ProgramCompletion::settle($user, $programs, $at);

            return $left;
        }, ProgramLocks::ATTEMPTS);
    }

    /**
     * Take back these items: the person's own rows, also for an item that is closed for them now
     */
    public static function remove(User $user, int $communityId, DoableItems $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        DB::transaction(static function () use ($user, $communityId, $items): void {
            ProgramLocks::member($user, $communityId);
            $programs = ProgramLocks::startedWith($user, $items);
            $lessons = LessonProgress::query()->where('user_id', $user->id)->whereIn('page_id', $items->lessons);
            $marks = ProgramMark::query()->where('user_id', $user->id)->where(static function (Builder $mark) use ($items): void {
                $mark->whereRaw('false');
                foreach ($items->marks as $column => $ids) {
                    $mark->orWhereIn($column, $ids);
                }
            });
            /** @var Collection<int, string> $moments */
            $moments = (clone $lessons)->toBase()->pluck('completed_at')->merge((clone $marks)->toBase()->pluck('marked_at'))->unique()->values();

            $lessons->delete();
            $marks->delete();
            ProgramCompletion::takeBack($user, $programs, array_values($moments->all()));
        }, ProgramLocks::ATTEMPTS);
    }
}
