<?php

namespace App\Actions\Reports;

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationSource;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\RemovalReason;
use App\Support\ReportableItem;
use App\Support\ReportableItems;
use App\Support\RightOfNow;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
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
 * author make no case. The host of an event can change after a report: a person of the team who deletes an event with an open
 * case about another person decides that case, also when the event is theirs now (openCaseDecidedByDelete()).
 */
final class TeamRemovals
{
    public const string NOT_YOURS_MESSAGE = 'You cannot remove this :kind. Ask a person of the team who can delete content.';

    public const string MEMBER_NOT_YOURS_MESSAGE = 'Only a person of the team who can delete content removes a member because of what they wrote or their profile.';

    /**
     * A deadlock starts the transaction again, this many times in all: a removal, a decision, a report and the delete of
     * one's own content can lock the same case and the same item at the same moment
     */
    public const int ATTEMPTS = 3;

    /**
     * A removal with a rule is a decision: the person must be able to decide on this item (ModerationCasePolicy), whether a
     * case is open or not. The actions ask it before their first log line; remove() asks it again on the locked case. For a
     * resource and an event, the policy of the delete is this rule: see assertMayRemove().
     *
     * @throws BusinessException
     */
    public static function assertMayDecide(User $user, Community $community, KnowiiReportItemKind $kind, int $authorId, ?int $spaceId): void
    {
        $case = new ModerationCase(['community_id' => $community->id, 'item_kind' => $kind, 'author_id' => $authorId, 'space_id' => $spaceId]);
        if (! Gate::forUser($user)->allows('decide', $case)) {
            throw self::notYours($kind);
        }
    }

    /**
     * Records the decision and applies the removal in one transaction: both happen, or none. The case is locked first, as a
     * decision in the queue does, then the item: of two removals at once, the second one finds the item gone.
     *
     * The removal gets the item that was read under the lock, never an older model: after a deadlock the transaction runs
     * again, and a model that the first attempt changed would hide its changes from the second one.
     *
     * @template TItem of Post|Comment|ChatMessage|CommunityResource|Event|User
     * @template TResult
     *
     * @param  TItem  $item
     * @param  Closure(TItem, ModerationCase): TResult  $apply  The removal itself, inside the transaction, with the decided case
     * @return TResult
     */
    public static function remove(
        User $user,
        Community $community,
        KnowiiReportItemKind $kind,
        Post|Comment|ChatMessage|CommunityResource|Event|User $item,
        RemovalReason $reason,
        KnowiiModerationContentAction $action,
        bool $memberRemoved,
        Closure $apply,
    ) {
        return DB::transaction(static function () use ($user, $community, $kind, $item, $reason, $action, $memberRemoved, $apply) {
            // The community before the membership, as every action that locks memberships. A removal of a member takes the lock of an
            // accepted invitation and of an invite link: nobody comes in until the block is there (#1486). Every other removal waits for a
            // change of a right, and has the rights of now (RightOfNow)
            $community = $memberRemoved
                ? Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail()
                : RightOfNow::hold($community);
            $user = RightOfNow::person($user);
            $case = self::openCase($community, $kind, $item->cuid);
            $locked = self::lockedItem($community, $kind, $item->cuid);
            // A first report can arrive before the item is locked
            $case ??= self::openCase($community, $kind, $item->cuid);

            // The host of an event can change after a report: a case that the delete does not decide stays as it is, and the
            // delete makes a case of its own, about the host of today. The open one closes when the night finds no event
            if ($case !== null && $locked->model instanceof Event && ! self::isDecidedByDelete($user, $case)) {
                $case = null;
            }

            if ($case !== null) {
                self::assertMayRemove($user, $case, $locked);
                // Read before the decision: the case was in the queue of these people
                $changed = ModerationCasesChanged::forCases($community, [$case]);
                ModerationDecisions::save($case, $user, $action, $memberRemoved, $reason);
                if ($changed !== null) {
                    event($changed);
                }
            } else {
                $case = self::newCase($community, $locked);
                self::assertMayRemove($user, $case, $locked);
                ModerationDecisions::save($case, $user, $action, $memberRemoved, $reason);
            }

            /** @var TItem $model The kind finds a model of the class of the item */
            $model = $locked->model;

            return $apply($model, $case);
        }, self::ATTEMPTS);
    }

    /**
     * The open case about another person that the delete of this event by this user decides, or null. It is read without a
     * lock: remove() reads it again under its own. A person without the right to delete content gets null before any read of
     * the cases.
     */
    public static function openCaseDecidedByDelete(User $user, Event $event): ?ModerationCase
    {
        if (! CommunityRoles::allows($user, $event->community, KnowiiModeratorPermission::DeleteContent)) {
            return null;
        }
        $case = self::openCases($event->community, KnowiiReportItemKind::Event, $event->cuid)->first();

        return $case !== null && self::isDecidedByDelete($user, $case) ? $case : null;
    }

    /**
     * Whether the delete of an event by this user decides this open case of the event: the author of the case reads the rule,
     * and the user may decide on it (ModerationCasePolicy::decideByDelete). Nobody ranks above themself, so the case is never
     * about this user. A case about a deleted account has no reader: the delete does not decide it
     */
    private static function isDecidedByDelete(User $user, ModerationCase $case): bool
    {
        return $case->author_id !== null && Gate::forUser($user)->allows('decideByDelete', $case);
    }

    /**
     * The right, read again under the lock. For a resource and an event, the policy of the delete is the one place of the
     * rule (CommunityResourcePolicy::delete, EventPolicy::delete): a change of who deletes the item of another person is a
     * change of that policy only. For an event, it is the rule of ModerationCasePolicy::decide while the author of the case
     * is the host of today; after a change of the host, remove() asks ModerationCasePolicy::decideByDelete too.
     */
    private static function assertMayRemove(User $user, ModerationCase $case, ReportableItem $item): void
    {
        $gate = Gate::forUser($user);
        $allowed = $item->model instanceof CommunityResource || $item->model instanceof Event
            ? $gate->allows('delete', $item->model)
            : $gate->allows('decide', $case);
        if (! $allowed) {
            throw self::notYours($item->kind);
        }
    }

    private static function notYours(KnowiiReportItemKind $kind): BusinessException
    {
        return new BusinessException($kind === KnowiiReportItemKind::Profile
            ? self::MEMBER_NOT_YOURS_MESSAGE
            : str_replace(':kind', $kind->label(), self::NOT_YOURS_MESSAGE));
    }

    private static function openCase(Community $community, KnowiiReportItemKind $kind, string $itemCuid): ?ModerationCase
    {
        return self::openCases($community, $kind, $itemCuid)->lockForUpdate()->first();
    }

    /**
     * The open case of an item: one at most
     *
     * @return Builder<ModerationCase>
     */
    private static function openCases(Community $community, KnowiiReportItemKind $kind, string $itemCuid): Builder
    {
        return ModerationCase::query()
            ->where('community_id', $community->id)
            ->where('item_kind', $kind->value)
            ->where('item_cuid', $itemCuid)
            ->where('status', KnowiiModerationCaseStatus::Open->value);
    }

    /**
     * The item as it is now, with its row locked until the end of the transaction
     *
     * @throws ModelNotFoundException for an item that went
     * @throws AuthorizationException for an item that became a marker
     */
    private static function lockedItem(Community $community, KnowiiReportItemKind $kind, string $itemCuid): ReportableItem
    {
        $item = ReportableItems::lock($community, $kind, $itemCuid)
            ?? throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$itemCuid]);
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
