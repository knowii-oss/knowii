<?php

namespace App\Http\Resources;

use App\Models\Report;
use App\Support\ReportResultText;
use Illuminate\Http\Request;

/**
 * A report, for the person who sent it only (#1394, ADR 0081): the item, the reason, their own text, and the result for
 * the item. Never another reporter, the number of reports, the rule, the note or who decided. The case and the community
 * must be loaded with it.
 *
 * WARNING: aligned with reportSchema (report.schema.ts)
 *
 * @mixin Report
 */
class ReportResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Report $report */
        $report = $this->resource;
        $case = $report->moderationCase;

        return [
            'cuid' => $report->cuid,
            'community' => [
                'cuid' => $report->community->cuid,
                'slug' => $report->community->slug,
                'name' => $report->community->name,
            ],
            // post, comment, chat_message, direct_message, resource or profile, and the cuid of the item (of the user for a
            // profile). The item can be gone: the cuid stays
            'item_kind' => $case->item_kind,
            'item_cuid' => $case->item_cuid,
            'reason' => $report->reason,
            'text' => $report->text,
            'good_faith' => $report->good_faith,
            // open, removed, kept, gone, not_decided, removed_from_community (a profile) or kept_member_removed
            'result' => $case->resultForReporter(),
            // The words of the result, as the screens show them: "Kept, and the author was removed from the community"
            'result_label' => $case->resultForReporter()->label(),
            // Who decided, or why nobody did, and how to contest (#1480); null while the case is open
            'result_text' => ReportResultText::of($case),
            // The address of the item while the reporter can read it, else null (ReportableItems::attachUrls())
            'item_url' => $report->itemUrl,
            'created_at' => $report->created_at,
        ];
    }
}
