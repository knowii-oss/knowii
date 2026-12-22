<?php

namespace App\Actions\Reports;

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationSource;
use App\Enums\KnowiiReportItemKind;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\RemovalReason;
use App\Support\ReportableItem;
use App\Support\ReportableItems;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A person of the team removes content, or a member because of what they wrote, outside the queue (#1394, slice R5 of the
 * reports design, decision 15). The removal makes a decided case with the source `team`, a copy of the item and its author,
 * so that the author reads a statement. When a report on the item is open, the removal decides that case instead: its
 * source stays `report`, and its reporters read the result.
 *
 * The delete actions call it for the content of another person only: one's own content, a marker and content without an
 * author make no case.
 */
final class TeamRemovals
{
    public const string NOT_YOURS_MESSAGE = 'You cannot remove this :kind. Ask a person of the team who can delete content.';

    public const string MEMBER_NOT_YOURS_MESSAGE = 'Only a person of the team who can delete content removes a member because of what they wrote or their profile.';

    /**
     * A deadlock with a decision in the queue starts the removal again, this many times in all
     */
    private const int ATTEMPTS = 3;

    /**
     * A removal with a rule is a decision: the person must be able to decide on this item (ModerationCasePolicy), whether a
     * case is open or not. The actions ask it before their first log line; remove() asks it again on the locked case.
     *
     * @throws BusinessException
     */
    public static function assertMayDecide(User $user, Community $community, KnowiiReportItemKind $kind, int $authorId, ?int $spaceId): void
    {
        self::assertMayDecideCase($user, new ModerationCase([
            'community_id' => $community->id, 'item_kind' => $kind, 'author_id' => $authorId, 'space_id' => $spaceId,
        ]), $kind);
    }

    /**
     * Records the decision and applies the removal in one transaction: both happen, or none. The case is locked first, as a
     * decision in the queue does, then the item: of two removals at once, the second one finds the item gone.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $apply  The removal itself, inside the transaction
     * @return TResult
     */
    public static function remove(
        User $user,
        Community $community,
        KnowiiReportItemKind $kind,
        string $itemCuid,
        RemovalReason $reason,
        KnowiiModerationContentAction $action,
        bool $memberRemoved,
        Closure $apply,
    ) {
        return DB::transaction(static function () use ($user, $community, $kind, $itemCuid, $reason, $action, $memberRemoved, $apply) {
            $case = self::openCase($community, $kind, $itemCuid);
            $item = self::lockedItem($community, $kind, $itemCuid);
            // A first report can arrive before the item is locked
            $case ??= self::openCase($community, $kind, $itemCuid);

            if ($case !== null) {
                self::assertMayDecideCase($user, $case, $kind);
                // Read before the decision: the case was in the queue of these people
                $changed = ModerationCasesChanged::forCases($community, [$case]);
                ModerationDecisions::save($case, $user, $action, $memberRemoved, $reason);
                if ($changed !== null) {
                    event($changed);
                }
            } else {
                $case = self::newCase($community, $item);
                self::assertMayDecideCase($user, $case, $kind);
                ModerationDecisions::save($case, $user, $action, $memberRemoved, $reason);
            }

            return $apply();
        }, self::ATTEMPTS);
    }

    private static function assertMayDecideCase(User $user, ModerationCase $case, KnowiiReportItemKind $kind): void
    {
        if (! Gate::forUser($user)->allows('decide', $case)) {
            throw new BusinessException($kind === KnowiiReportItemKind::Profile
                ? self::MEMBER_NOT_YOURS_MESSAGE
                : str_replace(':kind', $kind->label(), self::NOT_YOURS_MESSAGE));
        }
    }

    private static function openCase(Community $community, KnowiiReportItemKind $kind, string $itemCuid): ?ModerationCase
    {
        return ModerationCase::query()
            ->where('community_id', $community->id)
            ->where('item_kind', $kind->value)
            ->where('item_cuid', $itemCuid)
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->lockForUpdate()
            ->first();
    }

    /**
     * The item as it is now, with its row locked until the end of the transaction: the membership for a profile
     *
     * @throws ModelNotFoundException for an item that went
     * @throws AuthorizationException for an item that became a marker
     */
    private static function lockedItem(Community $community, KnowiiReportItemKind $kind, string $itemCuid): ReportableItem
    {
        $found = ReportableItems::find($community, $kind, $itemCuid);
        if ($found !== null) {
            $found->model instanceof User
                ? CommunityMember::query()->where('community_id', $community->id)->where('user_id', $found->model->id)->lockForUpdate()->first()
                : $found->model->newQuery()->whereKey($found->model->id)->lockForUpdate()->first();
        }

        $item = $found !== null ? ReportableItems::find($community, $kind, $itemCuid) : null;
        if ($item === null) {
            throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$itemCuid]);
        }
        if ($item->isMarker) {
            throw new AuthorizationException;
        }

        return $item;
    }

    /**
     * The case of a removal that no report started, with the copy and the author of this moment. It is written with its
     * decision: no open case is ever visible.
     */
    private static function newCase(Community $community, ReportableItem $item): ModerationCase
    {
        return new ModerationCase([
            'community_id' => $community->id,
            'item_kind' => $item->kind,
            ...$item->column(),
            'item_cuid' => $item->cuid(),
            'space_id' => $item->spaceId,
            'author_id' => $item->authorId,
            'source' => KnowiiModerationSource::Team,
            'content_title' => $item->copyTitle(),
            'content_copy' => $item->copy,
            'content_copied_at' => now(),
        ]);
    }
}
