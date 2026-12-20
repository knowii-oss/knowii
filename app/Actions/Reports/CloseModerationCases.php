<?php

namespace App\Actions\Reports;

use App\Contracts\Reports\ClosesModerationCases;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiReportItemKind;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Models\Community;
use App\Models\ModerationCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The close of the open cases that nobody can decide on any more (#1394, ADR 0081), a step of `retention:prune`. This
 * slice closes the cases whose item went (decision 18 of the reports design); slice R2b adds the cases that nobody may
 * decide and the cases that waited too long (decision 25).
 *
 * One nightly step sees every way an item goes: a delete by its author or the team, a marker, a cascade of a space, of a
 * post or of an account. Until then the case stays open, and the queue reads the item as it is. The people who may decide
 * on the closed cases get one live update per community.
 */
class CloseModerationCases implements ClosesModerationCases
{
    /**
     * The cases closed in one step: the select and the update work on this many rows at most
     */
    public const int CHUNK = 500;

    /**
     * The kinds whose item becomes a marker (`deleted_at`): a deleted post, comment or message that other people answered
     */
    private const array MARKER_TABLES = [
        'post' => 'posts',
        'comment' => 'comments',
        'chat_message' => 'chat_messages',
        'direct_message' => 'chat_messages',
    ];

    final public function closeGone(bool $dryRun = false): int
    {
        $query = ModerationCase::query()
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->where(function (Builder $gone): void {
                foreach (KnowiiReportItemKind::cases() as $kind) {
                    $column = $kind->column();
                    $gone->orWhere(function (Builder $ofKind) use ($kind, $column): void {
                        $ofKind->where('item_kind', $kind->value)->where(function (Builder $item) use ($kind, $column): void {
                            $item->whereNull($column);
                            $table = self::MARKER_TABLES[$kind->value] ?? null;
                            if ($table !== null) {
                                $item->orWhereExists(fn (QueryBuilder $marker) => $marker->select(DB::raw(1))->from($table)
                                    ->whereColumn("{$table}.id", "moderation_cases.{$column}")->whereNotNull("{$table}.deleted_at"));
                            }
                        });
                    });
                }
            });

        if ($dryRun) {
            return $query->count();
        }

        // The ids of the closed cases of each community, for the live update after the close
        $closedIds = [];
        $closed = 0;
        $query->select(['id', 'community_id'])->chunkById(self::CHUNK, function (Collection $cases) use (&$closedIds, &$closed): void {
            // The copy goes with the close: a text that its author deleted does not outlive it without a decision
            $closed += ModerationCase::query()
                ->whereKey($cases->modelKeys())
                ->where('status', KnowiiModerationCaseStatus::Open->value)
                ->toBase()
                ->update([
                    'status' => KnowiiModerationCaseStatus::Gone->value,
                    'closed_at' => now(),
                    'content_title' => null,
                    'content_copy' => null,
                    'updated_at' => now(),
                ]);
            foreach ($cases as $case) {
                $closedIds[$case->community_id][] = $case->id;
            }
        });

        // One live update per community, to the people who may decide on at least one of its closed cases: the team of the
        // community is read once
        foreach ($closedIds as $communityId => $ids) {
            $community = Community::query()->find($communityId);
            $event = $community !== null ? ModerationCasesChanged::forCaseIds($community, $ids) : null;
            if ($event !== null) {
                event($event);
            }
        }

        return $closed;
    }
}
