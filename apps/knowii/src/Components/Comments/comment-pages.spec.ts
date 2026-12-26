import { describe, expect, it } from 'vitest';
import type { Comment } from '@knowii/common';
import type { LoadedRange } from './comment-pages';
import { commentsOf, firstMissing, joinRanges } from './comment-pages';

const thread = (cuid: string, ...replies: string[]) =>
  ({ cuid, parent_cuid: null, replies: replies.map((reply) => ({ cuid: reply, parent_cuid: cuid })) }) as unknown as Comment;
const range = (from: number, to: number, ...threads: Comment[]): LoadedRange => ({ from, to, threads });
const cuids = (comments: Comment[]) => comments.map(({ cuid, replies }) => [cuid, ...(replies ?? []).map((reply) => reply.cuid)].join(' '));

describe('joinRanges', () => {
  it('puts the ranges in their order, and joins the ones that touch or overlap, each comment once', () => {
    const joined = joinRanges([
      range(6, 8, thread('e'), thread('f')),
      range(0, 2, thread('a', 'a1')),
      range(1, 4, thread('a', 'a1', 'a2', 'a3')),
    ]);

    expect(joined.map(({ from, to, threads }) => [from, to, cuids(threads)])).toEqual([
      [0, 4, ['a a1 a2 a3']],
      [6, 8, ['e', 'f']],
    ]);
  });

  it('keeps the end when the range before it holds the last comment', () => {
    expect(joinRanges([range(0, Infinity, thread('a')), range(0, 1, thread('a'))])).toMatchObject([{ from: 0, to: Infinity }]);
  });
});

it('commentsOf: a thread that two ranges hold is one thread, with the replies of both', () => {
  expect(cuids(commentsOf([range(0, 2, thread('a', 'a1')), range(4, 6, thread('a', 'a4'), thread('b'))]))).toEqual(['a a1 a4', 'b']);
});

it.each<[string, LoadedRange[], ReturnType<typeof firstMissing>]>([
  ['nothing is loaded', [], { from: 0, to: 4 }],
  ['a part is loaded', [range(0, 2)], { from: 2, to: 4 }],
  ['the first one is loaded', [range(0, 4)], { from: 8, to: 10 }],
  ['all is loaded', [range(0, 4), range(6, Infinity)], null],
])('firstMissing: %s', (_name, loaded, missing) => {
  expect(firstMissing([range(0, 4), range(8, 10)], loaded)).toEqual(missing);
});
