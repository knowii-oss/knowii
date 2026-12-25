<?php

namespace App\Http\Resources;

use App\Constants;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiReportReason;
use App\Models\Comment;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Support\DirectMessageWindow;
use App\Support\Excerpt;
use App\Support\ModerationCases;
use App\Support\ReportableItems;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A moderation case, for the people who may decide on it only (#1394, slice R2a of the reports design): the item, its
 * author, the copy, the reports and the decision. The reporter of an item reads ReportResource; the author reads the
 * decisions about their content with the cut of slice R2b. The controller checks ModerationCasePolicy::view first.
 *
 * A line of the queue holds the excerpt of the copy, the number of reports and their reasons, never a reporter. With the
 * large fields (one case): the whole copy, the item as it is now, for a direct message the earlier messages of the two
 * people of the report while the case is open (App\Support\DirectMessageWindow), each report with its reporter, and the
 * earlier decisions on the same item that the reader may read. The text of a direct message (the excerpt, the copy, the
 * item now and the window) reaches a token only with `messages:read` too: without it, these fields are null. The author,
 * the space, the person who decided and the reports must be loaded with it.
 *
 * WARNING: aligned with moderationCaseSchema (report.schema.ts)
 *
 * @mixin ModerationCase
 */
class ModerationCaseResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var ModerationCase $case */
        $case = $this->resource;
        $reader = $request->user();
        $reader = $reader instanceof User ? $reader : null;
        // The text of a direct message reaches a token only with `messages:read` too
        $withText = DirectMessageWindow::textReaches($case, $reader);

        $line = [
            'cuid' => $case->cuid,
            'item_kind' => $case->item_kind,
            // The item can be gone: the cuid stays (of the user for a profile)
            'item_cuid' => $case->item_cuid,
            'source' => $case->source,
            'status' => $case->status,
            // Null for a profile, a direct message, and an item whose space is gone
            'space' => $case->space !== null ? ['cuid' => $case->space->cuid, 'slug' => $case->space->slug, 'name' => $case->space->name] : null,
            // Null for a deleted account and a resource without a curator
            'author' => $case->author?->toResource(AuthorResource::class),
            'content_title' => $case->content_title,
            // The copy is cleared when the case closes without a decision
            'excerpt' => $withText && $case->content_copy !== null ? Excerpt::of($case->content_copy, Constants::MODERATION_CASE_EXCERPT_LENGTH) : null,
            'reports_count' => $case->reports_count ?? $case->reports->count(),
            'reasons' => self::reasonsOf($case),
            // The words of the result, as the reporter reads them ("Open", "Kept", "Removed", "No longer there", ...): the
            // screens show them as they come
            'result' => $case->resultForReporter()->label(),
            'content_action' => $case->content_action,
            'member_removed' => $case->member_removed,
            'ground' => $case->ground,
            'note' => $case->note,
            'decided_by' => $case->decider?->toResource(AuthorResource::class),
            'decided_at' => $case->decided_at,
            'closed_at' => $case->closed_at,
            'created_at' => $case->created_at,
        ];

        if (! $this->serializeLargeFields) {
            return $line;
        }

        return [
            ...$line,
            'content_copy' => $withText ? $case->content_copy : null,
            'content_copied_at' => $case->content_copied_at,
            // The operator holds the case while a complaint or a request of an authority is open (design 4.1, point 4)
            'held' => $case->held_at !== null,
            // The reader may also remove the author from the community with the decision
            'can_remove_member' => $reader instanceof User && ModerationCases::mayRemoveAuthor($reader, $case),
            // "Next open report": the oldest other open case that the reader may decide on, or null
            'next_case_cuid' => $reader instanceof User ? ModerationCases::nextOpenCase($reader, $case) : null,
            'current' => self::currentItem($case, $reader, $withText),
            // A direct message: the earlier messages of the people of the report while the case is open (section 5.3 of the
            // reports design)
            'context' => $withText ? DirectMessageWindow::of($case) : null,
            'reports' => $case->reports->sortBy([['created_at', 'asc'], ['id', 'asc']])->values()
                ->map(static fn (Report $report) => $report->toResource(ModerationCaseReportResource::class))->all(),
            'earlier_decisions' => $reader !== null ? self::earlierDecisions($case, $reader) : [],
        ];
    }

    /**
     * The reasons of the reports of the case, each once, in the order of the list of reasons
     *
     * @return list<string>
     */
    private static function reasonsOf(ModerationCase $case): array
    {
        $present = $case->reports->map(static fn (Report $report): string => $report->reason->value)->all();

        return array_values(array_map(
            static fn (KnowiiReportReason $reason): string => $reason->value,
            array_filter(KnowiiReportReason::cases(), static fn (KnowiiReportReason $reason): bool => in_array($reason->value, $present, true)),
        ));
    }

    /**
     * The item as it is now, or null when it is gone (or is not a member's profile any more). `changed` says whether it
     * changed since the copy, with the rule of a report after "Keep" (ADR 0081, point 14). A direct message has no address:
     * no route lets the team open a conversation (decision 10 of the reports design).
     *
     * An event that its host put back to draft is read by its host, the owner and the admins only (EventPolicy::view): a
     * moderator who decides on its case gets the copy of the report, and not the title, the text, the address or a change of
     * the draft.
     *
     * `replies_count` is the number of the comments of a post or of the replies of a comment, which "Also delete the
     * comments (N)" and "Also delete the replies (N)" name; null for the other kinds.
     *
     * @return array{is_marker: bool, title: ?string, copy: ?string, changed: bool, url: ?string, replies_count: ?int}|null
     */
    private static function currentItem(ModerationCase $case, ?User $reader, bool $withText): ?array
    {
        $item = ReportableItems::find($case->community, $case->item_kind, $case->item_cuid);
        if ($item === null) {
            return null;
        }

        if ($item->model instanceof Event && ! Gate::forUser($reader)->allows('view', $item->model)) {
            return ['is_marker' => false, 'title' => null, 'copy' => null, 'changed' => false, 'url' => null, 'replies_count' => null];
        }

        return [
            'is_marker' => $item->isMarker,
            'title' => $item->isMarker ? null : $item->title,
            'copy' => $item->isMarker || ! $withText ? null : $item->copy,
            'changed' => ! $item->isMarker && $case->content_copy !== null && $case->content_copied_at !== null
                && $item->changedSince($case->content_title, $case->content_copy, $case->content_copied_at),
            'url' => $item->pageUrl,
            'replies_count' => match (true) {
                $item->model instanceof Post => $item->model->comments()->count(),
                $item->model instanceof Comment => $item->model->replies()->count(),
                default => null,
            },
        ];
    }

    /**
     * The decided cases of the same item that the reader may read, newest first
     *
     * @return list<array{cuid: string, result: string, content_action: ?KnowiiModerationContentAction, member_removed: bool, ground: ?KnowiiModerationGround, note: ?string, decided_by: ?AuthorResource, decided_at: ?Carbon}>
     */
    private static function earlierDecisions(ModerationCase $case, User $reader): array
    {
        return array_values(ModerationCase::query()
            ->decidableBy($reader, $case->community)
            ->where('item_kind', $case->item_kind->value)
            ->where('item_cuid', $case->item_cuid)
            ->where('status', KnowiiModerationCaseStatus::Decided->value)
            ->whereKeyNot($case->id)
            ->with('decider')
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (ModerationCase $earlier): array => [
                'cuid' => $earlier->cuid,
                'result' => $earlier->resultForReporter()->label(),
                'content_action' => $earlier->content_action,
                'member_removed' => $earlier->member_removed,
                'ground' => $earlier->ground,
                'note' => $earlier->note,
                'decided_by' => $earlier->decider?->toResource(AuthorResource::class),
                'decided_at' => $earlier->decided_at,
            ])
            ->all());
    }
}
