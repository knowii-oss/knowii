import type { ReactNode } from 'react';
import { sentence } from '@/Components/ui';
import type { Readers } from './readers';

/*
 * The sentence next to the field of a text: who can read it (#1581). One sentence for each case, never two.
 */

type Who = Readers['who'];
type Sentences<K extends string> = Record<K, (name: string) => ReactNode>;

const NOW: Sentences<Who | 'members_and_open'> = {
  only_you: () => 'Only you can read this.',
  members: (name) => sentence`Every member of ${name} can read this.`,
  members_and_open: (name) => sentence`Every member of ${name} can read this, and anyone can join.`,
  access: () => 'Only members with access to this space can read this.',
  // The words of the owner of the product (2026-12-29, ADR 0044, point 16)
  internet: () => 'Anyone on the internet can read this, with your name.',
  accounts: () => 'Anyone with an account can read this, not only members.',
  after_quiz: () => 'Only the team and members who answered the quiz can read this.',
};

// A draft of an event. In a personal community nothing changes with "Publish"
const ONCE_PUBLISHED: typeof NOW = {
  ...NOW,
  members: (name) => sentence`Once published, every member of ${name} can read this.`,
  members_and_open: (name) => sentence`Once published, every member of ${name} can read this, and anyone can join.`,
  access: () => 'Once published, only members with access to this space can read this.',
  internet: () => 'Once published, anyone on the internet can read this, with your name.',
};

const FREE: Record<NonNullable<Readers['free']>, Sentences<'members' | 'members_and_open'>> = {
  lesson: {
    members: (name) => sentence`Every member of ${name} can read this lesson.`,
    members_and_open: (name) => sentence`Every member of ${name} can read this lesson, and anyone can join.`,
  },
  page: {
    members: (name) => sentence`Every member of ${name} can read this page.`,
    members_and_open: (name) => sentence`Every member of ${name} can read this page, and anyone can join.`,
  },
};

export interface AudienceOptions {
  /**
   * The text goes out later: a draft of an event
   */
  oncePublished?: boolean | undefined;
  /**
   * The page shows the name of another person: the host of an event
   */
  underAnotherName?: boolean | undefined;
}

export function readersSentence(readers: Readers, { oncePublished = false, underAnotherName = false }: AudienceOptions = {}): ReactNode {
  const { who, community, anyoneCanJoin, free } = readers;
  if (who === 'internet' && underAnotherName) {
    return oncePublished ? 'Once published, anyone on the internet can read this.' : 'Anyone on the internet can read this.';
  }
  if (who === 'members') {
    const key = anyoneCanJoin ? 'members_and_open' : 'members';
    return (free === null ? (oncePublished ? ONCE_PUBLISHED : NOW) : FREE[free])[key](community);
  }
  return (oncePublished ? ONCE_PUBLISHED : NOW)[who](community);
}

const CHAT_PLACEHOLDERS: Record<Who, string> = {
  only_you: 'Write a note to yourself',
  members: 'Write to all members',
  access: 'Write to members with access',
  internet: 'Write a message',
  accounts: 'Write a message',
  after_quiz: 'Write a message',
};

/**
 * The words of the empty field of a chat: they say who reads it, in place of a line above the field
 */
export const chatPlaceholder = (readers: Readers | null | undefined): string =>
  readers ? CHAT_PLACEHOLDERS[readers.who] : 'Write a message';
