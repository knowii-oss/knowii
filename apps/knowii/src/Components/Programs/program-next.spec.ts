import { describe, expect, it } from 'vitest';
import { MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM } from '@knowii/common';
import { nextProgramOf, programOf } from '@/test-utils/programs';
import type { NextRow } from './program-next';
import { isSameNext, newNextRow, nextChanges, nextErrorsOf, nextInput, nextOf, nextShown, refusedNext } from './program-next';
import { EMPTY_DRAFT, draftOf, mergeMine } from './path-editor';

const [letters, page, choir] = nextOf(
  programOf([], {
    next_programs: [
      nextProgramOf('l', { title: 'Letters', for_whom: 'You write', state: 'published' }),
      nextProgramOf('p', { title: 'One page', for_whom: 'You start', state: 'draft' }),
      nextProgramOf('c', { title: 'Choir', for_whom: 'You sing', state: 'archived' }),
    ],
  }),
) as [NextRow, NextRow, NextRow];
// The names are between two marks that keep their direction
const plain = (text: string) => text.replaceAll(/[\u2066-\u2069]/g, '');

describe('the programs that come next, in the editor (#1868)', () => {
  it('sends the whole list in its order, and an empty one to clear it', () => {
    expect(nextInput([choir, { ...letters, forWhom: ' You write a lot ' }])).toEqual({
      next_programs: [
        { program: 'c', for_whom: 'You sing' },
        { program: 'l', for_whom: 'You write a lot' },
      ],
    });
    expect(nextInput([])).toEqual({ next_programs: [] });
  });

  it('counts an order, a word and an empty row as a change, and spaces around a word as none', () => {
    expect(isSameNext([letters, page], [{ ...letters, forWhom: 'You write ' }, page])).toBe(true);
    expect(isSameNext([letters, page], [page, letters])).toBe(false);
    expect(isSameNext([letters], [{ ...letters, forWhom: 'You' }])).toBe(false);
    expect(isSameNext([], [newNextRow()])).toBe(false);
  });

  it('says at each row what the server would refuse', () => {
    const empty = newNextRow();
    expect([...nextErrorsOf([letters, empty, { ...page, forWhom: 'x'.repeat(MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM + 1) }])]).toEqual([
      [`${empty.key}-program`, 'Choose a program.'],
      [`${empty.key}-forWhom`, 'Say for whom it is.'],
      ['p-forWhom', 'This text is too long.'],
    ]);
    expect(nextErrorsOf([letters, { ...page, forWhom: 'x'.repeat(MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM) }]).size).toBe(0);
  });

  it('puts a refusal of the server on its row, and one about the list on the first row', () => {
    expect([
      ...refusedNext({ 'next_programs.1.program': ['This program is archived'], 'next_programs.0.for_whom': ['Too long'], title: ['No'] }, [
        letters,
        page,
      ]),
    ]).toEqual([
      ['p-program', 'This program is archived'],
      ['l-forWhom', 'Too long'],
    ]);
    expect([...refusedNext({ next_programs: ['3 at most'] }, [letters, page])]).toEqual([['l-program', '3 at most']]);
    expect(refusedNext({ 'next_programs.4.program': ['Gone'], steps: ['No'] }, [letters]).size).toBe(0);
  });

  it('shows to a member the published ones only, never a draft or an archived one', () => {
    expect(nextShown([page, choir, letters, newNextRow(), { ...letters, key: 'x', forWhom: ' ' }]).map(({ cuid }) => cuid)).toEqual(['l']);
    expect(nextShown([letters])[0]).not.toHaveProperty('state');
  });

  it('says what changed, for a person', () => {
    const changes = nextChanges(
      [letters, page, choir],
      [page, { ...letters, forWhom: 'You write a lot' }, { ...newNextRow(), forWhom: 'You' }],
    );
    expect(changes.map(({ text, before }) => [plain(text), before === undefined ? undefined : plain(before)])).toEqual([
      ['Letters: You write a lot', 'Letters: You write'],
      ['added No program: You', undefined],
      ['removed Choir: You sing', undefined],
      ['another order', undefined],
    ]);
    expect(nextChanges([letters], [letters])).toEqual([]);
  });

  it('is a part of its own when two managers save: the list of the one who changed it stays', () => {
    const base = { ...EMPTY_DRAFT, next: [letters] };
    const mine = { ...base, next: [letters, page] };
    const theirs = { ...base, words: { ...base.words, title: 'Another title' } };
    expect(mergeMine(base, mine, theirs).draft).toMatchObject({ next: [letters, page], words: { title: 'Another title' } });
    expect(mergeMine(base, { ...base, words: { ...base.words, title: 'Mine' } }, { ...base, next: [] }).draft).toMatchObject({
      next: [],
      words: { title: 'Mine' },
    });
    expect(draftOf(programOf([])).next).toEqual([]);
  });
});
