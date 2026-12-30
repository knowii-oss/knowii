<?php

namespace App\Enums;

/**
 * The kind of page that a signed-in person who is not a member may not read (#1561): it chooses the reason of the page
 * without access ("This space is for the members of ..." or "This page is for the members of ...")
 *
 * WARNING: Must remain in sync with the one defined in community.schema.ts
 */
enum KnowiiNoAccessKind: string
{
    /** A space, or a post, a page, a lesson or a resource of a space */
    case Space = 'space';
    /** A page of the community itself: its home, its details page, the page of a member */
    case Community = 'community';
    /** Any page for the members of a public and open community (#1910): it names the community and offers "Join", the same for each address */
    case Open = 'open';
    /** The address of a program of an open community (#1883): the page names the community and offers "Join" */
    case Program = 'program';
}
