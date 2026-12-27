import { isolate } from '@knowii/common';
import { sentence } from '@/Components/ui';

export type FreePreviewKind = 'lesson' | 'page';

/**
 * The words of a free lesson (#1881, free-preview.md, section 9). A page of a pages space has its own form of each
 */
export const FREE_PREVIEW_WORDS = {
  label: 'Free preview',
  kind: { lesson: 'Lesson', page: 'Page' },
  more: (title: string) => `More for: ${isolate(title)}`,
  make: 'Make it a free preview',
  takeAway: 'Take the free preview away',
  question: (kind: FreePreviewKind) => `Make this ${kind} a free preview?`,
  confirm: 'Make it free',
  // An instance without programs names none (#1908): `useFeature('programs')`
  who: (kind: FreePreviewKind, community: string, space: string, hasPrograms: boolean) => {
    if (!hasPrograms) {
      return kind === 'lesson'
        ? sentence`Every member of ${community} can open this lesson. They see the name of its space: ${space}.`
        : sentence`Every member of ${community} can open this page. They see the name of its space: ${space}.`;
    }
    return kind === 'lesson'
      ? sentence`Every member of ${community} can open this lesson, also in the programs that have it. They see the name of its space: ${space}.`
      : sentence`Every member of ${community} can open this page, also in the programs that have it. They see the name of its space: ${space}.`;
  },
  hidden: (kind: FreePreviewKind, hasPrograms: boolean) =>
    `This space is hidden, so members find the ${kind} only by its link${hasPrograms ? ' or in a program' : ''}.`,
  isFree: (kind: FreePreviewKind) => `This ${kind} is free now.`,
  notFree: (kind: FreePreviewKind) => `This ${kind} is not free any more.`,
  copyLink: 'Copy the link',
  undo: 'Undo',
  didNotChange: 'The free preview did not change. Try again.',
  hasQuiz: (kind: FreePreviewKind) => `This ${kind} also has a quiz. It is not in the free preview.`,
  freeOf: (kind: FreePreviewKind, space: string) =>
    kind === 'lesson' ? sentence`This is a free lesson of ${space}.` : sentence`This is a free page of ${space}.`,
  notMarked: 'This lesson is not marked as done.',
  stillMarked: 'This lesson is still marked as done.',
  tryFirst: 'Try it first',
  freeFor: (kind: FreePreviewKind, count: number, community: string) => {
    if (kind === 'lesson') {
      return count === 1
        ? sentence`This lesson is free for every member of ${community}.`
        : sentence`These lessons are free for every member of ${community}.`;
    }
    return count === 1
      ? sentence`This page is free for every member of ${community}.`
      : sentence`These pages are free for every member of ${community}.`;
  },
  marksGo: (count: number) =>
    `Every member can then open the whole space, so its ${count === 1 ? 'free preview goes' : `${count} free previews go`}.`,
  lostAccess: (kind: FreePreviewKind, space: string) =>
    kind === 'lesson'
      ? sentence`You no longer have access to ${space}. This lesson is free.`
      : sentence`You no longer have access to ${space}. This page is free.`,
} as const;
