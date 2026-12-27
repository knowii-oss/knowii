<?php

namespace App\Support;

use App\Enums\KnowiiProgramPageAccess;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Space;
use App\Policies\PagePolicy;

/**
 * What a member in no access group gets of a step or of a target of the picker, for the people who write the programs (#1881,
 * design free-preview.md, 9.1 and 10). ProgramCheck says whether it is open: there is no second rule here. The editor marks its
 * rows with it, and draws the page of that member ("Without access").
 */
final class ProgramPageAccess
{
    /**
     * WARNING: aligned with programPageAccessSchema (program.schema.ts)
     *
     * @param  Page|Space|Event|CommunityResource|null  $target  With its space and the community of this one. Null: a web address
     * @param  bool  $readsSpace  Whether the person who asks reads the space: a free lesson is open for them without it
     * @return array{access: string, space_name?: string, can_set_free_preview?: bool}
     */
    public static function of(Page|Space|Event|CommunityResource|null $target, bool $readsSpace = true): array
    {
        if ($target === null) {
            return ['access' => KnowiiProgramPageAccess::Members->value];
        }
        $space = $target instanceof Space ? $target : $target->space;

        return [
            'access' => self::accessTo($target, $space)->value,
            'space_name' => $space->name,
            // The people who write the programs manage the spaces, so PagePolicy::manageFreePreview asks one thing more: that they
            // read this space
            ...($target instanceof Page ? ['can_set_free_preview' => $readsSpace && PagePolicy::canHoldPreviews($space)] : []),
        ];
    }

    private static function accessTo(Page|Space|Event|CommunityResource $target, Space $space): KnowiiProgramPageAccess
    {
        return match (true) {
            ProgramCheck::isTargetOpenFor(null, $target) => $space->visibility === KnowiiSpaceVisibility::Groups ? KnowiiProgramPageAccess::Free : KnowiiProgramPageAccess::Members,
            // The step of a draft is not on their page
            $space->show_locked && ! ($target instanceof Event && $target->isDraft()) => KnowiiProgramPageAccess::Locked,
            default => KnowiiProgramPageAccess::Hidden,
        };
    }
}
