import { isolate, type LessonQuestion } from '@knowii/common';
import { sentence } from '@/Components/ui';

/**
 * The words of the list of the lesson comments, for the people who manage the lessons (#1440, ADR 0097)
 */
export const LESSON_QUESTIONS_WORDS = {
  title: 'Lesson comments',
  menuCountLabel: 'waiting for an answer',
  tabsLabel: 'Lesson comments by state',
  waiting: 'No answer yet',
  all: 'All',
  // The threads that somebody of the team answered, and whose author wrote after that
  wroteAgainTitle: 'They wrote again',
  emptyWaiting: 'No comment waits for an answer',
  // The list holds what members wrote, where the reader answers: the team can have written comments that are not in it
  emptyAll: 'No comments from members to show',
  emptyText: 'When a member writes under a lesson, it shows here.',
  wroteAgain: (name: string) => sentence`${name} wrote again:`,
  replies: (count: number) => (count === 1 ? '1 reply' : `${count} replies`),
  reply: 'Reply',
  settle: 'No answer needed',
  undo: 'Undo',
  undoFor: (name: string) => `Undo “No answer needed”: ${isolate(name)}`,
  newWords: (name: string) => sentence`${name} wrote again. Read it first.`,
  ends: { answered: 'You answered.', settled: 'No answer needed.', gone: 'Not in this list any more.' },
  deletedMember: 'Deleted member',
  loadMore: 'Load more',
  moreLoaded: (count: number) => `${count} more loaded`,
  showNew: (count: number) => (count === 1 ? 'Show 1 new comment' : `Show ${count} new comments`),
} as const;

/**
 * The filter names courses, or spaces when a pages space is one of them
 */
export const filterWords = (spaces: readonly { type: string }[]) =>
  spaces.every((space) => space.type === 'course') ? { label: 'Course', every: 'All courses' } : { label: 'Space', every: 'All spaces' };

/**
 * Whether a thread has its answer, and from whom, in the list of every thread
 */
export function stateOf(question: LessonQuestion): string | null {
  if (question.settled) {
    return 'No answer needed';
  }
  if (question.answered_by_team) {
    return question.waiting ? 'The team answered, they wrote again' : 'The team answered';
  }
  return question.replies_count > 0 && question.last_words === null ? 'A member answered' : question.waiting ? 'No answer yet' : null;
}
