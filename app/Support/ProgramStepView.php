<?php

namespace App\Support;

use App\Enums\KnowiiProgramStepType;
use App\Models\Page;
use App\Models\Space;

/**
 * What one reader gets of a step of a program (#1861, ADR 0085, point 2). ProgramPaths makes it. A closed step holds nothing
 * of its target, only the space when the managers show it locked and the reader sees it so (`SpacePolicy::viewLocked`).
 */
final readonly class ProgramStepView
{
    private function __construct(
        public KnowiiProgramStepType $type,
        public bool $isOpen,
        // The target was deleted: for the managers only, a member never gets the step
        public bool $isGone = false,
        // The page of an open step, with its space; null for a web address
        public ?Page $page = null,
        // The space of a closed step, for its locked shape only
        public ?Space $lockedSpace = null,
    ) {}

    public static function openPage(KnowiiProgramStepType $type, Page $page): self
    {
        return new self($type, isOpen: true, page: $page);
    }

    public static function link(): self
    {
        return new self(KnowiiProgramStepType::Link, isOpen: true);
    }

    public static function closed(KnowiiProgramStepType $type, ?Space $lockedSpace = null): self
    {
        return new self($type, isOpen: false, lockedSpace: $lockedSpace);
    }

    public static function gone(): self
    {
        return new self(KnowiiProgramStepType::Page, isOpen: false, isGone: true);
    }
}
