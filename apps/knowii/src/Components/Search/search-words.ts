import type { SearchKind } from '@knowii/common';

/**
 * The words of the search of a community (#123), in one place. A word changes here, and nowhere else. The specs read these values
 */
export const SEARCH_WORDS = {
  title: 'Search',
  // The name of the link in the header, of the search landmark and of its field
  open: 'Search',
  field: 'Search this community',
  // Short enough for the field on a phone
  placeholder: 'Posts, lessons and members',
  submit: 'Search',
  tabs: 'Results by kind',
  all: 'All',
  kinds: { posts: 'Posts', comments: 'Comments', pages: 'Lessons and pages', members: 'Members' } satisfies Record<SearchKind, string>,
  showAll: (kind: SearchKind, count: string) =>
    ({
      posts: `Show all ${count} posts`,
      comments: `Show all ${count} comments`,
      pages: `Show all ${count} lessons and pages`,
      members: `Show all ${count} members`,
    })[kind],
  // The line with the number, which a screen reader says after each search
  found: (count: string, question: string) => `${count === '1' ? '1 result' : `${count} results`} for “${question}”`,
  // The same for the results of one kind
  foundOf: (kind: SearchKind, count: string, question: string) =>
    `${count} ${
      count === '1'
        ? { posts: 'post', comments: 'comment', pages: 'lesson or page', members: 'member' }[kind]
        : { posts: 'posts', comments: 'comments', pages: 'lessons and pages', members: 'members' }[kind]
    } for “${question}”`,
  most: 'These are the first 500. Add a word to find fewer.',
  none: (question: string) => `No result for “${question}”`,
  noneOf: (kind: SearchKind, question: string) =>
    ({
      posts: `No post for “${question}”`,
      comments: `No comment for “${question}”`,
      pages: `No lesson or page for “${question}”`,
      members: `No member for “${question}”`,
    })[kind],
  tryThis: 'Try one word in place of two, or only the start of a word.',
  ask: 'Ask in',
  start: { before: 'Find what the members of', after: 'wrote, its lessons, and the members themselves.' },
  tips: [
    ['note', 'finds “notes” and “notebook” too. Capitals and accents do not count.'],
    ['weekly review', 'finds the texts with both words, in any order.'],
    ['"weekly review"', 'finds these words side by side.'],
  ],
  // Before the title of what a comment is about
  onItem: 'On',
  onDeletedPost: 'On a deleted post',
  cut: 'Only the first words of this question count.',
  notComplete: 'The search is still reading older posts. Some results can be missing.',
  tooMany: 'Too many searches. Wait a minute, then try again.',
  loadMore: 'Load more',
  // After "Load more": the real number of new entries
  loaded: (count: number) => `${count} more loaded`,
} as const;
