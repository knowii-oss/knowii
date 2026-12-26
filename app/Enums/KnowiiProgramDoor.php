<?php

namespace App\Enums;

/**
 * Who can start a program (#1867, ADR 0085, point 7). The door gives no group and opens no step: each step follows the
 * reading rule of its target.
 */
enum KnowiiProgramDoor: string
{
    // Every member of the community
    case Members = 'members';
    // The members of at least one of the access groups of the program
    case Groups = 'groups';
}
