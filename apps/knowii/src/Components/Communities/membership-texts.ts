import type { CommunityJoinPolicy } from '@knowii/common';

/**
 * The texts of joining and leaving a community (#1578): what a join does, and whether a person who leaves can come back.
 */

/**
 * The label of the "Join" button: it names the community, also on the page of a space
 */
export const joinLabel = (communityName: string): string => `Join ${communityName}`;

/**
 * The sign-up link of a visitor of an open community: it names the community, like the "Join" button
 */
export const signUpToJoinLabel = (communityName: string): string => `Sign up to join ${communityName}`;

/**
 * The label of the "Join" button under the comments of a person who is not a member
 */
export const JOIN_TO_COMMENT = 'Join to comment';

/**
 * The line under the "Join" button: what the members see, and that the join can be undone
 */
export const JOIN_NOTE = 'Members see your name and profile. You can leave at any time.';

/**
 * The confirmation after a join
 */
export const joinedMessage = (communityName: string): string => `You joined ${communityName}`;

/**
 * What a leave also does, for every join policy: the person leaves the group conversations of the community (ADR 0028
 * point 6)
 */
export const LEAVE_GROUP_CONVERSATIONS = 'You also leave its group conversations.';

/**
 * Whether a member who leaves can come back by themselves. A leave makes no join block (only a removal by a manager
 * does, and a member never has one: an invitation that they accept lifts it, and a join is refused with it), so in an
 * open community the person can join again. Null when the policy is not known: no sentence is better than a wrong one.
 */
export function comeBackSentence(joinPolicy: CommunityJoinPolicy | undefined): string | null {
  if (joinPolicy === 'open') {
    return 'You can join again at any time.';
  }
  if (joinPolicy === 'invitation') {
    return 'To come back, you need a new invitation.';
  }
  return null;
}
