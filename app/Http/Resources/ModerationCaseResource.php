<?php

namespace App\Http\Resources;

use App\Constants;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiReportReason;
use App\Models\ModerationCase;
use App\Models\Report;
use App\Models\User;
use App\Support\Excerpt;
use App\Support\ReportableItems;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * A moderation case, for the people who may decide on it only (#1394, slice R2a of the reports design): the item, its
 * author, the copy, the reports and the decision. The reporter of an item reads ReportResource; the author reads the
 * decisions about their content with the cut of slice R2b. The controller checks ModerationCasePolicy::view first.
 *
 * A line of the queue holds the excerpt of the copy, the number of reports and their reasons, never a reporter. With the
 * large fields (one case): the whole copy, the item as it is now, each report with its reporter, and the earlier decisions
 * on the same item that the reader may read. The author, the space, the person who decided and the reports must be loaded
 * with it.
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
            'excerpt' => $case->content_copy !== null ? Excerpt::of($case->content_copy, Constants::MODERATION_CASE_EXCERPT_LENGTH) : null,
            'reports_count' => $case->reports_count ?? $case->reports->count(),
            'reasons' => self::reasonsOf($case),
            'content_action' => $case->content_action,
            'member_removed' => $case->member_removed,
            'ground' => $case->ground,
            'note' => $case->note,
            'decided_by' => $case->decidedBy?->toResource(AuthorResource::class),
            'decided_at' => $case->decided_at,
            'closed_at' => $case->closed_at,
            'created_at' => $case->created_at,
        ];

        if (! $this->serializeLargeFields) {
            return $line;
        }

        $reader = $request->user();

        return [
            ...$line,
            'content_copy' => $case->content_copy,
            'content_copied_at' => $case->content_copied_at,
            'current' => self::currentItem($case),
            'reports' => $case->reports->sortBy([['created_at', 'asc'], ['id', 'asc']])->values()
                ->map(static fn (Report $report) => $report->toResource(ModerationCaseReportResource::class))->all(),
            'earlier_decisions' => $reader instanceof User ? self::earlierDecisions($case, $reader) : [],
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
     * changed since the copy, with the rule of a report after "Keep" (ADR 0081, point 14)
     *
     * @return array{is_marker: bool, title: ?string, copy: ?string, changed: bool, url: string}|null
     */
    private static function currentItem(ModerationCase $case): ?array
    {
        $item = ReportableItems::find($case->community, $case->item_kind, $case->item_cuid);
        if ($item === null) {
            return null;
        }

        return [
            'is_marker' => $item->isMarker,
            'title' => $item->isMarker ? null : $item->title,
            'copy' => $item->isMarker ? null : $item->copy,
            'changed' => ! $item->isMarker && $case->content_copy !== null && $case->content_copied_at !== null
                && $item->changedSince($case->content_title, $case->content_copy, $case->content_copied_at),
            'url' => $item->pageUrl,
        ];
    }

    /**
     * The decided cases of the same item that the reader may read, newest first
     *
     * @return list<array{cuid: string, content_action: ?KnowiiModerationContentAction, member_removed: bool, ground: ?KnowiiModerationGround, note: ?string, decided_by: ?AuthorResource, decided_at: ?Carbon}>
     */
    private static function earlierDecisions(ModerationCase $case, User $reader): array
    {
        return array_values(ModerationCase::query()
            ->decidableBy($reader, $case->community)
            ->where('item_kind', $case->item_kind->value)
            ->where('item_cuid', $case->item_cuid)
            ->where('status', KnowiiModerationCaseStatus::Decided->value)
            ->whereKeyNot($case->id)
            ->with('decidedBy')
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (ModerationCase $earlier): array => [
                'cuid' => $earlier->cuid,
                'content_action' => $earlier->content_action,
                'member_removed' => $earlier->member_removed,
                'ground' => $earlier->ground,
                'note' => $earlier->note,
                'decided_by' => $earlier->decidedBy?->toResource(AuthorResource::class),
                'decided_at' => $earlier->decided_at,
            ])
            ->all());
    }
}
