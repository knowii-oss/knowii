import type { NextProgram, Program, ProgramInput, ProgramState } from '@knowii/common';
import { characterCount, isolate, MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM } from '@knowii/common';

/**
 * A program that comes after this one, while a person edits the list (#1868). Without a program, the row waits for the choice
 */
export interface NextRow {
  key: string;
  program: (Pick<NextProgram, 'cuid' | 'title' | 'slug' | 'emoji'> & { state?: ProgramState | undefined }) | null;
  forWhom: string;
}
export type NextDraft = NextRow[];
export type NextErrors = ReadonlyMap<string, string>;

export const nextFieldId = (id: string, key: string, field: 'program' | 'forWhom' | 'up' | 'down'): string => `${id}-next-${key}-${field}`;
export const addNextId = (id: string): string => `${id}-add-next`;

export const nextOf = ({ next_programs = [] }: Pick<Program, 'next_programs'>): NextDraft =>
  next_programs.map(({ cuid, title, slug, emoji, state, for_whom }) => ({
    key: cuid,
    program: { cuid, title, slug, emoji, state },
    forWhom: for_whom,
  }));

let rows = 0;
export const newNextRow = (): NextRow => ({ key: `new-${(rows += 1)}-${Date.now()}`, program: null, forWhom: '' });

export const nextInput = (next: NextDraft): Pick<ProgramInput, 'next_programs'> => ({
  next_programs: next.flatMap(({ program, forWhom }) => (program === null ? [] : [{ program: program.cuid, for_whom: forWhom.trim() }])),
});

/**
 * An empty row counts too: the page then says that something is not saved
 */
const idOf = (next: NextDraft) => JSON.stringify(next.map(({ program, forWhom }) => [program?.cuid ?? null, forWhom.trim()]));
export const isSameNext = (one: NextDraft, other: NextDraft): boolean => idOf(one) === idOf(other);

/**
 * What the server would refuse, by the row and its field. In the order of the page
 */
export function nextErrorsOf(next: NextDraft): Map<string, string> {
  const errors = new Map<string, string>();
  for (const { key, program, forWhom } of next) {
    if (program === null) {
      errors.set(`${key}-program`, 'Choose a program.');
    }
    if (forWhom.trim() === '') {
      errors.set(`${key}-forWhom`, 'Say for whom it is.');
    } else if (characterCount(forWhom) > MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM) {
      errors.set(`${key}-forWhom`, 'This text is too long.');
    }
  }
  return errors;
}

/**
 * The refusals of the server, on the row and the field that they are about. One about the whole list is on the first row
 */
export function refusedNext(errors: Record<string, string[]>, next: NextDraft): Map<string, string> {
  const found = new Map<string, string>();
  for (const [name, [text]] of Object.entries(errors)) {
    const [, at = '0', field] = /^next_programs(?:\.(\d+)(?:\.(program|for_whom))?)?$/.exec(name) ?? [null];
    const row = next[Number(at)];
    if (name.startsWith('next_programs') && row && text !== undefined) {
      found.set(`${row.key}-${field === 'for_whom' ? 'forWhom' : 'program'}`, text);
    }
  }
  return found;
}

/**
 * What a member who did not start one gets of the list, for the page as a member sees it
 */
export const nextShown = (next: NextDraft): NextProgram[] =>
  next.flatMap(({ program, forWhom }) =>
    program === null || (program.state ?? 'published') !== 'published' || forWhom.trim() === ''
      ? []
      : [
          {
            ...{ cuid: program.cuid, title: program.title, slug: program.slug, emoji: program.emoji },
            for_whom: forWhom.trim(),
            can_start: true,
            progress: { started_at: null, completed_at: null },
          },
        ],
  );

/**
 * What changed in the list, as lines for a person
 */
export function nextChanges(before: NextDraft, now: NextDraft): { text: string; before?: string }[] {
  const line = ({ program, forWhom }: NextRow) => `${isolate(program?.title ?? 'No program')}: ${isolate(forWhom.trim())}`;
  const old = new Map(before.map((row) => [row.program?.cuid, row]));
  const kept = new Set(now.map((row) => row.program?.cuid));
  const order = (rows: NextDraft, other: NextDraft) =>
    rows
      .map((row) => row.program?.cuid)
      .filter((cuid) => other.some((row) => row.program?.cuid === cuid))
      .join();
  return [
    ...now.flatMap((row) => {
      const was = old.get(row.program?.cuid);
      return was === undefined
        ? [{ text: `added ${line(row)}` }]
        : was.forWhom.trim() === row.forWhom.trim()
          ? []
          : [{ text: line(row), before: line(was) }];
    }),
    ...before.filter((row) => !kept.has(row.program?.cuid)).map((row) => ({ text: `removed ${line(row)}` })),
    ...(order(before, now) === order(now, before) ? [] : [{ text: 'another order' }]),
  ];
}
