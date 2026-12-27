import type { NavigationSpaceGroup, Space, ThreadFollow } from '@knowii/common';
import type { ThreadRef } from './notification-thread';

/**
 * The space of a thread, for its follow control. `muted`: the member muted the whole space, so the thread gives nothing
 */
export interface FollowSpace {
  cuid: string;
  name: string;
  muted: boolean;
}

/**
 * The level of the member for each space comes with the navigation
 */
export const followSpaceOf = ({ cuid, name }: Pick<Space, 'cuid' | 'name'>, spaceGroups: NavigationSpaceGroup[]): FollowSpace => ({
  cuid,
  name,
  muted: spaceGroups.some((group) =>
    group.spaces?.some((space) => space.cuid === cuid && 'notification_level' in space && space.notification_level === 'none'),
  ),
});

/**
 * A choice of the control, with what it gives in one line
 */
interface Choice {
  name: string;
  description: string;
}

export interface ThreadFollowWords {
  /**
   * The accessible name of the group
   */
  group: string;
  /**
   * After the state in the name of its button: "Following. Change the notifications for this post"
   */
  change: string;
  /**
   * The name of the arrow beside "Follow"
   */
  more: string;
  follow: Choice;
  stop: Choice;
  unmute: Choice;
  mute: Choice;
  /**
   * What the member gets now, beside the button
   */
  hint: (follow: ThreadFollow) => string;
}

export const threadFollowState = (follow: ThreadFollow): string =>
  follow.state === 'following' ? 'Following' : follow.state === 'muted' ? 'Muted' : 'Not following';

const REASONS = { wrote: ', because you wrote this', replied: ', because you replied', manual: '' };

/**
 * The words of the follow control (#1584). They say what the notifications do (`Notify`, design 2.2): a member who does not
 * follow a post still gets the replies to them, and its author the comments on it; in a chat thread only a mention is left.
 */
export function threadFollowWords(kind: ThreadRef['kind'], isOwn: boolean): ThreadFollowWords {
  const isPost = kind === 'post';
  const thing = isPost ? 'post' : 'thread';
  const news = isPost ? 'new comments' : 'new replies';
  const without = !isPost
    ? 'Only when someone mentions you'
    : isOwn
      ? 'Only comments on your post, replies to you and mentions'
      : 'Only when someone replies to you or mentions you';
  return {
    group: `Notifications for this ${thing}`,
    change: `Change the notifications for this ${thing}`,
    more: `More choices for the notifications of this ${thing}`,
    follow: { name: 'Follow', description: `A notification for ${isPost && isOwn ? 'new comments and replies' : news}` },
    stop: { name: 'Stop following', description: without },
    // The server keeps the state from before the mute
    unmute: { name: 'Unmute', description: 'As it was before you muted it' },
    mute: { name: `Mute this ${thing}`, description: 'Nothing, also when someone mentions you' },
    hint: ({ state, reason }) => {
      if (state === 'muted') {
        return `You get no notification from this ${thing}`;
      }
      if (state === 'following') {
        return `You get a notification for ${news}${REASONS[reason ?? 'manual']}`;
      }
      return isPost && isOwn ? 'You still get a notification for comments on your post' : `Get a notification for ${news}`;
    },
  };
}
