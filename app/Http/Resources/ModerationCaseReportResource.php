<?php

namespace App\Http\Resources;

use App\Models\Report;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * A report as the people who may decide on its case read it (#1394, slice R2a of the reports design): who reported, the
 * reason and the text. An alternate view of Report (rules.md, rule 6): its reporter reads ReportResource, and the author of
 * the item never reads either. The reporter must be loaded with it.
 *
 * WARNING: aligned with moderationCaseReportSchema (report.schema.ts)
 *
 * @mixin Report
 */
class ModerationCaseReportResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Report $report */
        $report = $this->resource;
        $reader = $request->user();

        return [
            'cuid' => $report->cuid,
            // Null for a deleted account ("Deleted member")
            'reporter' => $report->reporter?->toResource(AuthorResource::class),
            'reason' => $report->reason,
            'text' => $report->text,
            'good_faith' => $report->good_faith,
            'created_at' => $report->created_at,
            // "You reported this": a person of the team who reported the item
            'is_mine' => $reader instanceof User && $report->reporter_id === $reader->id,
        ];
    }
}
