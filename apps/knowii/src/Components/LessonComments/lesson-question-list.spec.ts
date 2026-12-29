import { describe, expect, it } from 'vitest';
import type { LessonQuestion } from '@knowii/common';
import type { ListedQuestion } from './lesson-question-list';
import { listed, nextPage, shownOnServer, withLiveUpdate, withMore } from './lesson-question-list';

const question = (cuid: string, changes: Partial<LessonQuestion> = {}): LessonQuestion => ({
  comment: { cuid } as LessonQuestion['comment'],
  page: { cuid: 'p1', slug: 'p', title: 'P' },
  space: { cuid: 's1', slug: 's', name: 'S', emoji: '' },
  replies_count: 0,
  last_words: null,
  answered_by_team: false,
  settled: false,
  waiting: true,
  can_reply: true,
  ...changes,
});
const again = (cuid: string) => question(cuid, { answered_by_team: true });
const told = (lines: readonly ListedQuestion[]) =>
  lines.map((line) => `${line.question.comment.cuid}${line.wroteAgain ? '+' : ''}${line.end === null ? '' : `:${line.end}`}`);
const list = (questions: LessonQuestion[], hasMore = false) => ({ lines: questions.map(listed), hasMore });

describe('the list of the lesson comments while it is open (#1440)', () => {
  it('starts the next page after the lines that still wait, and adds no line twice', () => {
    const lines = [listed(question('a')), { ...listed(question('b')), end: 'answered' as const }, listed(question('c'))];

    expect(shownOnServer(lines, 'waiting')).toBe(2);
    expect(shownOnServer(lines, 'all')).toBe(3);
    const next = withMore({ lines, hasMore: true }, [question('c'), question('d')], false);
    expect(told(next.lines)).toEqual(['a', 'b:answered', 'c', 'd']);
    expect(next.added.map((one) => one.comment.cuid)).toEqual(['d']);
    expect(next.hasMore).toBe(false);
  });

  it('puts a new question at the end of its group, and moves no line', () => {
    const update = withLiveUpdate(
      list([question('a'), again('z')]),
      [question('a'), question('new'), again('z'), again('y')],
      false,
      'waiting',
    );

    expect(told(update.lines)).toEqual(['a', 'z+', 'new', 'y+']);
    expect(told(update.lines.filter((line) => !line.wroteAgain))).toEqual(['a', 'new']);
    expect(update.unseen).toEqual([]);
  });

  it('keeps a line that left the list as one row, and brings it back when its author writes again', () => {
    const gone = withLiveUpdate(list([question('a'), question('b')]), [question('b')], false, 'waiting');
    expect(told(gone.lines)).toEqual(['a:gone', 'b']);

    const back = withLiveUpdate(gone, [question('b'), again('a')], false, 'waiting');
    // In its place and in its group
    expect(told(back.lines)).toEqual(['a', 'b']);
    expect(back.lines[0]?.question.answered_by_team).toBe(true);
  });

  it('keeps the end that the person gave to a line', () => {
    const lines = [
      { ...listed(question('a')), end: 'answered' as const },
      { ...listed(question('b')), end: 'settled' as const },
    ];

    expect(told(withLiveUpdate({ lines, hasMore: false }, [], false, 'waiting').lines)).toEqual(['a:answered', 'b:settled']);
  });

  it('says nothing of a line that can be after the end of the page of the server', () => {
    // Two new lines came before "b", which this page of two lines does not reach
    const pushed = withLiveUpdate(list([question('a'), question('b')], true), [question('new'), question('newer')], true, 'waiting');
    expect(told(pushed.lines)).toEqual(['a', 'b']);
    expect(pushed.hasMore).toBe(true);

    const gone = withLiveUpdate(list([question('a'), question('b')], true), [question('b'), question('c'), question('d')], true, 'waiting');
    // "c" and "d" come with "Load more"
    expect(told(gone.lines)).toEqual(['a:gone', 'b']);
  });

  it('counts the new lines of "All", which come first, and gives each line its new words', () => {
    const update = withLiveUpdate(
      list([question('a'), question('b')], true),
      [question('new'), question('b', { waiting: false, replies_count: 1 }), question('a'), question('older')],
      true,
      'all',
    );

    expect(told(update.lines)).toEqual(['a', 'b']);
    expect(update.lines[1]?.question.replies_count).toBe(1);
    expect(update.unseen.map((one) => one.comment.cuid)).toEqual(['new']);
    expect(update.hasMore).toBe(true);
  });

  it('counts no line of "Load more" as a new one, also when the answer of the server reaches the end of "All"', () => {
    const update = withLiveUpdate(list([question('a')], true), [question('new'), question('a'), question('older')], false, 'all');

    expect(update.unseen.map((one) => one.comment.cuid)).toEqual(['new']);
    expect(update.hasMore).toBe(true);
  });

  it('asks again for the threads that show, because a colleague can take some of them out', () => {
    const lines = (count: number) => Array.from({ length: count }, (_, index) => listed(question(`q${index}`)));

    expect(nextPage(lines(20), 'waiting')).toEqual({ limit: 40, offset: 0 });
    expect(nextPage(lines(100), 'waiting')).toEqual({ limit: 100, offset: 20 });
    expect(nextPage(lines(20), 'all')).toEqual({ limit: 20, offset: 20 });
  });
});
