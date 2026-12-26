<?php

namespace App\Enums;

/**
 * What a step of a program points at (#1861, ADR 0085): one kind for each column of a target. The kind of a step never
 * changes. The answers give the finer word (KnowiiProgramStepType).
 */
enum KnowiiProgramStepKind: string
{
    // A page of a page space, or a lesson: a page of a course
    case Page = 'page';
    // A web address
    case Link = 'link';
    // A whole space. A course is a space of the type `course`
    case Space = 'space';
    case Event = 'event';
    // A resource of the community
    case Resource = 'resource';

    /**
     * The column that holds the target, in a step and in a mark. Null for a web address: it is in the row of the step
     *
     * @return 'page_id'|'space_id'|'event_id'|'community_resource_id'|null
     */
    public function column(): ?string
    {
        return match ($this) {
            self::Page => 'page_id',
            self::Space => 'space_id',
            self::Event => 'event_id',
            self::Resource => 'community_resource_id',
            self::Link => null,
        };
    }

    /**
     * The column of each kind that points at a row
     *
     * @return list<string>
     */
    public static function columns(): array
    {
        return array_values(array_filter(array_map(static fn (self $kind): ?string => $kind->column(), self::cases())));
    }
}
