import type { NoAccessKind } from '@knowii/common';
import { COMMUNITY_OPEN_JOIN_DESCRIPTION, isolate } from '@knowii/common';

/**
 * The texts of the page without access (#1561): a signed-in person who is not a member opens a page of a community.
 */

export const NO_ACCESS_TITLE = 'You do not have access to this page';

/**
 * The reason, when the person may see the public page of the community
 */
export function noAccessReason(kind: Exclude<NoAccessKind, 'open' | 'program'>, communityName: string): string {
  return kind === 'space'
    ? `This space is for the members of ${isolate(communityName)}.`
    : `This page is for the members of ${isolate(communityName)}.`;
}

/**
 * The reason at the door of a public and open community (#1910), with the words of the setting "Who can join". It is the same for every
 * address, also for one of nothing, so it speaks of a page and never of a space. Without a free place, and during a pause of the
 * joins, nobody can join now: the sentence in the place of "Join" says it
 */
export const openCommunityReason = (communityName: string, isClosed = false): string =>
  `${noAccessReason('community', communityName)}${isClosed ? '' : ` ${COMMUNITY_OPEN_JOIN_DESCRIPTION}`}`;

/**
 * The reason, when the page may name nothing of the community
 */
export const NO_ACCESS_GENERAL_REASON =
  'This page is for the members of a community. If a member gave you this link, ask them to get you an invitation from the team.';

/**
 * The next step in a community by invitation
 */
export const NO_ACCESS_BY_INVITATION = 'This community is by invitation. Ask the team for an invitation.';

/**
 * The link to the public page of the community
 */
export const NO_ACCESS_PUBLIC_PAGE_LINK = 'Go to the community page';

/**
 * The link to the dashboard, where the person sees their own communities
 */
export const NO_ACCESS_HOME_LINK = 'Go to your communities';

/**
 * The title of the page of a link to a program of an open community (#1883). The words come from the form of the address: they
 * are the same for a program that does not exist
 */
export const programLinkTitle = (communityName: string): string => `This link leads to a program of ${isolate(communityName)}`;

/**
 * What to do, with the words of the setting "Who can join"
 */
export const PROGRAM_LINK_REASON = `Join the community to open it. ${COMMUNITY_OPEN_JOIN_DESCRIPTION}`;
export const PROGRAM_LINK_CLOSED_REASON = 'Only the members of the community can open it.';

/**
 * After a join from a link to a program that the new member does not see: the same words for a draft and for an address of
 * nothing
 */
export const PROGRAM_LINK_NOT_FOUND = 'We did not find the program of this link.';

/**
 * The line of the sign-in page and of the sign-up page for a visitor who opened a link to a program. It names no community and
 * no program: it is the same for each of them. The first field, which has the focus at the load, names it as its description
 */
export const PROGRAM_LINK_SIGN_IN = 'Sign in, or create an account, to open this program.';
export const PROGRAM_LINK_SIGN_IN_ID = 'program-link';
