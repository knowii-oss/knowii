import type { LessonQuestion, LessonQuestionsView } from '@knowii/common';
import { LESSON_COMMENTS_MAX_PAGE_SIZE, LESSON_COMMENTS_PAGE_SIZE } from '@knowii/common';

/**
 * What happened to a line while the page is open: the person answered it, or said "No answer needed", or it left the list in
 * another way (a colleague answered it, its author deleted it). The line then is one row, in its place
 */
export type LineEnd = 'answered' | 'settled' | 'gone';

export interface ListedQuestion {
  question: LessonQuestion;
  /**
   * The line is under "They wrote again". It keeps its group while the page is open
   */
  wroteAgain: boolean;
  end: LineEnd | null;
}

export interface QuestionList {
  lines: ListedQuestion[];
  /**
   * The server has more lines after these ones
   */
  hasMore: boolean;
}

const cuidOf = (question: LessonQuestion) => question.comment.cuid;

export const listed = (question: LessonQuestion): ListedQuestion => ({ question, wroteAgain: question.answered_by_team, end: null });

/**
 * How many lines of the list of the server this page shows: the start of the next page. A line that ended is no longer in the
 * list of the threads that wait
 */
export const shownOnServer = (lines: readonly ListedQuestion[], view: LessonQuestionsView): number =>
  view === 'all' ? lines.length : lines.filter((line) => line.end === null).length;

/**
 * What "Load more" asks for. The threads that wait come again as far as one answer holds them: a colleague can take some of them
 * out of the list without a live update, and the next ones then move up. Nobody takes a thread out of "All" but by a delete
 */
export const nextPage = (lines: readonly ListedQuestion[], view: LessonQuestionsView): { limit: number; offset: number } => {
  const end = shownOnServer(lines, view) + LESSON_COMMENTS_PAGE_SIZE;
  const limit = view === 'all' ? LESSON_COMMENTS_PAGE_SIZE : Math.min(LESSON_COMMENTS_MAX_PAGE_SIZE, end);
  return { limit, offset: end - limit };
};

export function withMore(
  list: QuestionList,
  page: readonly LessonQuestion[],
  hasMore: boolean,
): QuestionList & { added: LessonQuestion[] } {
  const known = new Set(list.lines.map((line) => cuidOf(line.question)));
  const added = page.filter((question) => !known.has(cuidOf(question)));
  return { lines: [...list.lines, ...added.map(listed)], hasMore, added };
}

/**
 * The list after a live update, from the first page of the server now (longer than the lines that show). No line moves:
 * a line gets its new words in its place, a line that left the list becomes one row, and a new question comes at the end of its
 * group. In "All", where a new line is the first one, `unseen` holds the new lines instead
 */
export function withLiveUpdate(
  list: QuestionList,
  page: readonly LessonQuestion[],
  hasMore: boolean,
  view: LessonQuestionsView,
): QuestionList & { unseen: LessonQuestion[] } {
  const now = new Map(page.map((question) => [cuidOf(question), question]));
  const known = new Set(list.lines.map((line) => cuidOf(line.question)));
  // A line that this page does not show is new when the server has one of these after it. Else "Load more" brings it
  const lastKnown = page.findLastIndex((question) => known.has(cuidOf(question)));
  const others = page.filter((question) => !known.has(cuidOf(question)));
  // In "All" the lines after the last known one are the ones of "Load more", also when this page reaches the end of the list
  const isWhole = view === 'all' ? !list.hasMore : !hasMore;
  const fresh = page.filter((question, index) => !known.has(cuidOf(question)) && (isWhole || index < lastKnown));

  let place = 0;
  const lines = list.lines.map((line) => {
    const at = place;
    if (view === 'all' || line.end === null) {
      place += 1;
    }
    const question = now.get(cuidOf(line.question));
    if (question) {
      // It waits: its author wrote again, or somebody took "No answer needed" back
      return { ...line, question, end: question.waiting ? null : line.end };
    }
    // The new lines can push a line after the end of this page: it is gone only when it has no place there
    const isGone = line.end === null && (!hasMore || at + others.length < page.length);
    return isGone ? { ...line, end: 'gone' as const } : line;
  });

  return view === 'all'
    ? { lines, hasMore: list.hasMore, unseen: fresh }
    : { lines: [...lines, ...fresh.map(listed)], hasMore, unseen: [] };
}
