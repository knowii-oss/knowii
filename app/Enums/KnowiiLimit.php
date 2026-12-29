<?php

namespace App\Enums;

/**
 * What a community can have a limit on (#1909, #1910, ADR 0087). One class says how much, as for the features
 */
enum KnowiiLimit: string
{
    /** The owner and the members */
    case Members = 'members';

    /** The admins and the moderators, without the owner */
    case Team = 'team';

    /** Every space, of every kind */
    case Spaces = 'spaces';

    /** The stored files, in bytes */
    case Storage = 'storage';
}
