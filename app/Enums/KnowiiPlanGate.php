<?php

namespace App\Enums;

/**
 * What a page can say about the plan of a community before a person presses something (#1910): the keys of the prop `closed_gates`.
 *
 * WARNING: aligned with PLAN_GATES (libs/common/src/lib/types/plan-refusal.schema.ts)
 */
enum KnowiiPlanGate: string
{
    /**
     * A new program
     */
    case Programs = 'programs';

    /**
     * A new step of a program, and its publication
     */
    case Steps = 'steps';

    /**
     * A new space, when the number of the plan is reached
     */
    case Spaces = 'spaces';

    /**
     * A new member, when the number of the plan is reached
     */
    case Members = 'members';

    /**
     * One more admin or moderator, when the number of the plan is reached
     */
    case Team = 'team';

    /**
     * An event in a live room, in the form of an event
     */
    case Rooms = 'rooms';

    /**
     * A new cohort of a program (#2064)
     */
    case Cohorts = 'cohorts';

    /**
     * A community that becomes private
     */
    case Private = 'private';

    /**
     * A community that people join by invitation only from now on
     */
    case Invitation = 'invitation';
}
