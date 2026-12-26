<?php

namespace App\Enums;

/**
 * The word for a step of a program that a person reads (#1861, ADR 0085, point 3). It comes from the kind of the step and
 * from the type of its space. WARNING: aligned with programStepTypeSchema (program.schema.ts)
 */
enum KnowiiProgramStepType: string
{
    case Lesson = 'lesson';
    case Page = 'page';
    case Link = 'link';
    case Course = 'course';
    case Event = 'event';
    case Resource = 'resource';
    case Space = 'space';

    /**
     * The ability that the routes of this kind ask of a token to read it. Null: a web address is a part of the program
     */
    public function readAbility(): ?string
    {
        return match ($this) {
            self::Lesson, self::Page, self::Course => 'pages:read',
            self::Event => 'events:read',
            self::Resource => 'resources:read',
            self::Space => 'communities:read',
            self::Link => null,
        };
    }
}
