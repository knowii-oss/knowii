import type { Community, Space } from '@knowii/common';

/**
 * Who can read a text of a space, for the sentence next to its field (`AudienceNotice`, #1581)
 */
export interface Readers {
  /**
   * internet: anyone, without an account. accounts: a public chat. members: every member of the community. access: the members with
   * access to the space. after_quiz: the comments of a lesson whose quiz gives a grade
   */
  who: 'only_you' | 'members' | 'access' | 'internet' | 'accounts' | 'after_quiz';
  community: string;
  /**
   * With `members`: a person outside the community becomes a member with one press
   */
  anyoneCanJoin: boolean;
  /**
   * The text of a free lesson or a free page: its space has access groups, and every member reads this one text
   */
  free: 'lesson' | 'page' | null;
}

interface TextOfSpace {
  /**
   * The text is the one of a page with the mark "free preview", never its comments
   */
  free?: 'lesson' | 'page' | null | undefined;
  /**
   * The text is a comment of a lesson whose quiz has a pass mark over 0
   */
  afterQuiz?: boolean | undefined;
}

/**
 * Who reads a text, by the rules of the server. WARNING: aligned with SpacePolicy::view(), PagePolicy::view() and
 * LessonCommentAccess.php: `tests/Fixtures/readers.json` has the cases, and both sides read it.
 *
 * Give it the community and the space of the page at each render, never a copy: they follow a change while the person writes
 * (`CommunityShell`). It reads no name of an access group, which only the managers get: a member and a manager read one sentence.
 *
 * @returns null when something is not known: no sentence is better than a wrong one
 */
export function readersOf(
  community: Pick<Community, 'name' | 'visibility' | 'join_policy'>,
  space: Pick<Space, 'type' | 'visibility'>,
  { free = null, afterQuiz = false }: TextOfSpace = {},
): Readers | null {
  const readers = (who: Readers['who'], more: Partial<Readers> = {}): Readers => ({
    who,
    community: community.name,
    anyoneCanJoin: false,
    free: null,
    ...more,
  });
  // Not known for a member: whether a person outside can come in
  const members = (more: Partial<Readers> = {}) =>
    community.join_policy === undefined ? null : readers('members', { anyoneCanJoin: community.join_policy === 'open', ...more });

  if (community.visibility === undefined || space.visibility === undefined) {
    return null;
  }
  // It has one person, whatever its spaces say
  if (community.visibility === 'personal') {
    return readers('only_you');
  }
  // Also in a public course: nobody reads these comments before an answer
  if (afterQuiz) {
    return readers('after_quiz');
  }
  // The space decides, never the community: a public space of a private community is on the internet
  switch (space.visibility) {
    case 'public':
      return readers(space.type === 'chat' ? 'accounts' : 'internet');
    case 'groups':
      return free === null ? readers('access') : members({ free });
    case 'members':
      return members();
    default:
      return null;
  }
}

/**
 * People outside the community read the text: a reply, an edit and a thread say who reads them there only
 */
export const isReadOutside = (readers: Readers | null | undefined): readers is Readers =>
  readers?.who === 'internet' || readers?.who === 'accounts';
