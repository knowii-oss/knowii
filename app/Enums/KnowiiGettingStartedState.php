<?php

namespace App\Enums;

/**
 * The state of the "Getting started" card of a member in a community (#1398, ADR 0083). A membership without a state has
 * no card.
 */
enum KnowiiGettingStartedState: string
{
    // The card shows on the community home and on the dashboard. Every join writes it
    case Open = 'open';
    // The member hid the card: the page "About" shows it again
    case Hidden = 'hidden';
    // A page load found every step done: the card never comes back for this membership
    case Done = 'done';
}
