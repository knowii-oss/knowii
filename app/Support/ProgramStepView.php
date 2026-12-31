<?php

namespace App\Support;

use App\Enums\KnowiiEventState;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Models\CommunityResource;
use App\Models\Event;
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
        // What an open step points at, a page, an event and a resource with their space; null for a web address
        public Page|Space|Event|CommunityResource|null $target = null,
        // The space of a closed step, for its locked shape only
        public ?Space $lockedSpace = null,
        // An open step to a free lesson of a space that is hidden for the reader (#1881, ADR 0086)
        public bool $isSpaceHidden = false,
        // Only the free preview opens this lesson or page for the reader, who does not read its space (#1881, ADR 0086)
        public bool $isFreePreview = false,
    ) {}

    public static function open(KnowiiProgramStepType $type, Page|Space|Event|CommunityResource $target, bool $isSpaceHidden = false, bool $isFreePreview = false): self
    {
        return new self($type, isOpen: true, target: $target, isSpaceHidden: $isSpaceHidden, isFreePreview: $isFreePreview);
    }

    public static function link(): self
    {
        return new self(KnowiiProgramStepType::Link, isOpen: true);
    }

    public static function closed(KnowiiProgramStepType $type, ?Space $lockedSpace = null): self
    {
        return new self($type, isOpen: false, lockedSpace: $lockedSpace);
    }

    public static function gone(KnowiiProgramStepKind $kind): self
    {
        return new self(self::typeOf($kind), isOpen: false, isGone: true);
    }

    /**
     * The word for a kind when nothing is known of the target: not whether a page is a lesson, or a space a course
     */
    public static function typeOf(KnowiiProgramStepKind $kind): KnowiiProgramStepType
    {
        return match ($kind) {
            KnowiiProgramStepKind::Page => KnowiiProgramStepType::Page,
            KnowiiProgramStepKind::Space => KnowiiProgramStepType::Space,
            KnowiiProgramStepKind::Event => KnowiiProgramStepType::Event,
            KnowiiProgramStepKind::Resource => KnowiiProgramStepType::Resource,
            KnowiiProgramStepKind::Link => KnowiiProgramStepType::Link,
        };
    }

    public function page(): ?Page
    {
        return $this->target instanceof Page ? $this->target : null;
    }

    public function event(): ?Event
    {
        return $this->target instanceof Event ? $this->target : null;
    }

    /**
     * The course of a step that is a whole course
     */
    public function course(): ?Space
    {
        return $this->type === KnowiiProgramStepType::Course && $this->target instanceof Space ? $this->target : null;
    }

    /**
     * An event that is a draft, for a person who writes the program and can see it (#1865, design 3.6)
     */
    public function isDraft(): bool
    {
        return $this->event()?->isDraft() === true;
    }

    /**
     * An event that nobody can do now: it is cancelled, or it is over and has no replay, also none that is made again. StepsOnHold holds the same rule for
     * the database
     */
    public function isLostEvent(): bool
    {
        $event = $this->event();

        return $event !== null && ($event->state === KnowiiEventState::Cancelled || ($event->isPast() && ! $event->keepsItsReplay()));
    }
}
