<?php

namespace App\Actions\Reports;

use App\Constants;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Reports\ClosesModerationCases;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiReportItemKind;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Models\ModerationCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The close of the open cases that nobody can decide on any more (#1394, ADR 0081), steps of `retention:prune`: the cases
 * whose item went (decision 18 of the reports design, `gone`), and the cases that nobody may decide or that waited too long
 * (decision 25, `not_decided`). The copy goes with the close. A case that the operator holds stays open, with its copy.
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
        $query = self::openAndNotHeld()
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

        return self::close($query, KnowiiModerationCaseStatus::Gone, $dryRun);
    }

    /**
     * The owner of the community holds "delete content", reads every space and ranks above every other person, so a case
     * that nobody may decide is a case about the owner: its author became the owner after the report, or the owner is the
     * host of today of its event
     */
    final public function closeNotDecided(bool $dryRun = false): int
    {
        $query = self::openAndNotHeld()
            ->where(static function (Builder $unreachable): void {
                $unreachable->where('moderation_cases.created_at', '<', now()->subDays(Constants::MODERATION_CASE_MAX_OPEN_DAYS))
                    ->orWhereExists(static fn (QueryBuilder $owner) => $owner->select(DB::raw(1))->from('communities')
                        ->whereColumn('communities.id', 'moderation_cases.community_id')
                        ->whereColumn('communities.owner_id', 'moderation_cases.author_id'))
                    ->orWhereExists(static fn (QueryBuilder $owner) => $owner->select(DB::raw(1))->from('communities')
                        ->join('events', 'events.host_id', '=', 'communities.owner_id')
                        ->whereColumn('communities.id', 'moderation_cases.community_id')
                        ->whereColumn('events.id', 'moderation_cases.event_id'));
            });

        return self::close($query, KnowiiModerationCaseStatus::NotDecided, $dryRun);
    }

    /**
     * @return Builder<ModerationCase>
     */
    private static function openAndNotHeld(): Builder
    {
        return ModerationCase::query()
            ->where('moderation_cases.status', KnowiiModerationCaseStatus::Open->value)
            ->whereNull('moderation_cases.held_at');
    }

    /**
     * Closes the cases of the query with the state, without their copy, and tells the people who may decide on them (the
     * rule of a case does not read its state)
     *
     * @param  Builder<ModerationCase>  $query
     */
    private static function close(Builder $query, KnowiiModerationCaseStatus $status, bool $dryRun): int
    {
        if ($dryRun) {
            return $query->count();
        }

        // The ids of the closed cases, for the live update after the close
        $closedIds = [];
        $closed = 0;
        $query->select(['moderation_cases.id', 'moderation_cases.community_id'])->chunkById(self::CHUNK, function (Collection $cases) use ($status, &$closedIds, &$closed): void {
            // The copy goes with the close: a text that went, or that nobody decided on, does not outlive it
            $closed += ModerationCase::query()
                ->whereKey($cases->modelKeys())
                ->where('status', KnowiiModerationCaseStatus::Open->value)
                ->whereNull('held_at')
                ->toBase()
                ->update([
                    'status' => $status->value,
                    'closed_at' => now(),
                    'content_title' => null,
                    'content_copy' => null,
                    'content_copied_at' => null,
                    'updated_at' => now(),
                ]);
            $ids = array_values($cases->map(static fn (ModerationCase $case): int => $case->id)->all());
            array_push($closedIds, ...$ids);
            // Each reporter reads the result (#1480). A case that a decision closed at the same moment has its own message
            app(Notifies::class)->notifyModeration($ids);
        }, 'moderation_cases.id', 'id');

        // One live update per community, to the people who may decide on at least one of its closed cases, read for all
        // the communities at once
        foreach (ModerationCasesChanged::forCasesOfAnyCommunity($closedIds) as $event) {
            event($event);
        }

        return $closed;
    }
}
