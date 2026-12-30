import type { ReactNode } from 'react';
import type { Community, CommunityJoinPolicy } from '@knowii/common';
import { formatEventStart, isolate } from '@knowii/common';
import { sentence } from '@/Components/ui';

/**
 * The texts of joining and leaving a community (#1578): what a join does, and whether a person who leaves can come back.
 */

/**
 * The label of the "Join" button: it names the community, also on the page of a space
 */
export const joinLabel = (communityName: string): string => `Join ${isolate(communityName)}`;

/**
 * The sign-up link of a visitor of an open community: it names the community, like the "Join" button
 */
export const signUpToJoinLabel = (communityName: string): string => `Sign up to join ${isolate(communityName)}`;

/**
 * The label of the "Join" button under the comments of a person who is not a member
 */
export const JOIN_TO_COMMENT = 'Join to comment';

/**
 * In the place of "Join" and of "Sign up", when the community has no free place (#1910). It says no number, and who reads it cannot do
 * more than wait. WARNING: the same words as PlanRefusals::full()
 */
export const fullInWords = (communityName: string, hasLink = false): string =>
  `${isolate(communityName)} is full at the moment. You can join when there is a place.${hasLink ? ' Ask the person who sent you this link.' : ''}`;

/**
 * In the same places, while nobody new can join by themselves for some days (#1910). It says no reason.
 *
 * @param zone The time zone of the account, or null: the one of the browser. The words name it
 */
export const pausedInWords = (communityName: string, until: string, zone: string | null): string =>
  `Nobody new can join ${isolate(communityName)} until ${formatEventStart(until, zone)}.`;

/**
 * What stands in the place of "Join" and of "Sign up" (#1910): the pause, or else that there is no free place. Null when a person can join
 * now
 *
 * @param hasLink The person has an invite link, so there is somebody to ask about a place
 */
export function closedDoorWords(
  { name, is_full: isFull, joins_paused_until: until }: Pick<Community, 'name' | 'is_full' | 'joins_paused_until'>,
  zone: string | null,
  hasLink = false,
): string | null {
  if (until !== undefined) {
    return pausedInWords(name, until, zone);
  }
  return isFull === true ? fullInWords(name, hasLink) : null;
}

/**
 * The line under the "Join" button: what the members see, and that the join can be undone
 */
export const JOIN_NOTE = 'Members see your name and profile. You can leave at any time.';

/**
 * The confirmation after a join
 */
export const joinedMessage = (communityName: string): ReactNode => sentence`You joined ${communityName}`;

/**
 * The sentence after a join that hid the person (#1396), the same as the banner of the link of an invitation mail.
 * WARNING: aligned with CommunityInvitationController::HIDDEN_FROM_MEMBER_LIST
 */
export const HIDDEN_FROM_MEMBER_LIST =
  'In the tool that this community used before, you chose to be hidden from its member list. So you are hidden from the member lists of all your communities here. You can change this in your account settings.';

/**
 * The link of that message to the switch "Show me in the member list of my communities" of the account settings (#1795).
 * WARNING: aligned with CommunityInvitationController::MEMBER_LIST_SETTING_LINK and MEMBER_LIST_SECTION_ID
 */
export const MEMBER_LIST_SETTING_LINK = 'Open the member list setting';

/**
 * The id of the section of that switch on the page of the account settings: the link of the message opens the page at the switch
 */
export const MEMBER_LIST_SECTION_ID = 'member-list';

/**
 * What a leave also does, for every join policy: the person leaves the group conversations of the community (ADR 0028
 * point 6)
 */
export const LEAVE_GROUP_CONVERSATIONS = 'You also leave its group conversations.';

/**
 * For a person with an access for a number of days (`once` of "Your access"): it ends with a leave and with a removal, and
 * another invitation or link with a number of days gives nothing (AccessGroupMemberships::hadLength())
 */
export const ACCESS_ONCE = 'Your access for a number of days does not come back, because each person gets it once.';

/**
 * Whether a member who leaves can come back by themselves. A leave makes no join block (only a removal by a manager
 * does, and a member never has one: an invitation that they accept lifts it, and a join is refused with it), so in an
 * open community the person can join again: at any time, when there is a place, or after a pause (#1910). Null when the policy is not
 * known: no sentence is better than a wrong one.
 *
 * @param isFull The plan of the community has no free place now, or fewer places than people
 * @param pausedUntil The end of a pause of the joins, in words. An invitation works before it, but not without a free place
 */
export function comeBackSentence(
  joinPolicy: CommunityJoinPolicy | undefined,
  isFull = false,
  pausedUntil: string | null = null,
): string | null {
  if (joinPolicy === 'open' && pausedUntil !== null) {
    return isFull
      ? `You can join again when there is a place, but not before ${pausedUntil}.`
      : `Nobody new can join until ${pausedUntil}. To come back before then, you need an invitation.`;
  }
  if (joinPolicy === 'open') {
    return isFull ? 'You can join again when there is a place.' : 'You can join again at any time.';
  }
  if (joinPolicy === 'invitation') {
    return 'To come back, you need a new invitation.';
  }
  return null;
}

/**
 * The id of the part "Team" of the page "About": the page Help leads there (`tests/Fixtures/help-links.json`)
 */
export const TEAM_SECTION_ID = 'team-title';
