import { act, renderHook, waitFor } from '@testing-library/react';
import type { FreePreviewChange, FreePreviewLink, Program, ProgramPageAccess } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { beforeEach, expect, it, vi } from 'vitest';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { closedStepOf, programOf, programStepOf } from '@/test-utils/programs';
import type { EditStep } from './path-editor';
import { draftOf, newStep } from './path-editor';
import { firstToFree, staysFreeText, useFreePreviews } from './use-free-previews';

const routerMock = vi.hoisted(() => ({ reload: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ router: routerMock }));

const api = knowiiApiClient.communities.freePreviews;
const change = vi.spyOn(api, 'change');
const list = vi.spyOn(api, 'list');

const accessOf = (access: ProgramPageAccess['access'], can = access !== 'members'): ProgramPageAccess => ({
  access,
  space_name: 'Writing course',
  can_set_free_preview: can,
});
type Marks = Record<string, ProgramPageAccess['access']>;
/**
 * The program as the server gives it now: `page-a` is the page of the step `a`
 */
const programWith = (marks: Marks): Program =>
  programOf(
    Object.entries(marks).map(([cuid, access]) => programStepOf(cuid, { page_access: accessOf(access) })),
    { state: 'draft', version: 4 },
  );
const stepsOf = (program: Program): EditStep[] => draftOf(program).steps;
const notSaved = (cuid: string, access: ProgramPageAccess['access']): EditStep =>
  newStep({
    type: 'page',
    cuid,
    slug: cuid,
    title: cuid,
    minutes: 5,
    space: { cuid: 'course', slug: 'course', name: 'Writing course' },
    page_access: accessOf(access),
  });

const answer = (changes: FreePreviewChange[]) => ({
  ok: true as const,
  message: '',
  data: changes.map(({ cuid, free_preview }) => ({ cuid, page_access: accessOf(free_preview ? 'free' : 'locked') })),
});
const refusal = (status: number, message: string, errors: Record<string, string[]> = {}) => ({
  ok: false as const,
  status,
  message,
  errors,
});
const listOf = (cuids: string[], nextOffset: number | null = null) => ({
  ok: true as const,
  message: '',
  data: {
    items: cuids.map((cuid): FreePreviewLink => ({ cuid, slug: cuid, title: cuid, type: 'lesson' })),
    pagination: { limit: 100, offset: 0, previousOffset: null, nextOffset, currentPage: 1, pageCount: 1, totalCount: cuids.length },
  },
});
/**
 * An answer that the test gives when it wants
 */
function later<T>() {
  let give: (value: T) => void = () => undefined;
  const promise = new Promise<T>((resolve) => {
    give = resolve;
  });
  return { promise, give };
}

const community = { cuid: 'c1' };
const otherPerson = () => act(() => emitSocketEvent('community.c1', 'community.space_tree.changed', { community_cuid: 'c1' }));

function open(program: Program | null, steps: EditStep[] = program ? stepsOf(program) : []) {
  const hook = renderHook((props: { program: Program | null; steps: EditStep[] }) => useFreePreviews({ community, ...props }), {
    initialProps: { program, steps },
  });
  return {
    ...hook,
    free: () => hook.result.current,
    // By the cuid of the step in the program, or of its page
    access: (cuid: string) => {
      const step = steps.find((one) => one.cuid === cuid || one.page?.cuid === cuid) as EditStep;
      return hook.result.current.accessOf(step)?.access;
    },
    reload: (next: Program) => hook.rerender({ program: next, steps }),
    step: (at: number) => steps[at] as EditStep,
  };
}

beforeEach(() => {
  vi.clearAllMocks();
  routerMock.reload.mockImplementation((options: { onFinish?: () => void }) => options.onFinish?.());
  change.mockImplementation(async (_community, changes) => answer(changes));
  list.mockResolvedValue(listOf([]));
});

it('shows a mark at once, and then what the server says', async () => {
  const wait = later<ReturnType<typeof answer>>();
  change.mockReturnValueOnce(wait.promise);
  const { free, access, step } = open(programWith({ a: 'locked', b: 'free' }));
  let done: Promise<void> = Promise.resolve();
  act(() => {
    done = free().set(step(0), true);
  });
  expect([access('a'), free().busy]).toEqual(['free', 'page-a']);
  // One at a time: a second press while the first one runs does nothing
  await act(() => free().set(step(1), false));
  expect(await free().setMany([{ cuid: 'page-b', free_preview: false }])).toEqual({ text: 'The free preview did not change. Try again.' });
  expect(change).toHaveBeenCalledExactlyOnceWith('c1', [{ cuid: 'page-a', free_preview: true }]);

  wait.give(answer([{ cuid: 'page-a', free_preview: true }]));
  await act(() => done);
  expect([access('a'), access('b'), free().busy, free().changes]).toEqual(['free', 'free', null, 1]);
  expect(free().notes.get('page-a')).toEqual({ text: 'This lesson is free now.', isError: false });
  await act(() => free().set(step(0), false));
  expect(access('a')).toBe('locked');
  expect(free().notes.get('page-a')?.text).toBe('This lesson is not free any more.');
  expect(routerMock.reload).not.toHaveBeenCalled();
});

it.each([
  [
    refusal(422, 'A space has at most 20 free previews. Take one away first.', { pages: ['x'] }),
    'A space has at most 20 free previews. Take one away first.',
    true,
  ],
  [refusal(422, 'You cannot open this page any more.', { 'pages.0': ['x'] }), 'You cannot open this page any more.', false],
  [refusal(0, ''), 'The free preview did not change: no connection. Try again.', false],
  [refusal(500, 'We could not change the free preview. Try again.'), 'We could not change the free preview. Try again.', false],
])('goes back to what it was when the server refuses, and says why', async (refused, text, isLimit) => {
  change.mockResolvedValue(refused);
  const { free, access, step } = open(programWith({ a: 'locked' }));
  await act(() => free().set(step(0), true));
  expect([access('a'), free().changes]).toEqual(['locked', 0]);
  expect(free().notes.get('page-a')).toEqual({ text, isError: true, isLimit });
  expect((await act(() => free().setMany([{ cuid: 'page-a', free_preview: true }])))?.text).toBe(text);
  expect(free().last).toBeNull();
});

it('gives the page that the server did not take, once the program of now is there', async () => {
  const program = programWith({ a: 'locked', b: 'locked' });
  const { free, step, reload } = open(program);
  const pages = ['page-a', 'page-b'].map((cuid) => ({ cuid, free_preview: true }));
  change.mockResolvedValue(refusal(422, 'You cannot open this page any more.', { 'pages.1': ['x'] }));
  let loaded: () => void = () => undefined;
  routerMock.reload.mockImplementationOnce(({ onFinish }: { onFinish: () => void }) => {
    loaded = onFinish;
  });
  const answered = vi.fn();
  await act(async () => void free().setMany(pages).then(answered));
  expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['program'] }));
  expect(answered).not.toHaveBeenCalled();
  expect([free().lostOf(step(0)), free().lostOf(step(1))]).toEqual([null, null]);

  // The draft has the step of before: the program of now says that it is deleted, or closed for this person
  const now = programStepOf('b', { gone: true, can_open: false, target: null });
  reload(programOf([programStepOf('a'), now], { state: 'draft', version: 4 }));
  await act(async () => loaded());
  expect(answered).toHaveBeenCalledExactlyOnceWith({ text: 'You cannot open this page any more.', cuid: 'page-b' });
  expect([free().lostOf(step(0)), free().lostOf(step(1))]).toEqual([null, 'deleted']);
  reload(programOf([closedStepOf('a'), programStepOf('b')], { state: 'draft', version: 4 }));
  expect([free().lostOf(step(0)), free().lostOf(step(1))]).toEqual(['closed', null]);

  // A program that was never saved has nothing to load, and a refusal without a place neither
  const isNew = open(null, [notSaved('new', 'locked')]);
  change.mockResolvedValue(refusal(422, 'x', { 'pages.0': ['x'] }));
  expect(await act(() => isNew.free().setMany([{ cuid: 'new', free_preview: true }]))).toEqual({ text: 'x', cuid: 'new' });
  change.mockResolvedValue(refusal(422, 'x', { pages: ['x'] }));
  expect(await act(() => free().setMany(pages))).toEqual({ text: 'x' });
  expect(routerMock.reload).toHaveBeenCalledOnce();
});

it('says what a change of several did, and gives the way back', async () => {
  const { free, access } = open(programWith({ a: 'locked', b: 'locked', c: 'free' }));
  await act(async () => {
    await free().setMany([
      { cuid: 'page-a', free_preview: true },
      { cuid: 'page-b', free_preview: true },
      { cuid: 'page-c', free_preview: false },
    ]);
  });
  expect(free().last?.text).toBe('2 steps are free now. 1 step is not free any more.');
  await act(async () => {
    await free().setMany(free().last?.back ?? []);
  });
  expect(['a', 'b', 'c'].map(access)).toEqual(['locked', 'locked', 'free']);
  expect(free().last?.text).toBe('1 step is free now. 2 steps are not free any more.');
});

it('has one truth when two people change the same mark: the last answer of the server wins on both screens', async () => {
  // Both pages show the same program. The server keeps one mark, and tells the page of the other person
  const mine = open(programWith({ a: 'locked' }));
  const theirs = open(programWith({ a: 'locked' }));
  await act(() => mine.free().set(mine.step(0), true));
  theirs.reload(programWith({ a: 'free' }));
  expect([mine.access('a'), theirs.access('a')]).toEqual(['free', 'free']);
  await act(() => theirs.free().set(theirs.step(0), false));
  mine.reload(programWith({ a: 'locked' }));
  expect([mine.access('a'), theirs.access('a')]).toEqual(['locked', 'locked']);
  // The check of each page is an old one after each change
  expect([mine.free().changes, theirs.free().changes]).toEqual([2, 2]);
});

it('asks again after its own change when another person changed something at the same time', async () => {
  const wait = later<ReturnType<typeof answer>>();
  change.mockReturnValueOnce(wait.promise);
  const { free, access, step, reload } = open(programWith({ a: 'locked', b: 'locked' }));
  let done: Promise<void> = Promise.resolve();
  act(() => {
    done = free().set(step(0), true);
  });
  otherPerson();
  // The page of after their change comes before the answer
  reload(programWith({ a: 'locked', b: 'free' }));
  expect([access('a'), access('b')]).toEqual(['free', 'free']);
  wait.give(answer([{ cuid: 'page-a', free_preview: true }]));
  await act(() => done);
  expect(access('a')).toBe('free');
  expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({ only: ['program'] });
  reload(programWith({ a: 'locked', b: 'free' }));
  expect(access('a')).toBe('locked');

  // Their change came before this one, but its page is still on its way
  otherPerson();
  await act(() => free().set(step(0), true));
  expect(routerMock.reload).toHaveBeenCalledTimes(2);
  reload(programWith({ a: 'free', b: 'free' }));
  await act(() => free().set(step(0), false));
  expect(routerMock.reload).toHaveBeenCalledTimes(2);
});

it('knows the marks of the steps that are not saved: from the picker, from its answers and from the list after a live event', async () => {
  const program = programWith({ a: 'locked' });
  const steps = [...stepsOf(program), notSaved('new', 'hidden'), notSaved('other', 'free'), notSaved('open', 'members')];
  const { free, access, step, reload } = open(program, steps);
  expect(['new', 'other', 'open'].map(access)).toEqual(['hidden', 'free', 'members']);
  await act(() => free().set(step(1), true));
  expect(access('new')).toBe('free');
  // The program of the page does not have the step: it says nothing of it
  reload(programWith({ a: 'locked' }));
  expect(access('new')).toBe('free');
  expect(list).not.toHaveBeenCalled();

  // Another person closed one and made the other free, on the second page of the list
  list.mockResolvedValueOnce(listOf(['somewhere'], 100)).mockResolvedValueOnce(listOf(['new']));
  otherPerson();
  reload(programWith({ a: 'locked' }));
  await waitFor(() => expect(access('other')).toBe('hidden'));
  expect(['new', 'open'].map(access)).toEqual(['free', 'members']);
  expect(list.mock.calls).toEqual([
    ['c1', 100, 0],
    ['c1', 100, 100],
  ]);

  // A list that does not load, or that was asked before an answer, changes nothing
  list.mockResolvedValueOnce(refusal(0, ''));
  await act(() => free().refresh());
  expect(access('new')).toBe('free');
  const old = later<ReturnType<typeof listOf>>();
  list.mockReturnValueOnce(old.promise);
  let asked: Promise<void> = Promise.resolve();
  act(() => {
    asked = free().refresh();
  });
  await act(() => free().set(step(1), false));
  old.give(listOf(['new']));
  await act(() => asked);
  expect(access('new')).toBe('locked');
});

it('asks for the list again after its own change, when another person changed something at the same time', async () => {
  const wait = later<ReturnType<typeof answer>>();
  change.mockReturnValueOnce(wait.promise);
  const { free, access, step } = open(null, [notSaved('new', 'locked'), notSaved('other', 'free')]);
  let done: Promise<void> = Promise.resolve();
  act(() => {
    done = free().set(step(0), true);
  });
  // The list of their change is asked before the answer, so it does not count
  otherPerson();
  list.mockResolvedValue(listOf(['new']));
  wait.give(answer([{ cuid: 'new', free_preview: true }]));
  await act(() => done);
  await waitFor(() => expect(access('other')).toBe('hidden'));
  expect(access('new')).toBe('free');
  expect(list).toHaveBeenCalledTimes(2);
});

it('counts a change of a mark, and not a step that comes', () => {
  const { free, reload } = open(programWith({ a: 'locked' }));
  reload(programWith({ a: 'locked', b: 'free' }));
  expect(free().changes).toBe(0);
  reload(programWith({ a: 'locked', b: 'locked' }));
  expect(free().changes).toBe(1);
});

it('takes the words of the last press away when a new one begins', async () => {
  const { free, step } = open(programWith({ a: 'locked' }));
  await act(() => free().set(step(0), true));
  const wait = later<ReturnType<typeof answer>>();
  change.mockReturnValueOnce(wait.promise);
  let done: Promise<void> = Promise.resolve();
  act(() => {
    done = free().set(step(0), false);
  });
  expect(free().notes.get('page-a')).toBeUndefined();
  wait.give(answer([{ cuid: 'page-a', free_preview: false }]));
  await act(() => done);
  expect(free().notes.get('page-a')?.text).toBe('This lesson is not free any more.');
});

it('asks for no list when each step is saved, and works in a program that was never saved', async () => {
  open(programWith({ a: 'free' }));
  otherPerson();
  expect(list).not.toHaveBeenCalled();

  const { free, access, step } = open(null, [notSaved('new', 'locked')]);
  otherPerson();
  // The list of after the change has it
  list.mockResolvedValue(listOf(['new']));
  await act(() => free().set(step(0), true));
  expect(access('new')).toBe('free');
  expect(routerMock.reload).not.toHaveBeenCalled();
});

it('offers the first three steps that count, of those that can be free', () => {
  const steps = stepsOf(
    programOf([
      programStepOf('a', { page_access: accessOf('free') }),
      programStepOf('go-further', { required: false, page_access: accessOf('locked') }),
      programStepOf('b', { page_access: accessOf('locked') }),
      programStepOf('c', { page_access: accessOf('members') }),
      programStepOf('d', { page_access: accessOf('locked') }),
    ]),
  );
  expect(firstToFree(steps, (step) => step.access)).toEqual(['page-b']);
});

it('says what stays free, by kind', () => {
  const steps = stepsOf(
    programOf([
      programStepOf('a', { page_access: accessOf('free') }),
      programStepOf('b', { type: 'page', page_access: accessOf('free') }),
      programStepOf('c', { page_access: accessOf('locked') }),
    ]),
  );
  const said = (some: EditStep[]) => staysFreeText(some, (step) => step.access);
  expect(said(steps)).toBe('The free lessons and pages stay free. You can change this on each of them.');
  expect(said(steps.slice(1))).toBe('The free pages stay free. You can change this on each of them.');
  expect(said(steps.slice(2))).toBeNull();
});
