import type { SpaceType } from '@knowii/common';
import { sentence } from '@/Components/ui';

/**
 * A page of a course is a lesson
 */
export type LessonKind = 'lesson' | 'page';
export const lessonKind = (space: { type: SpaceType }): LessonKind => (space.type === 'course' ? 'lesson' : 'page');

/**
 * The types whose lessons or pages take comments. WARNING: aligned with SpaceInputRules::refuseCommentsOfOtherTypes
 */
export const canHoldLessonComments = (type: SpaceType) => type === 'course' || type === 'pages';

/**
 * The words of the comments on lessons and pages (#1440)
 */
export const LESSON_COMMENTS_WORDS = {
  empty: (kind: LessonKind) => (kind === 'lesson' ? 'No comments yet. Ask a question, or say what helped you.' : 'No comments yet.'),
  afterQuiz: 'The comments open after you answer the quiz, because they can give its answers away.',
  goToQuiz: 'Go to the quiz',
  // For a screen reader, after the first answer
  nowOpen: (kind: LessonKind) => `The comments of this ${kind} are open now.`,
  // The switch of one lesson
  turnOff: 'Turn the comments off',
  turnOn: 'Turn the comments on',
  off: (kind: LessonKind) => `The comments of this ${kind} are off.`,
  on: (kind: LessonKind) => `The comments of this ${kind} are on.`,
  didNotChange: 'The comments did not change. Try again.',
  offForMembers: (kind: LessonKind) => `New comments are off for this ${kind}.`,
  offForTeam: (kind: LessonKind, count: number) =>
    count === 0
      ? `Comments are off for this ${kind}. Members do not see this part.`
      : `Comments are off for this ${kind}. Members still read the ones that are here.`,
  offInSpace: (space: string, count: number) =>
    count === 0
      ? sentence`Comments are off in ${space}. Members do not see this part.`
      : sentence`Comments are off in ${space}. Members still read the ones that are here.`,
  // The switch of a course or of a pages space, in its form
  switch: (kind: LessonKind) => `People can comment on the ${kind}s`,
  switchHelp: (kind: LessonKind) =>
    `The “More” menu of one ${kind} turns its comments off alone. Off: nobody adds a comment, and the ones that are there stay readable.`,
} as const;
