<?php

namespace App\Http\Resources;

use App\Models\ModerationCase;
use Illuminate\Http\Request;

/**
 * A decision of the team about the content or the membership of a person, for that person only (#1394, slice R2b of the
 * reports design, decision 12 and section 11.3): the fields of the statement of reasons and the copy of what was removed.
 * Never who reported, what they wrote, how many reported, or who decided ("the team of <community>"). The community must
 * be loaded with it.
 *
 * WARNING: aligned with moderationDecisionSchema (report.schema.ts)
 *
 * @mixin ModerationCase
 */
class ModerationDecisionResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var ModerationCase $case */
        $case = $this->resource;

        return [
            'cuid' => $case->cuid,
            'community' => [
                'cuid' => $case->community->cuid,
                'slug' => $case->community->slug,
                'name' => $case->community->name,
            ],
            // The item can be gone: the cuid stays (of the user for a profile)
            'item_kind' => $case->item_kind,
            'item_cuid' => $case->item_cuid,
            // `report`: a report of a member started it; `team`: the team found it
            'source' => $case->source,
            'content_action' => $case->content_action,
            'member_removed' => $case->member_removed,
            'ground' => $case->ground,
            'note' => $case->note,
            'decided_at' => $case->decided_at,
            // What was removed, as it was reported: the person can post their text again from it
            'content_title' => $case->content_title,
            'content_copy' => $case->content_copy,
            'content_copied_at' => $case->content_copied_at,
        ];
    }
}
