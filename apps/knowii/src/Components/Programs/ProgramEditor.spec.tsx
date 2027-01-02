import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type {
  ApiReplaceResult,
  Paginated,
  Program,
  ProgramChanges,
  ProgramCheckLine,
  ProgramInput,
  ProgramStage,
  ProgramStep,
  ProgramStepInput,
  ProgramTarget,
} from '@knowii/common';
import {
  AppDataProvider,
  characterCount,
  knowiiApiClient,
  MAX_LENGTH_PROGRAM_STAGE_RESULT,
  MAX_LENGTH_PROGRAM_STAGE_TEXT,
  MAX_LENGTH_PROGRAM_STAGE_TITLE,
  MAX_STAGES_PER_PROGRAM,
} from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { badgeWith } from '@/test-utils/badges';
import { closedStepOf, nextProgramOf, programOf, PROGRAM_COMMUNITY, programStageOf, programStepOf, stagedOf } from '@/test-utils/programs';
import { write } from '@/test-utils/write';
import { ProgramEditor } from './ProgramEditor';
import * as samePage from '@/same-page';
import { draftKey, readDraft } from './stored-draft';

type Listener = (event: { detail: { visit: { only: string[]; except: string[]; url: URL } }; preventDefault: () => void }) => void;
const routerMock = vi.hoisted(() => ({
  reload: vi.fn(),
  listeners: new Set<Listener>(),
  on: vi.fn((name: string, listener: Listener) => {
    if (name === 'before') {
      routerMock.listeners.add(listener);
    }
    return () => routerMock.listeners.delete(listener);
  }),
  replace: vi.fn(),
  visit: vi.fn(),
}));
vi.mock('@inertiajs/react', () => ({
  router: routerMock,
  Link: ({ children, preserveState: _state, ...props }: React.ComponentProps<'a'> & { preserveState?: boolean }) => (
    <a {...props}>{children}</a>
  ),
}));

const api = knowiiApiClient.communities.programs;
const calls = {
  create: vi.spyOn(api, 'create'),
  update: vi.spyOn(api, 'update'),
  publish: vi.spyOn(api, 'publish'),
  unpublish: vi.spyOn(api, 'unpublish'),
  archive: vi.spyOn(api, 'archive'),
  list: vi.spyOn(api, 'list'),
  remove: vi.spyOn(api, 'remove'),
  findTargets: vi.spyOn(api, 'findTargets'),
  targetCourse: vi.spyOn(api, 'targetCourse'),
  check: vi.spyOn(api, 'check'),
  groups: vi.spyOn(knowiiApiClient.communities.accessGroups, 'list'),
};

const newAddress = vi.spyOn(samePage, 'addressOfNewItem');

let previousRoute: unknown;
beforeAll(() => {
  previousRoute = (globalThis as { route?: unknown }).route;
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`,
    writable: true,
  });
  Element.prototype.scrollIntoView = vi.fn();
});
afterAll(() => {
  Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
});

const PAGES: ProgramTarget[] = ['Why notes are lost', 'The words that we use', 'A weekly review'].map((title, at) => ({
  type: 'page',
  cuid: `pg${at}`,
  slug: `pg${at}`,
  title,
  minutes: 5,
  space: { cuid: 'guides', slug: 'guides', name: 'Guides' },
}));

const groupOf = (cuid: string, name: string, members_count: number) => ({
  cuid,
  name,
  description: '',
  members_count,
  for_new_members: false,
  created_at: '2026-01-01',
});
const GROUPS = [groupOf('g1', 'Editors', 4), groupOf('g2', 'Gold', 38)];

// The other programs of the community, for "What comes next"
const OTHERS = (['published', 'draft', 'archived', 'published'] as const).map((state, at) =>
  programOf([], {
    cuid: `other-${at}`,
    title: ['Letters', 'One page', 'Old choir', 'For the choir'][at] ?? '',
    state,
    emoji: '',
    ...(at === 3 ? { door: 'groups' } : {}),
  }),
);

const managed = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep =>
  programStepOf(cuid, { own_title: null, target_title: `Step ${cuid}`, gone: false, ...changes });
const closed = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep =>
  closedStepOf(cuid, { own_title: null, target_title: null, gone: false, ...changes });
const stored = (steps: ProgramStep[], changes: Partial<Program> = {}): Program =>
  programOf(steps, { state: 'draft', version: 4, published_at: null, ...changes });
const three = () => stored([managed('a'), managed('b'), managed('c')]);

/**
 * The program as the server stores it after this body
 */
function savedAs(before: Program, input: ProgramInput | ProgramChanges): Program {
  const {
    stages,
    expected_version: _version,
    door,
    access_groups,
    way_in_name,
    way_in_url,
    next_programs,
    ...words
  } = input as ProgramChanges;
  const old = new Map((before.stages ?? []).flatMap((stage) => stage.steps).map((step) => [step.cuid, step]));
  let made = 0;
  const stepsAfter = (entries: ProgramStepInput[]) =>
    entries.map((entry): ProgramStep => {
      const kept = entry.cuid === undefined ? undefined : old.get(entry.cuid);
      const page = entry.target?.type === 'page' ? PAGES.find((one) => one.cuid === (entry.target as { cuid: string }).cuid) : undefined;
      const title = entry.title ?? null;
      const words = { own_title: title, minutes: entry.minutes ?? null, required: entry.required ?? true, only_if: entry.only_if ?? null };
      if (kept) {
        return { ...kept, ...words, title: title ?? kept.target_title ?? null };
      }
      return managed(`saved-${made++}`, {
        ...words,
        title: title ?? page?.title ?? null,
        target_title: page?.title ?? null,
        ...(entry.target?.type === 'link' ? { type: 'link', target: entry.target } : { type: 'page' }),
      });
    });
  const storedStages = stages?.map((entry, at): ProgramStage => {
    const kept = before.stages?.find((stage) => stage.cuid === entry.cuid);
    return programStageOf(kept?.cuid ?? (at === 0 && !before.stages?.length ? 's1' : `saved-stage-${at}`), stepsAfter(entry.steps), {
      title: stages.length > 1 ? (entry.title ?? null) : null,
      text: entry.text ?? null,
      result: entry.result ?? null,
    });
  });
  return stored([], {
    ...before,
    ...Object.fromEntries(Object.entries(words).filter(([, value]) => value !== undefined)),
    emoji: words.emoji === undefined ? before.emoji : (words.emoji ?? ''),
    version: (before.version ?? 0) + 1,
    ...(storedStages === undefined ? {} : { stages: storedStages }),
    ...(next_programs === undefined
      ? {}
      : {
          next_programs: next_programs.map(({ program, for_whom }) =>
            nextProgramOf(program, { title: OTHERS.find(({ cuid }) => cuid === program)?.title ?? '', for_whom, state: 'published' }),
          ),
        }),
    // As ProgramDoor.php: a program for every member has no group and no link
    ...(door === undefined
      ? {}
      : {
          door,
          access_groups:
            door === 'members' ? [] : GROUPS.filter(({ cuid }) => access_groups?.includes(cuid)).map(({ cuid, name }) => ({ cuid, name })),
          way_in_name: door === 'members' ? null : (way_in_name ?? null),
          way_in_url: door === 'members' ? null : (way_in_url ?? null),
        }),
  });
}

/**
 * What the server refuses in the body of a path: SaveProgramPath, ProgramPathInputRules and ProgramPublication. A save here that
 * the real server refuses is a fault of the editor
 */
function refusedIn(before: Program, input: ProgramInput | ProgramChanges): Record<string, string[]> {
  const { stages, way_in_name, way_in_url } = input;
  const errors: Record<string, string[]> = {};
  const refuse = (is: boolean, place: string, message: string) => {
    if (is) {
      errors[place] = [message];
    }
  };
  // As ProgramDoor.php: the link has its words and its address, or it is not there
  refuse(Boolean(way_in_name) && !way_in_url, 'way_in_url', 'Write the web address of the link');
  refuse(!way_in_name && Boolean(way_in_url), 'way_in_name', 'Write the words of the link');
  if (stages === undefined) {
    return errors;
  }
  const [storedStages, storedSteps] = [before.stages ?? [], (before.stages ?? []).flatMap((stage) => stage.steps)];
  const seen = new Set<string>();
  const checkRow = (rows: { cuid: string }[], cuid: string | undefined, place: string) => {
    refuse(cuid !== undefined && !rows.some((one) => one.cuid === cuid), `${place}.cuid`, 'This is not in the program');
    refuse(cuid !== undefined && seen.has(cuid), `${place}.cuid`, 'It is in the path twice');
    seen.add(cuid ?? '');
  };
  refuse(stages.length > MAX_STAGES_PER_PROGRAM, 'stages', 'A program can have at most 12 stages');
  stages.forEach(({ cuid, title, text, result, steps }, at) => {
    const place = `stages.${at}`;
    checkRow(storedStages, cuid, place);
    refuse(stages.length === 1 && Boolean(title), `${place}.title`, 'A program with one stage has no stage title');
    refuse(characterCount(title ?? '') > MAX_LENGTH_PROGRAM_STAGE_TITLE, `${place}.title`, 'The title is too long');
    refuse(characterCount(text ?? '') > MAX_LENGTH_PROGRAM_STAGE_TEXT, `${place}.text`, 'The text is too long');
    refuse(characterCount(result ?? '') > MAX_LENGTH_PROGRAM_STAGE_RESULT, `${place}.result`, 'The result is too long');
    if (before.state === 'published' && stages.length > 1) {
      refuse(!title, `${place}.title`, `Write the title of stage ${at + 1}.`);
      refuse(!result, `${place}.result`, `Write the result of stage ${at + 1}.`);
      refuse(!steps.some((step) => step.required !== false), `${place}.steps`, `Choose a required step in stage ${at + 1}.`);
    }
    steps.forEach((step, index) => {
      const stepPlace = `${place}.steps.${index}`;
      const kept = storedSteps.find((one) => one.cuid === step.cuid);
      checkRow(storedSteps, step.cuid, stepPlace);
      refuse(step.cuid === undefined && step.target === undefined, `${stepPlace}.target`, 'Choose what the step points at');
      refuse((step.target?.type ?? kept?.type) === 'link' && !step.title, `${stepPlace}.title`, 'Write a title for this link');
      refuse(step.required !== false && Boolean(step.only_if), `${stepPlace}.only_if`, 'Only an optional step can have an "only if" line');
    });
  });
  const isEmpty = !stages.some((stage) => stage.steps.some((step) => step.required !== false));
  refuse(before.state === 'published' && isEmpty, 'stages', 'Choose at least one required step.');
  return errors;
}

const NEW = stored([], { title: '', emoji: '', outcome: null, version: 0, stages: [] });
const refusal = (status: number, message: string, errors: Record<string, string[]> = {}) => ({
  ok: false as const,
  status,
  message,
  errors,
});

let server: Program;
beforeEach(() => {
  vi.clearAllMocks();
  window.sessionStorage.clear();
  routerMock.listeners.clear();
  server = NEW;
  const save = (input: ProgramInput | ProgramChanges): ApiReplaceResult<Program> => {
    const errors = refusedIn(server, input);
    const [first] = Object.values(errors);
    if (first) {
      return refusal(422, first.join(), errors);
    }
    server = savedAs(server, input);
    return { ok: true, message: '', data: server };
  };
  calls.create.mockImplementation(async (_community, input) => save(input) as Awaited<ReturnType<typeof api.create>>);
  calls.update.mockImplementation(async (_community, _program, input) =>
    input.expected_version === server.version ? save(input) : { ...refusal(409, 'Changed'), current: server },
  );
  calls.publish.mockImplementation(async () => {
    server = { ...server, state: 'published', version: (server.version ?? 0) + 1 };
    return { ok: true, message: '', data: server };
  });
  calls.unpublish.mockImplementation(async () => {
    server = { ...server, state: 'draft', version: (server.version ?? 0) + 1 };
    return { ok: true, message: '', data: server };
  });
  calls.archive.mockImplementation(async () => {
    server = { ...server, state: 'archived', archived: true, start_here_for: null, version: (server.version ?? 0) + 1 };
    return { ok: true, message: '', data: server };
  });
  calls.list.mockResolvedValue({ ok: true, message: '', data: { items: OTHERS } as Paginated<Program> });
  calls.remove.mockResolvedValue({ ok: true, message: '', data: undefined });
  calls.check.mockResolvedValue({ ok: true, message: '', data: [] });
  calls.groups.mockResolvedValue({ ok: true, message: '', data: GROUPS });
  calls.findTargets.mockResolvedValue({
    ok: true,
    message: '',
    data: { courses: [], pages: PAGES, events: [], resources: [], spaces: [] },
  });
});

const pageOf = (program: Program | null, account = 'u1', canPublishAgain = true) => (
  <AppDataProvider>
    <main>
      <ProgramEditor account={account} community={PROGRAM_COMMUNITY} program={program} canPublishAgain={canPublishAgain} />
    </main>
    <Toaster />
  </AppDataProvider>
);
function open(program: Program | null, canPublishAgain = true) {
  if (program !== null) {
    server = program;
  }
  return { user: userEvent.setup(), ...render(pageOf(program, 'u1', canPublishAgain)) };
}

const title = () => screen.getByRole('textbox', { name: 'Title' });
const outcome = () => screen.getByRole('textbox', { name: 'At the end:' });
const button = (name: string | RegExp) => screen.getByRole('button', { name });
const bar = () => within(screen.getByRole('group', { name: 'Save the program' }));
const status = () => bar().getByRole('status');
const rows = () => within(screen.getByRole('list', { name: 'Steps' })).getAllByRole('listitem');
/**
 * The whole text of the bar: a longer sentence is another one
 */
const saysOnly = (text: string) => waitFor(() => expect(status().textContent).toBe(text));
const row = (name: string) => within(screen.getByRole('list', { name: 'Steps' })).getByRole('button', { name });
const rowTitles = () => rows().map((item) => item.querySelector('button[aria-expanded]')?.textContent);
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
const stepsSent = (call: ProgramInput | ProgramChanges | undefined) => call?.stages?.[0]?.steps;

async function backToDraft(user: ReturnType<typeof userEvent.setup>) {
  await user.click(button('More for this program'));
  const item = await screen.findByRole('menuitem', { name: 'Back to draft' });
  // 44 px high on a touch screen
  expect(item).toHaveClass('touch-target');
  await user.click(item);
  await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Back to draft' }));
}

// The page asks what the plan does not give, and a refused answer never takes the place of the editor (#1910)
const noticeIsReadAgain = (times: number) => {
  const asked = routerMock.reload.mock.calls.map(([options]) => options as { only: string[]; onHttpException?: () => unknown });
  expect(asked.map(({ only }) => only)).toEqual(Array.from({ length: times }, () => ['closed_gates']));
  expect(asked.every((one) => one.onHttpException?.() === false)).toBe(true);
};

/**
 * A person cannot press a field before: the window covers the page while it fades, and gives the focus back when it goes
 */
const windowIsGone = () => waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

describe('a first program', () => {
  it('names a course to start from until it has a step, and never for a program that is stored', async () => {
    const withCourse = (program: Program | null) => (
      <AppDataProvider>
        <ProgramEditor
          account="u1"
          community={PROGRAM_COMMUNITY}
          program={program}
          course={{ count: 1, name: 'Guitar basics', slug: 'guitar' }}
        />
      </AppDataProvider>
    );
    const { unmount } = render(withCourse(null));
    expect(screen.getByRole('link', { name: 'Guitar basics' })).toBeInTheDocument();
    await userEvent.click(button('Add steps'));
    const picker = within(await screen.findByRole('dialog', { name: 'Add steps' }));
    await userEvent.click((await picker.findAllByRole('checkbox'))[0]!);
    await userEvent.click(picker.getByRole('button', { name: /^Add 1/ }));
    await waitFor(() => expect(rows()).toHaveLength(1));
    expect(screen.queryByRole('link', { name: 'Guitar basics' })).toBeNull();
    unmount();

    window.sessionStorage.clear();
    render(withCourse(programOf([])));
    expect(screen.queryByRole('link', { name: 'Guitar basics' })).toBeNull();
  });

  it('is made with the keyboard alone, and nothing is sent before the save', async () => {
    const { user } = open(null);
    expect(title()).toHaveFocus();
    // Its label stays in view when the browser scrolls to a field
    expect(title()).toHaveClass('scroll-mt-14');
    expect(status()).toHaveTextContent('Not saved yet');
    await user.paste('Notes that work');
    await user.tab();
    expect(outcome()).toHaveFocus();
    await user.paste('ten notes');
    await user.keyboard('{Tab}{Tab}{Tab}');
    expect(button('Add steps')).toHaveFocus();
    await user.keyboard('{Enter}');

    const picker = within(await screen.findByRole('dialog', { name: 'Add steps' }));
    await waitFor(() => expect(picker.getByRole('textbox', { name: 'Search, or paste a web address' })).toHaveFocus());
    await picker.findByRole('checkbox', { name: /Why notes are lost/ });
    await user.keyboard('{ArrowDown} {ArrowDown} {ArrowDown} {Enter}');
    await waitFor(() => expect(rowTitles()).toEqual(['Why notes are lost', 'The words that we use', 'A weekly review']));
    // The first "Add steps" went away with the empty list
    await waitFor(() => expect(button('Add steps')).toHaveFocus());
    expect(status()).toHaveTextContent('3 steps added');
    for (const call of [calls.create, calls.update, calls.publish]) {
      expect(call).not.toHaveBeenCalled();
    }
  });

  it('is sent and public with "Publish", and the page is the one of this program then', async () => {
    const { user } = open(null);
    await write(title(), 'Notes that work');
    await write(outcome(), 'ten notes');
    await user.click(button('Add steps'));
    const picker = within(await screen.findByRole('dialog', { name: 'Add steps' }));
    await picker.findByRole('checkbox', { name: /Why notes are lost/ });
    await user.keyboard('{ArrowDown} {ArrowDown} {ArrowDown} {Enter}');
    await waitFor(() => expect(rows()).toHaveLength(3));
    // The window gives the focus back after it closed. A press before that would race with it for the focus
    await waitFor(() => expect(button('Add steps')).toHaveFocus());

    await user.click(button('Publish'));
    await saysOnly('Published');
    expect(calls.create).toHaveBeenCalledExactlyOnceWith('c1', {
      title: 'Notes that work',
      outcome: 'ten notes',
      stages: [
        {
          title: null,
          text: null,
          result: null,
          steps: PAGES.map((page) => ({
            target: { type: 'page', cuid: page.cuid },
            title: null,
            minutes: 5,
            required: true,
            only_if: null,
          })),
        },
      ],
    });
    expect(calls.publish).toHaveBeenCalledExactlyOnceWith('c1', 'p1', { expected_version: server.version! - 1 });
    // "Publish" is gone, and the page is now the page of this program
    await waitFor(() => expect(button('Save')).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
    // The bar says it, and no message covers the bar
    expect(bar().getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/tests/notes-that-work');
    expect(screen.getAllByRole('link', { name: 'Open the program' })).toHaveLength(1);
    expect(screen.queryByText(/Every member can see it/)).toBeNull();
    // The new address is still this page, with what the person typed in it
    expect(newAddress).toHaveBeenNthCalledWith(1, expect.any(String), '/programs.edit/tests/notes-that-work');
    expect(routerMock.replace).toHaveBeenLastCalledWith(
      expect.objectContaining({ url: '/programs.edit/tests/notes-that-work', preserveState: true, preserveScroll: true }),
    );
    expect(await violations()).toEqual([]);
  });

  it('says what is missing only after "Publish", and each line goes to its place', async () => {
    const { user } = open(null);
    expect(screen.queryByRole('alert')).toBeNull();
    await user.click(button('Publish'));
    expect(title()).toHaveFocus();
    expect(bar().getByText('3 things are missing before you can publish:')).toBeInTheDocument();
    await user.click(button('Add a step.'));
    expect(button('Add steps')).toHaveFocus();
    await user.click(button('Say what the person has at the end.'));
    expect(outcome()).toHaveFocus();
    expect(outcome()).toHaveAccessibleDescription(/^Say what the person has at the end\./);
    await user.keyboard('ten notes');
    expect(bar().queryByRole('button', { name: 'Say what the person has at the end.' })).toBeNull();
    expect(calls.create).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);
  });

  it('is saved as a draft with a title only, and not without one', async () => {
    const { user } = open(null);
    await user.click(button('Save the draft'));
    expect(title()).toHaveFocus();
    expect(status()).toHaveTextContent('Not saved: write a title first.');
    await user.keyboard('Notes');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(calls.create).toHaveBeenCalledExactlyOnceWith('c1', { title: 'Notes' });
    // The second save changes the program that the first one made
    await write(outcome(), 'ten notes');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenCalledExactlyOnceWith('c1', 'p1', { outcome: 'ten notes', expected_version: 1 }));
  });

  it.each([
    [refusal(0, ''), 'Saved as a draft. Not published: no connection.'],
    [refusal(500, 'We could not publish the program. Try again.'), 'Saved as a draft. We could not publish the program. Try again.'],
    // A rule of the server, with any status
    [{ ...refusal(403, 'Your plan has 3 programs.'), isRule: true as const }, 'Saved as a draft. Not published: Your plan has 3 programs.'],
    // The message is general, and the field says what to do
    [
      { ...refusal(422, 'The program cannot be published yet'), errors: { groups: ['Choose at least one group.'] }, isRule: true as const },
      'Saved as a draft. Not published: Choose at least one group.',
    ],
  ])('stays a draft with everything in it when the publication fails: %o', async (answer, words) => {
    const { user } = open(three());
    calls.publish.mockResolvedValueOnce(answer);
    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent(words));
    expect(button('Publish')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /See the plans/ })).toBeNull();
  });

  it('says that the plan of the community has no programs, with the way to the plans beside the page (#1910)', async () => {
    const { user } = open(three());
    calls.publish.mockResolvedValueOnce({ ...refusal(403, 'Programs are in the plan Oak.'), isRule: true, planUrl: '/tests/plan' });
    await user.click(button('Publish'));
    await saysOnly('Saved as a draft. Not published: Programs are in the plan Oak.');
    const link = screen.getByRole('link', { name: 'See the plans (in a new tab)' });
    expect(link).toHaveAttribute('href', '/tests/plan');
    expect(link).toHaveAttribute('target', '_blank');
    // The notice of the page can be older than this answer
    noticeIsReadAgain(1);
    expect(await violations()).toEqual([]);

    // It goes with its note
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(screen.queryByRole('link', { name: /See the plans/ })).toBeNull();
  });
});

describe('the steps', () => {
  it('moves a step with the buttons and with "Place": the focus stays with it, and the place is said', async () => {
    const { user } = open(three());
    await user.click(button('Move down: Step a'));
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    expect(button('Move down: Step a')).toHaveFocus();
    expect(status()).toHaveTextContent('Now step 2 of 3, after: Step b');

    await user.click(row('Step a'));
    await user.click(button(/^Place of .?Step a.?: /));
    // Each step has the number that the members see
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
      'First',
      'After: 1. Step b',
      'After: 3. Step c',
    ]);
    await user.click(await screen.findByRole('option', { name: 'First' }));
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    await waitFor(() => expect(row('Step a')).toHaveFocus());
    // The first step stays under the keyboard, and does not move up
    expect(button('Move up: Step a')).toHaveAttribute('aria-disabled', 'true');
    await user.click(button('Move down: Step a'));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(stepsSent(calls.update.mock.calls[0]?.[2])?.map((step) => step.cuid)).toEqual(['b', 'a', 'c']));
  });

  it('gives no number to an optional step in "Place"', async () => {
    const { user } = open(stored([managed('a'), managed('b', { required: false }), managed('c')]));
    await user.click(row('Step a'));
    await user.click(button(/^Place of .?Step a.?: /));
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
      'First',
      'After: Step b',
      'After: 2. Step c',
    ]);
  });

  it('brings the step that opens into view, and not the one that closes', async () => {
    const { user } = open(three());
    const scrolled = vi.mocked(Element.prototype.scrollIntoView);
    scrolled.mockClear();
    await user.click(row('Step c'));
    await waitFor(() => expect(scrolled).toHaveBeenCalledWith({ block: 'nearest' }));
    expect(scrolled.mock.contexts.at(-1)).toBe(rows()[2]);
    scrolled.mockClear();
    await user.click(row('Step c'));
    await new Promise((resolve) => requestAnimationFrame(resolve));
    expect(scrolled).not.toHaveBeenCalled();
  });

  it('removes a step without a question, and Undo or Ctrl+Z brings it back', async () => {
    const { user } = open(three());
    await user.click(row('Step b'));
    await user.click(button('Remove'));
    expect(rowTitles()).toEqual(['Step a', 'Step c']);
    await waitFor(() => expect(row('Step c')).toHaveFocus());
    expect(screen.queryByRole('dialog')).toBeNull();

    await user.keyboard('{Control>}z{/Control}');
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    await waitFor(() => expect(row('Step b')).toHaveFocus());
    expect(status()).toHaveTextContent('Undone: removing Step b');
    expect(bar().queryByRole('button', { name: /^Undo/ })).toBeNull();
  });

  it('leaves Ctrl+Z to the field that has the focus', async () => {
    const { user } = open(three());
    await user.click(button('Move down: Step a'));
    await user.click(title());
    await user.keyboard('{Control>}z{/Control}');
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    await user.click(button('Undo: moving Step a'));
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
  });

  it('changes the words of a step in its place, and Escape goes back to its title', async () => {
    const { user } = open(three());
    await user.click(row('Step b'));
    const panel = within(screen.getByRole('group', { name: 'Change: Step b' }));
    const own = panel.getByRole('textbox', { name: 'Title in this program' });
    expect(own).toHaveAccessibleDescription(
      expect.stringContaining('Members read this title, also when they cannot open the step. Empty: the title of the lesson.'),
    );
    await write(own, 'Step 2: write');
    expect(panel.getByText('Write names, not numbers: the order can change.')).toBeInTheDocument();
    await user.clear(own);
    await user.type(own, 'Write');
    await user.clear(screen.getByRole('textbox', { name: 'Minutes' }));
    await user.click(screen.getByRole('checkbox', { name: 'Optional: members can leave it out' }));
    await write(screen.getByRole('textbox', { name: 'For whom' }), 'On a tablet');
    expect(screen.getByRole('link', { name: 'Open the lesson in a new tab' })).toHaveAttribute('href', '/pages.show/tests/course/page-b');
    expect(await violations()).toEqual([]);
    await user.keyboard('{Escape}');
    expect(row('Write (optional)')).toHaveFocus();
    expect(screen.getByText('2 steps, about 20 min')).toBeInTheDocument();

    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(stepsSent(calls.update.mock.calls[0]?.[2])?.[1]).toEqual({
        cuid: 'b',
        title: 'Write',
        minutes: null,
        required: false,
        only_if: 'On a tablet',
      }),
    );
  });

  it('shows a step that this person cannot open without a word of its page, and keeps it at a save', async () => {
    const { user } = open(stored([managed('a'), closed('x')]));
    expect(rows()[1]).toHaveTextContent('A step that you cannot open');
    expect(rows()[1]).toHaveTextContent('Another manager added it.');
    await user.click(row('A step that you cannot open'));
    expect(screen.queryByRole('link', { name: /in a new tab/ })).toBeNull();
    await user.click(button('Move up: A step that you cannot open'));
    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(stepsSent(calls.update.mock.calls[0]?.[2])?.[0]).toEqual({
        cuid: 'x',
        title: null,
        minutes: null,
        required: true,
        only_if: null,
      }),
    );
  });

  it('says that a step lost its page, and gives it another one with its other words', async () => {
    const { user } = open(
      stored([
        managed('a'),
        closed('b', { gone: true, own_title: 'Read the guide', title: 'Read the guide', required: false, only_if: 'On a tablet' }),
      ]),
    );
    expect(rows()[1]).toHaveTextContent('What this step points at was deleted. Members do not see the step.');
    await user.click(button('Publish'));
    await user.click(bar().getByRole('button', { name: '1 step lost what it points at.' }));
    expect(row('Read the guide (optional)')).toHaveFocus();

    await user.click(button('Choose another target for: Read the guide'));
    const picker = within(await screen.findByRole('dialog', { name: 'Choose another target' }));
    await user.click(await picker.findByRole('button', { name: /A weekly review/ }));
    await waitFor(() => expect(row('A weekly review (optional)')).toHaveFocus());
    expect(rows()[1]).toHaveTextContent('Optional: On a tablet');
    await user.click(button('Publish'));
    await waitFor(() => expect(calls.publish).toHaveBeenCalled());
    expect(stepsSent(calls.update.mock.calls[0]?.[2])?.[1]).toEqual({
      target: { type: 'page', cuid: 'pg2' },
      title: null,
      minutes: 5,
      required: false,
      only_if: 'On a tablet',
    });
  });

  it('refuses an address that is not http or https before the server does, at its field', async () => {
    const { user } = open(
      stored([
        managed('a', {
          type: 'link',
          target: { type: 'link', url: 'https://example.com' },
          own_title: 'A film',
          title: 'A film',
          target_title: null,
        }),
      ]),
    );
    await user.click(row('A film'));
    const address = screen.getByRole('textbox', { name: 'Address' });
    await user.clear(address);
    await write(address, 'javascript:alert(1)');
    expect(screen.queryByRole('link', { name: /in a new tab/ })).toBeNull();
    await user.click(button('Save the draft'));
    await waitFor(() => expect(address).toHaveFocus());
    expect(address).toHaveAccessibleDescription(/^Write a web address/);
    expect(calls.update).not.toHaveBeenCalled();
    await user.clear(address);
    await write(address, 'example.com/film');
    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(stepsSent(calls.update.mock.calls[0]?.[2])?.[0]?.target).toEqual({ type: 'link', url: 'https://example.com/film' }),
    );
  });

  it('shows the page as a member sees it now, before the save', async () => {
    const { user } = open(stored([managed('a'), closed('x', { gone: true })]));
    await write(title(), ' for you');
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    const page = within(screen.getByRole('article', { name: 'Notes that work for you' }));
    // The editor keeps its own title: the page has one h1 (#1598)
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(page.getByRole('heading', { level: 2, name: 'Notes that work for you' })).toBeInTheDocument();
    expect(page.getAllByRole('listitem')).toHaveLength(1);
    expect(page.queryByText('Draft')).toBeNull();
    // A member who did not start: the start is there, and does nothing here
    expect(page.getByText(/Only you see your progress/)).toHaveTextContent('The first step takes 10 min. Only you see your progress.');
    expect(page.queryByRole('link', { name: /Open the/ })).toBeNull();
    const start = page.getByRole('button', { name: 'Start this program' });
    expect(start).toHaveAccessibleDescription('In this view, the button does nothing.');
    await user.click(start);
    expect(routerMock.visit).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);
    await user.click(screen.getByRole('radio', { name: 'Edit' }));
    expect(title()).toHaveValue('Notes that work for you');
  });

  it.each([
    ['without a step', [], false],
    ['with optional steps only', [managed('a', { required: false })], false],
    ['with a required step', [managed('a')], true],
  ])('offers a start only for a program that can be published: %s', async (_what, steps, can) => {
    const { user } = open(stored(steps));
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    expect(screen.queryAllByRole('button', { name: 'Start this program' })).toHaveLength(can ? 1 : 0);
  });

  it('offers no start for an archived program', async () => {
    const { user } = open(stored([managed('a')], { state: 'archived' }));
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    expect(screen.queryByRole('button', { name: 'Start this program' })).toBeNull();
  });

  it('shows the way in as a member sees it when no step is open', async () => {
    const { user } = open(stored([closed('x')]));
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    const page = within(screen.getByRole('article', { name: 'Notes that work' }));
    expect(page.getByRole('link', { name: 'Ask the team' })).toBeInTheDocument();
    expect(page.queryByRole('button', { name: 'Start this program' })).toBeNull();
  });
});

describe('a save that is refused', () => {
  it.each([
    [refusal(0, ''), 'Not saved: no connection. Your changes are still here.'],
    [refusal(401, 'Unauthenticated.'), 'Not saved: you are signed out. Sign in again in another tab, then save here.'],
    [refusal(403, 'Forbidden'), 'Not saved: you can no longer change the programs of this community. Your changes are still here.'],
    [refusal(404, 'Not found'), 'Not saved: this program is not here now. Your changes are still here.'],
    [refusal(500, 'We could not save the program. Try again.'), 'We could not save the program. Try again. Your changes are still here.'],
    // A rule of the server, with any status: for example a limit of the plan
    [{ ...refusal(403, 'Your plan has 3 programs.'), isRule: true as const }, 'Not saved: Your plan has 3 programs.'],
  ])('keeps the work: %o', async (answer, words) => {
    const { user } = open(three());
    await user.type(title(), '!');
    await user.click(button('Move down: Step a'));
    calls.update.mockResolvedValueOnce(answer);
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent(words));
    // A phone has no Ctrl+Z
    expect(button('Undo: moving Step a')).toBeInTheDocument();
    // Words without an address would look like a link and do nothing (#1910)
    expect(screen.queryByText(/See the plans/)).toBeNull();
    noticeIsReadAgain('isRule' in answer ? 1 : 0);
    expect(title()).toHaveValue('Notes that work!');
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    // The same button sends it again
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
  });

  it('leads to the plans beside the page when the plan has no new steps, and keeps what was added (#1910)', async () => {
    const { user } = open(three());
    await user.type(title(), '!');
    const words = 'New steps are in the plan Oak. Take out what you added to save the rest.';
    calls.update.mockResolvedValueOnce({ ...refusal(403, words), isRule: true, planUrl: '/tests/plan' });
    await user.click(button('Save the draft'));
    await saysOnly(`Not saved: ${words}`);
    expect(screen.getByRole('link', { name: 'See the plans (in a new tab)' })).toHaveAttribute('href', '/tests/plan');
    expect(title()).toHaveValue('Notes that work!');
    noticeIsReadAgain(1);
  });

  it('says it for a new program too, and keeps what was written (#1910)', async () => {
    const { user } = open(null);
    await user.type(title(), 'Letters');
    calls.create.mockResolvedValueOnce({ ...refusal(403, 'Programs are in the plan Oak.'), isRule: true, planUrl: '/tests/plan' });
    await user.click(button('Save the draft'));
    await saysOnly('Not saved: Programs are in the plan Oak.');
    expect(screen.getByRole('link', { name: 'See the plans (in a new tab)' })).toHaveAttribute('href', '/tests/plan');
    expect(title()).toHaveValue('Letters');
    noticeIsReadAgain(1);
  });

  // The person looked at the plans in another tab, and the community has a larger one now (#1910)
  it('asks for the notice of the page again after a save and after a publication, only while the page has one', async () => {
    const program = three();
    const { user, rerender } = open(program, false);
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    noticeIsReadAgain(1);
    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent('Published'));
    // One for the save, and one for the publication: the first save of a new program changes the address, and its answer is dropped
    noticeIsReadAgain(3);
    routerMock.reload.mockClear();
    rerender(pageOf(program));
    await user.type(title(), '!');
    await user.click(button('Save'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    noticeIsReadAgain(0);
  });

  it('asks for nothing after a publication without a notice', async () => {
    const { user } = open(three());
    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent('Published'));
    noticeIsReadAgain(0);
  });

  it('puts the words of the server at the step and at the field that they are about', async () => {
    const { user } = open(three());
    await user.click(button('Move down: Step a'));
    calls.update.mockResolvedValueOnce(
      refusal(422, 'Check the steps', { 'stages.0.steps.0.title': ['This title is not possible'], emoji: ['The emoji format is invalid'] }),
    );
    await user.click(button('Save the draft'));
    // The first step that was sent is the second one of before
    await waitFor(() => expect(rows()[0]).toHaveTextContent('This title is not possible'));
    expect(button('Change the emoji: 🌱')).toHaveAccessibleDescription('Choose another emoji.');
    expect(button('Change the emoji: 🌱')).toHaveFocus();
  });

  it('never saves a published program that would be empty for the members', async () => {
    const { user } = open(stored([managed('a')], { state: 'published' }));
    await user.clear(outcome());
    await user.click(button('Save'));
    expect(status()).toHaveTextContent('Not saved: a published program needs this. Say what the person has at the end.');
    expect(outcome()).toHaveFocus();
    expect(calls.update).not.toHaveBeenCalled();
  });

  it('keeps what the person writes while the save runs', async () => {
    const { user } = open(three());
    let answer: () => void = () => undefined;
    calls.update.mockImplementationOnce(
      (_community, _program, input) =>
        new Promise((resolve) => {
          answer = () => resolve({ ok: true, message: '', data: savedAs(server, input) });
        }),
    );
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    await write(outcome(), ' and more');
    await user.click(button('Move down: Step a'));
    // One save at a time
    await user.keyboard('{Control>}s{/Control}');
    expect(calls.update).toHaveBeenCalledOnce();
    await act(async () => answer());
    expect(status()).toHaveTextContent('Saved. Your last changes are not saved yet');
    expect(outcome()).toHaveValue('a small set of notes that you use each day and more');
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    server = { ...server, version: 5 };
    await user.keyboard('{Control>}s{/Control}');
    await waitFor(() => expect(calls.update).toHaveBeenCalledTimes(2));
    expect(calls.update.mock.calls[1]?.[2]).toMatchObject({
      outcome: 'a small set of notes that you use each day and more',
      expected_version: 5,
    });
    expect(calls.update.mock.calls[1]?.[2]).not.toHaveProperty('title');
  });
});

describe('the count of the steps', () => {
  it('says that no step is required, and not that there is none', () => {
    const { unmount } = open(stored([managed('a', { required: false })]));
    expect(screen.getByText('No required step yet')).toBeInTheDocument();
    unmount();
    open(three());
    expect(screen.getByText('3 steps, about 30 min')).toBeInTheDocument();
    expect(screen.queryByText('No required step yet')).toBeNull();
  });
});

describe('two managers', () => {
  it('tries one time again when the other version has the same content, and never without end', async () => {
    const { user } = open(three());
    calls.update.mockImplementation(async () => ({ ...refusal(409, 'Changed'), current: { ...server, version: 9 } }));
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(status()).toHaveTextContent('Not saved: this program is being saved in another place too. Your changes are still here.'),
    );
    expect(calls.update).toHaveBeenCalledTimes(2);
    expect(title()).toHaveValue('Notes that work!');
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('keeps both changes when they are in other parts', async () => {
    const { user } = open(three());
    server = { ...server, version: 5, outcome: 'ten notes' };
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText("The words after 'At the end'").closest('li')).toHaveTextContent(
      "The words after 'At the end'ten notesBefore: a small set of notes that you use each day",
    );
    expect(dialog.getByText('You changed the title. That is another part, so both can stay.')).toBeInTheDocument();
    expect(await violations()).toEqual([]);
    await waitFor(() => expect(dialog.getByRole('button', { name: 'Save mine too' })).toHaveFocus());
    await user.click(dialog.getByRole('button', { name: 'Save mine too' }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved, with the changes from the other place'));
    // Only what this person changed goes over the other version
    expect(calls.update.mock.lastCall?.[2]).toEqual({ title: 'Notes that work!', expected_version: 5 });
    expect(outcome()).toHaveValue('ten notes');
    await waitFor(() => expect(button('Save the draft')).toHaveFocus());
  });

  it('never replaces the work of the other person by itself: the calm button has the focus', async () => {
    const { user } = open(stored([managed('a'), managed('b'), closed('x')]));
    // The other manager removed two steps, one of which this person cannot open, and added one that they cannot open
    server = stored([managed('a'), closed('y')], { version: 5 });
    await user.click(button('Move down: Step a'));
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    await waitFor(() => expect(dialog.getByRole('button', { name: 'Go on editing' })).toHaveFocus());
    expect(dialog.getByText('1 step added').closest('li')).toHaveTextContent('1 step addedA step that you cannot open');
    expect(dialog.getByText('Changed here and in the other place: the steps')).toBeInTheDocument();
    expect(dialog.getByText(/so it does not come back/)).toHaveTextContent('A step that you cannot open');
    expect(dialog.getByRole('button', { name: 'Replace with mine' })).toHaveClass('bg-danger');

    await user.keyboard('{Enter}');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'A step that you cannot open']);
    expect(calls.update).toHaveBeenCalledOnce();

    await user.click(button('See what changed'));
    await user.click(await screen.findByRole('button', { name: 'Replace with mine' }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved. Your version replaced the other one'));
    // The removed step is a new one again, and the closed one cannot come back
    expect(stepsSent(calls.update.mock.lastCall?.[2])).toEqual([
      expect.objectContaining({ target: { type: 'page', cuid: 'page-b' } }),
      expect.objectContaining({ cuid: 'a' }),
    ]);
  });

  it('publishes nothing that this person did not see', async () => {
    const { user } = open(three());
    server = { ...server, version: 5, title: 'Another title' };
    await user.click(button('Publish'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(calls.publish).not.toHaveBeenCalled();
    await user.click(dialog.getByRole('button', { name: 'Show the new version' }));
    expect(title()).toHaveValue('Another title');
    expect(calls.update).toHaveBeenCalledOnce();
    await user.click(button('Publish'));
    await waitFor(() => expect(calls.publish).toHaveBeenCalledOnce());
  });

  it('shows the new version after a live event, and never under the hands of a person who writes', async () => {
    const { user, rerender } = open(three());
    rerender(pageOf({ ...three(), version: 5, title: 'Another title' }));
    await waitFor(() => expect(title()).toHaveValue('Another title'));
    expect(status()).toHaveTextContent('This program was changed in another place: this is the version of now');
    await user.type(title(), '!');
    rerender(pageOf({ ...three(), version: 6, title: 'A third title' }));
    expect(title()).toHaveValue('Another title!');
  });
});

describe('"Start here"', () => {
  const forWhom = () => screen.getByLabelText('Start here: for whom (optional)');

  it('is a field that the person asks for, and goes with the first save of a new program', async () => {
    const { user } = open(null);
    expect(screen.queryByLabelText('Start here: for whom (optional)')).toBeNull();
    await write(title(), 'Notes that work');
    await user.click(button('Mark it "Start here"'));
    await waitFor(() => expect(forWhom()).toHaveFocus());
    expect(forWhom()).toHaveAccessibleDescription(expect.stringContaining('A community has 3 at most, drafts too.'));
    await user.type(forWhom(), 'You are new{Enter} to notes ');
    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(calls.create).toHaveBeenCalledWith(expect.anything(), { title: 'Notes that work', start_here_for: 'You are new to notes' }),
    );
  });

  it('is empty to take the program out, and that is the one thing that the save sends', async () => {
    const { user } = open(stored([managed('a')], { start_here_for: 'You are new to notes' }));
    expect(forWhom()).toHaveValue('You are new to notes');
    await user.clear(forWhom());
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenCalledOnce());
    expect(calls.update.mock.calls[0]?.[2]).toEqual({ start_here_for: null, expected_version: 4 });
  });

  it('takes 160 characters: one more is refused before the save', async () => {
    const { user } = open(three());
    await user.click(button('Mark it "Start here"'));
    await user.click(forWhom());
    await user.paste('é'.repeat(161));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Not saved: a text is too long.'));
    await waitFor(() => expect(forWhom()).toHaveFocus());
    expect(calls.update).not.toHaveBeenCalled();

    await user.keyboard('{Backspace}');
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(calls.update.mock.calls[0]?.[2]).toMatchObject({ start_here_for: 'é'.repeat(160) });
  });

  it('shows the refusal of the server at the field, with the focus', async () => {
    const { user } = open(three());
    await user.click(button('Mark it "Start here"'));
    await write(forWhom(), 'You read a lot');
    const words = '"Start here" has 3 programs already. Take one out first';
    calls.update.mockResolvedValueOnce(refusal(422, words, { start_here_for: [words] }));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(forWhom()).toHaveFocus());
    expect(forWhom()).toBeInvalid();
    expect(forWhom()).toHaveAccessibleDescription(expect.stringContaining(words));
    expect(forWhom()).toHaveValue('You read a lot');
  });

  it('is in the window of a conflict, in the changes that the tab keeps and in the question before the page is left', async () => {
    const before = stored([managed('a')], { start_here_for: 'You are new' });
    const { user, unmount } = open(before);
    await write(forWhom(), ' to notes');
    expect(readDraft(draftKey('u1', PROGRAM_COMMUNITY.cuid, before.cuid))?.draft.words.start_here_for).toBe('You are new to notes');
    server = { ...before, start_here_for: 'You read a lot', version: 5 };
    await user.click(button('Save the draft'));
    const conflict = await screen.findByRole('dialog', { name: 'This program was changed in another place' });
    expect(conflict).toHaveTextContent("The words of 'Start here'");
    expect(conflict).toHaveTextContent('You read a lotBefore: You are newYours: You are new to notes');
    unmount();

    render(pageOf(before));
    await user.click(button('Take them back'));
    await waitFor(() => expect(forWhom()).toHaveValue('You are new to notes'));
  });
});

describe('"What comes next" (#1868)', () => {
  const part = () => within(screen.getByRole('region', { name: 'What comes next' }));
  const rowsOfNext = () => part().queryAllByRole('listitem');
  const rowOfNext = (at: number) => within(rowsOfNext()[at] as HTMLElement);
  const choose = async (user: ReturnType<typeof userEvent.setup>, at: number, name: string) => {
    await user.click(rowOfNext(at).getByRole('button', { name: /^Program/ }));
    await user.click(await screen.findByRole('option', { name }));
  };
  const linked = (changes: Partial<Program> = {}) =>
    stored([managed('a')], {
      state: 'published',
      next_programs: [
        nextProgramOf('other-0', { title: 'Letters', for_whom: 'You write', state: 'published' }),
        nextProgramOf('other-3', { title: 'For the choir', for_whom: 'You sing', state: 'published' }),
      ],
      ...changes,
    });

  it('adds a program with the words that say for whom it is, and sends only that part', async () => {
    const { user } = open(stored([managed('a')], { state: 'published' }));
    await waitFor(() => expect(calls.list).toHaveBeenCalled());
    await user.click(button('Add a program'));
    await waitFor(() => expect(rowOfNext(0).getByRole('button', { name: /^Program/ })).toHaveFocus());

    // Nothing is sent before both are there
    await user.click(button('Save'));
    expect(status().textContent).toBe('Not saved: Choose a program.');
    expect(rowOfNext(0).getByText('Say for whom it is.')).toBeInTheDocument();
    expect(calls.update).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    // A draft says so, and an archived program is not in the list
    await user.click(rowOfNext(0).getByRole('button', { name: /^Program/ }));
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
      'Letters',
      'One page (draft)',
      'For the choir',
    ]);
    await user.click(screen.getByRole('option', { name: 'One page (draft)' }));
    expect(rowOfNext(0).getByText('Members see this program here when it is published.')).toBeInTheDocument();
    await choose(user, 0, 'Letters');
    expect(rowOfNext(0).queryByText(/when it is published/)).toBeNull();
    await write(rowOfNext(0).getByRole('textbox', { name: /^For whom/ }), 'You write to people');
    await user.click(button('Save'));

    await saysOnly('Saved');
    expect(calls.update.mock.lastCall?.[2]).toEqual({
      expected_version: 4,
      next_programs: [{ program: 'other-0', for_whom: 'You write to people' }],
    });
  });

  it('moves and removes a program with the keyboard: the focus stays beside it, and the last one clears the list', async () => {
    const { user } = open(linked());
    await screen.findByText('Only some access groups can start it. The others see "Not open for you yet".');
    rowOfNext(1)
      .getByRole('button', { name: /^Move up: .*For the choir/ })
      .focus();
    await user.keyboard('{Enter}');
    await waitFor(() => expect(rowOfNext(0).getByRole('button', { name: /^Move up: .*For the choir/ })).toHaveFocus());
    // The place is said: the eyes see it, a screen reader does not
    expect(screen.getByText(/For the choir.* is now 1 of 2$/)).toHaveAttribute('role', 'status');
    expect(rowOfNext(0).getByRole('textbox', { name: /^For whom/ })).toHaveValue('You sing');

    await user.click(rowOfNext(0).getByRole('button', { name: /^Remove .*For the choir/ }));
    await waitFor(() => expect(rowOfNext(0).getByRole('button', { name: /^Program/ })).toHaveFocus());
    await user.click(rowOfNext(0).getByRole('button', { name: /^Remove .*Letters/ }));
    await waitFor(() => expect(button('Add a program')).toHaveFocus());
    await user.click(button('Save'));
    await saysOnly('Saved');
    expect(calls.update.mock.lastCall?.[2]).toEqual({ expected_version: 4, next_programs: [] });
  });

  it('holds 3 programs, and says so', async () => {
    const { user } = open(linked());
    await user.click(button('Add a program'));
    expect(rowsOfNext()).toHaveLength(3);
    expect(button('Add a program')).toHaveAccessibleDescription('A program has 3 next programs at most.');
    await user.click(button('Add a program'));
    expect(rowsOfNext()).toHaveLength(3);
  });

  it('shows the refusal of the server at its row, with the focus', async () => {
    const { user } = open(linked());
    calls.update.mockResolvedValueOnce(
      refusal(422, 'This program is archived', { 'next_programs.1.program': ['This program is archived'] }),
    );
    await user.type(rowOfNext(1).getByRole('textbox', { name: /^For whom/ }), ' a lot');
    await user.click(button('Save'));

    await saysOnly('Not saved: This program is archived');
    await waitFor(() => expect(rowOfNext(1).getByRole('button', { name: /^Program/ })).toHaveFocus());
    expect(rowOfNext(1).getByText('This program is archived')).toBeInTheDocument();
  });

  it('says that a program of the list was archived, and keeps it at a save', async () => {
    const { user } = open(
      linked({ next_programs: [nextProgramOf('other-2', { title: 'Old choir', for_whom: 'You sing', state: 'archived' })] }),
    );
    expect(rowOfNext(0).getByText('This program is archived: members do not see it here. Choose another one.')).toBeInTheDocument();
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    expect(screen.queryByText('What comes next')).toBeNull();
  });

  it('is on the page as a member sees it, before the save', async () => {
    const { user } = open(linked());
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    await user.click(screen.getByText('What comes next'));
    expect(screen.getByRole('list', { name: 'What comes next' })).toHaveTextContent('You writeLetters');
  });

  it('says when the programs did not load, and tries again', async () => {
    calls.list.mockResolvedValueOnce(refusal(500, 'No') as never);
    const { user } = open(stored([managed('a')]));
    expect(await screen.findByText('The programs did not load.')).toBeInTheDocument();
    await user.click(button('Try again'));
    await waitFor(() => expect(screen.queryByText('The programs did not load.')).toBeNull());
    await user.click(button('Add a program'));
    await choose(user, 0, 'Letters');
  });

  it('says that there is nothing to choose when the program is the only one', async () => {
    const only = stored([managed('a')]);
    calls.list.mockResolvedValue({ ok: true, message: '', data: { items: [only] } as Paginated<Program> });
    open(only);
    expect(await screen.findByText(/This community has no other program yet/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add a program' })).toBeNull();
  });
});

describe('an archived program (#1868)', () => {
  const archive = async (user: ReturnType<typeof userEvent.setup>) => {
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Archive the program' }));
    return screen.findByRole('dialog', { name: 'Archive this program?' });
  };

  it('asks first, and says what stays: the mark "Start here" goes', async () => {
    const { user } = open(stored([managed('a')], { state: 'published', start_here_for: 'You are new' }));
    const question = await archive(user);
    expect(question).toHaveAccessibleDescription(
      'It goes out of the catalog, and nobody new can start it. People who started it go on. Its mark "Start here" goes. You can publish it again.',
    );
    calls.archive.mockResolvedValueOnce(refusal(0, ''));
    await user.click(within(question).getByRole('button', { name: 'Archive the program' }));
    expect(await within(question).findByText('No connection. The program is not archived.')).toBeInTheDocument();

    await user.click(within(question).getByRole('button', { name: 'Archive the program' }));
    await saysOnly('Archived. Nobody new can start it.');
    expect(calls.archive).toHaveBeenLastCalledWith('c1', 'p1');
    expect(screen.getByText('Nobody new can start it.')).toBeInTheDocument();
    // Nothing invites a new person: the mark is gone and cannot come back
    expect(screen.queryByRole('textbox', { name: /^For whom/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Start here/ })).toBeNull();
    expect(await violations()).toEqual([]);
    // It is archived already, and never a draft again (it was published)
    await user.click(button('More for this program'));
    await screen.findByRole('menuitem', { name: 'Delete the program' });
    expect(screen.queryByRole('menuitem', { name: 'Archive the program' })).toBeNull();
    expect(screen.queryByRole('menuitem', { name: 'Back to draft' })).toBeNull();
  });

  it('has no archive for a draft', async () => {
    const { user } = open(stored([managed('a')]));
    await user.click(button('More for this program'));
    await screen.findByRole('menuitem', { name: 'Delete the program' });
    expect(screen.queryByRole('menuitem', { name: 'Archive the program' })).toBeNull();
  });

  it('is saved as an archived one, and comes back with "Publish again"', async () => {
    const { user } = open(stored([managed('a')], { state: 'archived' }));
    await user.type(title(), '!');
    await user.click(button('Save'));
    await saysOnly('Saved');
    expect(calls.publish).not.toHaveBeenCalled();
    expect(screen.getByText('Nobody new can start it.')).toBeInTheDocument();

    calls.publish.mockResolvedValueOnce(refusal(0, '') as never);
    await user.click(button('Publish again'));
    await saysOnly('Saved. Not published: no connection.');
    await user.click(button('Publish again'));
    await saysOnly('Published');
    expect(screen.getByText('Members see each change that you save.')).toBeInTheDocument();
  });

  it('keeps what the person wrote when another manager archives it, and says who sees the next save', async () => {
    const before = stored([managed('a')], { state: 'published' });
    const { user, rerender } = open(before);
    await user.type(title(), '!');
    rerender(pageOf({ ...before, state: 'archived', version: 5 }));
    await saysOnly('This program was archived in another place. Your next save shows your changes to the people who started it.');
    expect(title()).toHaveValue('Notes that work!');
  });
});

describe('the life of a program', () => {
  it.each([
    ['draft', 'Draft', 'border-warning'],
    ['published', 'Published', 'border-success'],
    ['archived', 'Archived', 'border-border-strong'],
  ] as const)('has the label of its state beside the title of the page: %s (#1602)', (state, word, border) => {
    open(stored([managed('a')], { state }));
    const head = screen.getByRole('heading', { level: 1, name: 'Edit the program' }).parentElement as HTMLElement;
    expect(badgeWith(word, head)).toHaveClass(border);
  });

  it('asks before it goes back to draft, with the same words for each program, and says why it did not work', async () => {
    const { user } = open(stored([managed('a')], { state: 'published' }));
    calls.unpublish.mockResolvedValueOnce(refusal(0, ''));
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Back to draft' }));
    const question = await screen.findByRole('dialog', { name: 'Take this program back to draft?' });
    expect(question).toHaveAccessibleDescription(
      'The members do not see it any more. People who started it cannot open it until you publish it again. Their progress stays.',
    );
    expect(calls.unpublish).not.toHaveBeenCalled();

    await user.click(within(question).getByRole('button', { name: 'Back to draft' }));
    expect(await within(question).findByText('No connection. The members still see the program.')).toBeInTheDocument();
    // The window did not close: a window that fades out takes no second press
    calls.unpublish.mockResolvedValueOnce(refusal(422, 'Not now'));
    await user.click(within(question).getByRole('button', { name: 'Back to draft' }));
    expect(await within(question).findByText('Not now')).toBeInTheDocument();
    expect(calls.unpublish).toHaveBeenCalledTimes(2);
    await user.click(within(question).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(screen.getByText('Members see each change that you save.')).toBeInTheDocument();
  });

  it('does not ask any more when another manager took it back meanwhile', async () => {
    const before = stored([managed('a')], { state: 'published' });
    const { user, rerender } = open(before);
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Back to draft' }));
    await screen.findByRole('dialog', { name: 'Take this program back to draft?' });

    rerender(pageOf({ ...before, state: 'draft', version: 5 }));
    await windowIsGone();
    expect(button('Publish')).toBeInTheDocument();
    expect(calls.unpublish).not.toHaveBeenCalled();
  });

  it('goes back to draft: the bar says it when the window is gone, and no message covers it', async () => {
    const { user } = open(stored([managed('a')], { state: 'published' }));
    await backToDraft(user);
    await saysOnly('Back to draft. The members do not see it any more.');
    // A screen reader hears nothing of a page behind a window
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(status().closest('[inert], [aria-hidden=true]')).toBeNull();
    expect(screen.getAllByText('Back to draft. The members do not see it any more.')).toHaveLength(1);
    // The bar does not say it again after the same window with "Cancel"
    await user.click(button('Publish'));
    await saysOnly('Published');
    await user.type(title(), '!');
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Back to draft' }));
    await user.click(await screen.findByRole('button', { name: 'Cancel' }));
    await windowIsGone();
    await act(async () => new Promise((resolve) => setTimeout(resolve, 20)));
    expect(status()).toHaveTextContent('Not saved yet');
  });

  it('goes back to draft, and what is not saved stays', async () => {
    const { user } = open(stored([managed('a')], { state: 'published' }));
    expect(screen.getByText('Members see each change that you save.')).toBeInTheDocument();
    await user.type(title(), '!');
    await backToDraft(user);
    await saysOnly('Back to draft. The members do not see it any more. Your last changes are not saved yet');
    expect(button('Publish')).toBeInTheDocument();
    expect(title()).toHaveValue('Notes that work!');
  });

  it('is deleted after a question, and the page leaves without a second one', async () => {
    const { user } = open(three());
    await user.type(title(), '!');
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Delete the program' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Delete this program?' }));
    calls.remove.mockResolvedValueOnce(refusal(0, ''));
    await user.click(dialog.getByRole('button', { name: 'Delete the program' }));
    expect(await dialog.findByText('No connection. Nothing was deleted.')).toBeInTheDocument();
    await user.click(dialog.getByRole('button', { name: 'Delete the program' }));
    await waitFor(() => expect(routerMock.visit).toHaveBeenCalledExactlyOnceWith('/programs.index/tests', { replace: true }));
    // Nothing is offered again for a program that is gone
    expect(readDraft(draftKey('u1', 'c1', 'p1'))).toBeNull();
  });

  it('says that the program is not here when it is gone before its delete', async () => {
    const { user } = open(three());
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Delete the program' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Delete this program?' }));
    calls.remove.mockResolvedValueOnce(refusal(404, 'Not found'));
    await user.click(dialog.getByRole('button', { name: 'Delete the program' }));
    await waitFor(() => expect(routerMock.visit).toHaveBeenCalledExactlyOnceWith('/programs.index/tests', { replace: true }));
    expect(await screen.findByText('This program is not here now.')).toBeInTheDocument();
  });

  it('asks before the page is left with changes, and not after the save', async () => {
    const { user } = open(three());
    const leave = () => {
      const preventDefault = vi.fn();
      act(() =>
        routerMock.listeners.forEach((listener) =>
          listener({ detail: { visit: { only: [], except: [], url: new URL('http://localhost/x') } }, preventDefault }),
        ),
      );
      return preventDefault.mock.calls.length > 0;
    };
    expect(leave()).toBe(false);
    await user.type(title(), '!');
    expect(leave()).toBe(true);
    await user.click(await screen.findByRole('button', { name: 'Keep editing' }));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(leave()).toBe(false);
  });
});

/**
 * A call that waits until the test answers it
 */
function late(call: { mockImplementationOnce: (run: () => Promise<never>) => unknown }, answer: () => unknown) {
  let give: () => void = () => undefined;
  call.mockImplementationOnce(() => new Promise((resolve) => (give = () => resolve(answer() as never))));
  return () => act(async () => give());
}
const published = (steps: ProgramStep[], changes: Partial<Program> = {}) => stored(steps, { state: 'published', ...changes });

describe('a publication', () => {
  it('keeps what the person writes and moves while it runs, as changes of the published program', async () => {
    const { user } = open(three());
    const answer = late(calls.publish, () => {
      server = { ...server, state: 'published', version: (server.version ?? 0) + 1 };
      return { ok: true, message: '', data: server };
    });
    await user.click(button('Publish'));
    await waitFor(() => expect(calls.publish).toHaveBeenCalled());
    await write(outcome(), ' and more');
    await user.click(button('Move down: Step a'));
    await answer();
    expect(await screen.findByText('Members see each change that you save.')).toBeInTheDocument();
    expect(outcome()).toHaveValue('a small set of notes that you use each day and more');
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    expect(status()).toHaveTextContent('Published. Your last changes are not saved yet');
    await user.click(button('Save'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(calls.update.mock.lastCall?.[2]).toMatchObject({ outcome: 'a small set of notes that you use each day and more' });
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('does not come when a page went away since the program was loaded: the step says it', async () => {
    const { user } = open(three());
    calls.update.mockImplementationOnce(async () => ({
      ok: true,
      message: '',
      data: stored([managed('a'), closed('b', { gone: true, own_title: 'Read the guide' }), managed('c')], { version: 5 }),
    }));
    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved, but not published yet.'));
    expect(calls.publish).not.toHaveBeenCalled();
    await waitFor(() => expect(row('Read the guide')).toHaveFocus());
    // Nothing was missing at the press: the line is there now
    expect(bar().getByRole('button', { name: '1 step lost what it points at.' })).toBeInTheDocument();
  });

  it('does not say more than the server did when another manager saved in between: the next save asks', async () => {
    const { user } = open(three());
    calls.publish.mockImplementationOnce(async () => {
      server = { ...server, title: 'Another title', state: 'published', version: (server.version ?? 0) + 2 };
      return { ok: true, message: '', data: server };
    });
    await user.click(button('Publish'));
    await waitFor(() => expect(button('Save')).toBeInTheDocument());
    await user.type(outcome(), '!');
    await user.click(button('Save'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.queryByText(/^This program was (published|set back)/)).toBeNull();
    expect(dialog.getByText('Another title')).toBeInTheDocument();
  });

  it('publishes the version of the page only: a change in between opens the window, and is not published', async () => {
    const { user } = open(three());
    calls.publish.mockImplementationOnce(async (_community, _program, { expected_version }) => {
      expect(expected_version).toBe(server.version);
      server = { ...server, outcome: 'ten notes', version: (server.version ?? 0) + 1 };
      return { ...refusal(409, 'Changed'), current: server };
    });
    await user.type(title(), '!');
    await user.click(button('Publish'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('ten notes')).toBeInTheDocument();
    expect(status()).toHaveTextContent('Saved as a draft. Not published: this program was changed in another place.');
    expect(calls.publish).toHaveBeenCalledOnce();

    // The person looks at the new version, and publishes that one
    await user.click(dialog.getByRole('button', { name: 'Show the new version' }));
    expect(outcome()).toHaveValue('ten notes');
    expect(title()).toHaveValue('Notes that work!');
    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent('Published'));
    expect(calls.publish).toHaveBeenCalledTimes(2);
  });

  it('is not stopped for a save of a published program with a step that lost its page', async () => {
    const { user } = open(published([managed('a'), closed('b', { gone: true })]));
    await user.type(title(), '!');
    await user.click(button('Save'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(calls.update).toHaveBeenCalledOnce();
  });

  it('has a calm "Save" and the way to the program until there is a change', async () => {
    const { user } = open(published([managed('a')]));
    expect(button('Save')).not.toHaveClass('bg-primary');
    const calm = button('Save').className;
    expect(bar().getByRole('link', { name: 'Open the program' })).toBeInTheDocument();
    await user.type(title(), '!');
    expect(button('Save').className).not.toBe(calm);
    expect(bar().queryByRole('link', { name: 'Open the program' })).toBeNull();
  });
});

describe('the words of a save', () => {
  it.each([
    ['a new program', null],
    ['a stored program', three()],
  ])('are "Saved" and nothing more for a new step of %s', async (_what, program) => {
    const { user } = open(program);
    await user.type(title(), 'Notes');
    await user.click(button('Add steps'));
    await user.click(await screen.findByRole('checkbox', { name: /A weekly review/ }));
    await user.click(button('Add 1 step'));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
  });

  it('have one full stop before what is not saved yet', async () => {
    const { user } = open(three());
    await user.type(title(), '!');
    calls.update.mockResolvedValueOnce(refusal(404, 'Not found'));
    await user.click(button('Save the draft'));
    server = { ...NEW, cuid: 'p9' };
    const answer = late(calls.create, () => ({
      ok: true,
      message: '',
      data: savedAs(server, calls.create.mock.lastCall?.[1] ?? { title: '' }),
    }));
    await user.click(await screen.findByRole('button', { name: 'Save as a new program' }));
    await user.type(outcome(), '?');
    await answer();
    await saysOnly('Saved as a new program. It is a draft. Your last changes are not saved yet');
  });
});

describe('a live version at a bad moment', () => {
  const theirs = (state: 'draft' | 'published') => stored([managed('a')], { version: 9, title: 'Another title', state });

  it('waits for the end of a save', async () => {
    const { user, rerender } = open(three());
    const answer = late(calls.update, () => ({ ok: true, message: '', data: savedAs(server, { title: 'Notes that work!' }) }));
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    rerender(pageOf(theirs('published')));
    expect(screen.queryByText('Members see each change that you save.')).toBeNull();
    await answer();
    await waitFor(() => expect(title()).toHaveValue('Another title'));
    expect(screen.getByText('Members see each change that you save.')).toBeInTheDocument();
  });

  it('waits for the end of a save that fails, and then shows who sees the next one', async () => {
    const { user, rerender } = open(three());
    const answer = late(calls.update, () => refusal(0, ''));
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    rerender(pageOf({ ...three(), version: 5, state: 'published' }));
    expect(screen.queryByText('Members see each change that you save.')).toBeNull();
    await answer();
    expect(await screen.findByText('Members see each change that you save.')).toBeInTheDocument();
    expect(title()).toHaveValue('Notes that work!');
  });

  it.each([
    ['worked', true],
    ['did not work', false],
  ])('waits for the end of "Back to draft" that %s', async (_what, works) => {
    const { user, rerender } = open(published([managed('a')]));
    const answer = late(calls.unpublish, () => (works ? { ok: true, message: '', data: theirs('draft') } : refusal(0, '')));
    await backToDraft(user);
    rerender(pageOf(theirs('draft')));
    expect(title()).toHaveValue('Notes that work');
    await answer();
    await waitFor(() => expect(title()).toHaveValue('Another title'));
    if (works) {
      await windowIsGone();
      await act(async () => new Promise((resolve) => setTimeout(resolve, 20)));
      // What came last
      expect(status()).toHaveTextContent('This program was changed in another place: this is the version of now');
    }
  });

  it('does not move the page while a conflict waits for its answer', async () => {
    const { user, rerender } = open(three());
    server = { ...server, version: 5, title: 'Another title' };
    await user.type(outcome(), '!');
    await user.click(button('Save the draft'));
    await user.click(await screen.findByRole('button', { name: 'Go on editing' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    rerender(pageOf(theirs('published')));
    expect(status()).toHaveTextContent('Not saved: this program was changed in another place.');
    expect(button('Save the draft')).toBeInTheDocument();
    expect(button('See what changed')).toBeInTheDocument();
  });
});

describe('the state, when another manager changes it', () => {
  it.each([
    ['draft', 'published', 'This program was published in another place. Your next save shows your changes to every member.', 'Save'],
    ['published', 'draft', 'This program was set back to draft in another place. Only the team sees your next save.', 'Save the draft'],
  ] as const)('goes from %s to %s at once, also under the hands of a person who writes', async (before, now, words, save) => {
    const start = stored([managed('a')], { state: before });
    const { user, rerender } = open(start);
    await user.type(title(), '!');
    server = { ...start, state: now, version: 5 };
    rerender(pageOf(server));
    await waitFor(() => expect(status()).toHaveTextContent(words));
    expect(title()).toHaveValue('Notes that work!');
    // The person knows it, and nothing else changed: the save goes
    await user.click(button(save));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(calls.update).toHaveBeenCalledExactlyOnceWith('c1', 'p1', { title: 'Notes that work!', expected_version: 5 });
  });

  it.each([
    [true, 'with the live event before'],
    [false, 'without a live event'],
  ])('is the first line of the window of a conflict (%s: %s)', async (isLive) => {
    const { user, rerender } = open(three());
    await user.type(title(), '!');
    server = published([managed('a')], { version: 6, outcome: 'ten notes' });
    if (isLive) {
      rerender(pageOf(server));
      await waitFor(() => expect(button('Save')).toBeInTheDocument());
    }
    await user.click(button(isLive ? 'Save' : 'Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('This program was published in another place.')).toBeInTheDocument();
    expect(calls.update).toHaveBeenCalledOnce();
  });

  it('is never silent, also when nothing else changed', async () => {
    const { user } = open(three());
    await user.type(title(), '!');
    server = { ...server, state: 'published', version: 5 };
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('This program was published in another place.')).toBeInTheDocument();
    expect(calls.update).toHaveBeenCalledOnce();
    expect(await violations()).toEqual([]);
    await user.click(dialog.getByRole('button', { name: 'Save mine too' }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(button('Save')).toBeInTheDocument();
  });

  it('takes the state only from "Back to draft": the changes of another manager wait for the next save', async () => {
    const { user } = open(published([managed('a')]));
    server = { ...server, title: 'Another title', version: 5 };
    await backToDraft(user);
    await windowIsGone();
    expect(button('Publish')).toBeInTheDocument();
    expect(title()).toHaveValue('Notes that work');
    await user.type(outcome(), '!');
    await user.click(button('Save the draft'));
    expect(await screen.findByRole('dialog', { name: 'This program was changed in another place' })).toBeInTheDocument();
  });

  it('lets the next save of the same person go after a publication and after "Back to draft"', async () => {
    const { user } = open(published([managed('a')]));
    await backToDraft(user);
    await windowIsGone();
    expect(button('Publish')).toBeInTheDocument();
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(calls.update).toHaveBeenCalledOnce();
  });
});

describe('after "Go on editing" in a conflict', () => {
  const inConflict = async () => {
    const page = open(three());
    server = { ...server, version: 5, outcome: 'ten notes' };
    await page.user.click(button('Move down: Step a'));
    await page.user.click(button('Save the draft'));
    await page.user.click(await screen.findByRole('button', { name: 'Go on editing' }));
    await windowIsGone();
    return page;
  };
  const NOW = 'This program was changed in another place: this is the version of now';

  it('keeps the way to the other version, whatever the bar says', async () => {
    const { user } = await inConflict();
    await user.type(title(), '!');
    expect(status()).not.toHaveTextContent('Not saved: this program was changed');
    await user.click(button('See what changed'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('ten notes')).toBeInTheDocument();
  });

  it.each(['the button', 'Ctrl+Z'])('shows the version of now when "Undo" took back the last change: %s', async (way) => {
    const { user, rerender } = await inConflict();
    if (way === 'the button') {
      await user.click(button('Undo: moving Step a'));
    } else {
      button('More for this program').focus();
      await user.keyboard('{Control>}z{/Control}');
    }

    await saysOnly(NOW);
    expect(outcome()).toHaveValue('ten notes');
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    expect(bar().queryByRole('button', { name: 'See what changed' })).toBeNull();
    expect(routerMock.replace).toHaveBeenLastCalledWith(expect.objectContaining({ url: '/programs.edit/tests/notes-that-work' }));
    // Now it is true, without a request
    await user.click(button('Save the draft'));
    await saysOnly('Everything is saved');
    expect(calls.update).toHaveBeenCalledOnce();
    // The next live event shows its version again, and the next save goes from there
    server = { ...server, version: 6, outcome: 'twelve notes' };
    rerender(pageOf(server));
    await waitFor(() => expect(outcome()).toHaveValue('twelve notes'));
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(calls.update.mock.lastCall?.[2]).toEqual({ title: 'Notes that work!', expected_version: 6 });
  });

  it('shows the newest version when a live event came in between', async () => {
    const { user, rerender } = await inConflict();
    server = { ...server, version: 6, outcome: 'twelve notes' };
    rerender(pageOf(server));
    expect(outcome()).toHaveValue('a small set of notes that you use each day');
    await user.click(button('Undo: moving Step a'));
    await saysOnly(NOW);
    expect(outcome()).toHaveValue('twelve notes');
    // The props of the page never go back to the version of the conflict
    const { props } = routerMock.replace.mock.lastCall?.[0] as { props: (current: object) => { program: Program } };
    expect(props({}).program.version).toBe(6);
  });

  it('waits for the answer of a save that runs before it shows another version', async () => {
    const { user } = await inConflict();
    const answer = late(calls.update, () => refusal(0, ''));
    await user.click(button('Save the draft'));
    await user.click(button('Undo: moving Step a'));
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    expect(screen.queryByText(NOW)).toBeNull();
    expect(outcome()).toHaveValue('a small set of notes that you use each day');

    await answer();
    await saysOnly(NOW);
    expect(outcome()).toHaveValue('ten notes');
  });

  it('keeps the focus in the window when the next save finds another version again', async () => {
    const { user } = await inConflict();
    await user.click(button('See what changed'));
    const answer = late(calls.update, () => ({ ...refusal(409, 'Changed'), current: { ...server, version: 6, outcome: 'twelve notes' } }));
    await user.click(await screen.findByRole('button', { name: 'Save mine too' }));
    await windowIsGone();
    await answer();

    const dialog = await screen.findByRole('dialog', { name: 'This program was changed in another place' });
    expect(within(dialog).getByText('twelve notes')).toBeInTheDocument();
    await act(async () => new Promise((resolve) => setTimeout(resolve, 100)));
    expect(dialog).toContainElement(document.activeElement as HTMLElement);
  });

  it('shows the version of now to a person who changed nothing, and published nothing', async () => {
    const { user } = open(three());
    server = { ...server, version: 5, title: 'Another title' };
    await user.click(button('Publish'));
    await user.click(await screen.findByRole('button', { name: 'Go on editing' }));
    await saysOnly(NOW);
    expect(title()).toHaveValue('Another title');
    expect(calls.publish).not.toHaveBeenCalled();
  });
});

describe('the window of a conflict', () => {
  it('shows the words and the steps of this person where both changed the same', async () => {
    const { user } = open(three());
    server = stored([managed('a'), managed('b')], { version: 5, title: 'Their title', outcome: 'ten notes' });
    await user.type(title(), '!');
    await user.click(button('Move down: Step a'));
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('Their title').closest('li')).toHaveTextContent('Yours: Notes that work!');
    expect(dialog.getByText('1 step removed').closest('li')).toHaveTextContent('Yours: you moved Step a after Step b');
    expect(dialog.getByText('ten notes').closest('li')).not.toHaveTextContent('Yours');
    expect(await violations()).toEqual([]);
  });

  it.each([
    ['the order', [managed('b'), managed('a'), managed('c')], 'The order of the steps there goes.'],
    ['an added step', [managed('a'), managed('b'), managed('c'), managed('d')], 'The step that was added there goes.'],
    ['two removed steps', [managed('c')], 'The steps that were removed there come back.'],
    [
      'a step with other words, and an added one',
      [managed('a', { minutes: 20 }), managed('b'), managed('c'), managed('d')],
      'The step that was added there goes. What was changed in a step there goes.',
    ],
  ])('says what goes with "Replace with mine", and nothing else: %s', async (_what, theirs, words) => {
    const { user } = open(three());
    server = stored(theirs, { version: 5 });
    await user.click(row('Step c'));
    await user.type(screen.getByRole('textbox', { name: 'Minutes' }), '5');
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText(/keeps yours/)).toHaveTextContent(
      `"Replace with mine" keeps yours, and the other one is gone. ${words} The other changes stay.`,
    );
  });

  it('says nothing about the steps when only the other person changed them', async () => {
    const { user } = open(three());
    server = stored([managed('b'), managed('a')], { version: 5, title: 'Their title' });
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('Changed here and in the other place: the title')).toBeInTheDocument();
    expect(dialog.getByText(/keeps yours/).textContent).toBe(
      '"Replace with mine" keeps yours, and the other one is gone. The other changes stay.',
    );
  });

  it('does not promise the return of a step that this person removed too, or cannot open', async () => {
    const { user } = open(stored([managed('a'), managed('b'), closed('x')]));
    server = stored([managed('a', { minutes: 20 })], { version: 5 });
    await user.click(row('Step b'));
    await user.click(button('Remove'));
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.queryByText(/removed there comes? back/)).toBeNull();
    expect(dialog.getByText(/so it does not come back/)).toBeInTheDocument();
  });

  it('asks nothing about a change that both made', async () => {
    const { user } = open(three());
    server = { ...server, version: 5, title: 'Notes that work!', outcome: 'ten notes' };
    await user.type(title(), '!');
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.queryByText(/^Changed here/)).toBeNull();
    expect(dialog.queryByText(/^Yours/)).toBeNull();
    expect(dialog.getByRole('button', { name: 'Save mine too' })).toBeInTheDocument();
  });
});

describe('a page that is refused at the save', () => {
  it('says it at the step and in the bar, and the button for another page has the focus', async () => {
    const { user } = open(three());
    await user.click(button('Move down: Step a'));
    calls.update.mockResolvedValueOnce(
      refusal(422, 'Check the steps', { 'stages.0.steps.1.target': ['Nothing that you can open matches'] }),
    );
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Not saved: Nothing that you can open matches'));
    const another = screen.getByRole('button', { name: 'Choose another target' });
    await waitFor(() => expect(another).toHaveFocus());
    expect(another).toHaveAccessibleDescription('Nothing that you can open matches');
    expect(another.closest('li')).toHaveTextContent('Step a');
    expect(await violations()).toEqual([]);
  });
});

describe('a program that another manager deleted', () => {
  it('is saved again as a new one, without the steps that have no page for this person, and the page says it', async () => {
    const { user } = open(stored([managed('a'), closed('x')]));
    await user.type(title(), '!');
    calls.update.mockResolvedValueOnce(refusal(404, 'Not found'));
    expect(screen.queryByRole('button', { name: 'Save as a new program' })).toBeNull();
    await user.click(button('Save the draft'));
    server = { ...NEW, cuid: 'p9', slug: 'the-new-one' };
    await user.click(await screen.findByRole('button', { name: 'Save as a new program' }));
    await waitFor(() =>
      expect(status()).toHaveTextContent(
        /^Saved as a new program. It is a draft. 1 step has no page that you can open, and is not in it.$/,
      ),
    );
    expect(calls.create).toHaveBeenCalledExactlyOnceWith(
      'c1',
      expect.objectContaining({ title: 'Notes that work!', outcome: 'a small set of notes that you use each day' }),
    );
    expect(stepsSent(calls.create.mock.calls[0]?.[1])).toEqual([expect.objectContaining({ target: { type: 'page', cuid: 'page-a' } })]);
    expect(screen.queryByRole('button', { name: 'Save as a new program' })).toBeNull();
    expect(rows()).toHaveLength(1);
    // The page is now the page of the new program
    await user.type(title(), '?');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenLastCalledWith('c1', 'p9', { title: 'Notes that work!?', expected_version: 1 }));
  });

  it('has other words when the community is not there for a new program', async () => {
    const { user } = open(null);
    await user.keyboard('Notes');
    calls.create.mockResolvedValueOnce(refusal(404, 'Not found'));
    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(status()).toHaveTextContent('Not saved: you can no longer open this community. Your changes are still here.'),
    );
    expect(screen.queryByRole('button', { name: 'Save as a new program' })).toBeNull();
  });
});

describe('the undo after a save', () => {
  it('takes back what was saved, as a new change', async () => {
    const { user } = open(three());
    await user.click(row('Step b'));
    await user.click(button('Remove'));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    await user.click(button('Undo: removing Step b'));
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenCalledTimes(2));
    expect(stepsSent(calls.update.mock.lastCall?.[2])?.[1]).toMatchObject({ target: { type: 'page', cuid: 'page-b' } });
  });

  it('has nothing of a version that another manager made', async () => {
    const { user, rerender } = open(three());
    await user.click(button('Move down: Step a'));
    await user.click(button('Move up: Step a'));
    rerender(pageOf({ ...three(), version: 5, title: 'Another title' }));
    await waitFor(() => expect(title()).toHaveValue('Another title'));
    expect(bar().queryByRole('button', { name: /^Undo/ })).toBeNull();
  });
});

describe('the choice in the picker', () => {
  it('stays after the window was closed, and a page is a step once', async () => {
    const { user } = open(stored([managed('a'), closed('b', { gone: true, own_title: 'Read the guide' })]));
    await user.click(button('Add steps'));
    await user.click(await screen.findByRole('checkbox', { name: /A weekly review/ }));
    await user.click(screen.getByRole('checkbox', { name: /Why notes are lost/ }));
    await user.click(button('Cancel'));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    // One of the two becomes a step in another way
    await user.click(button('Choose another target for: Read the guide'));
    await user.click(await screen.findByRole('button', { name: /A weekly review/ }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    await user.click(button('Add steps'));
    expect(await screen.findByText('1 chosen')).toBeInTheDocument();
    await user.click(button('Add 1 step'));
    await waitFor(() => expect(rowTitles()).toEqual(['Step a', 'A weekly review', 'Why notes are lost']));
  });
});

describe('changes that the tab kept', () => {
  const key = draftKey('u1', 'c1', 'p1');
  const leaveWithChanges = async (program: Program | null = three()) => {
    const { user, unmount } = open(program);
    await user.type(title(), '!!!');
    if (program !== null) {
      await user.click(button('Move down: Step a'));
    }
    unmount();
  };
  const question = () => screen.queryByRole('region', { name: 'You have changes that are not saved.' });

  it('are offered at the next opening, and come back with their steps', async () => {
    await leaveWithChanges();
    const { user } = open(three());
    expect(question()).toBeInTheDocument();
    expect(title()).toHaveValue('Notes that work');
    // One version of the changes at a time
    expect(title().closest('[inert]')).not.toBeNull();
    expect(button('Save the draft').closest('[inert]')).not.toBeNull();
    // It stays in view at each scroll position: the browser goes back to the one of before the reload
    expect(question()).toHaveClass('sticky', 'top-0');
    // The question has the focus, and its answers are the next stops
    expect(question()).toHaveFocus();
    await user.tab();
    expect(button('Take them back')).toHaveFocus();
    expect(await violations()).toEqual([]);
    await user.click(button('Take them back'));
    expect(question()).toBeNull();
    expect(title()).toHaveValue('Notes that work!!!');
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    await waitFor(() => expect(title()).toHaveFocus());
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(readDraft(key)).toBeNull();
  });

  it.each([
    ['a key', () => fireEvent.keyDown(window, { key: 'Tab' })],
    ['the wheel', () => fireEvent.wheel(window)],
    ['a finger', () => fireEvent.touchStart(window)],
    ['a pointer', () => fireEvent.pointerDown(window)],
  ])('are asked in view, also when the browser goes back to the end of the page, until the person moves: %s', async (_what, move) => {
    let see: (entries: { intersectionRatio: number }[]) => void = () => undefined;
    const observe = vi.fn();
    const disconnect = vi.fn();
    vi.stubGlobal(
      'IntersectionObserver',
      class {
        constructor(callback: typeof see) {
          see = callback;
        }
        observe = observe;
        disconnect = disconnect;
      },
    );
    try {
      await leaveWithChanges();
      open(three());
      expect(observe).toHaveBeenCalledExactlyOnceWith(question());
      const scrolled = vi.mocked(Element.prototype.scrollIntoView);
      scrolled.mockClear();
      see([{ intersectionRatio: 1 }]);
      expect(scrolled).not.toHaveBeenCalled();
      see([{ intersectionRatio: 0 }]);
      expect(scrolled).toHaveBeenCalledExactlyOnceWith({ block: 'nearest' });
      expect(scrolled.mock.contexts[0]).toBe(question());
      // A part of it is not enough
      see([{ intersectionRatio: 0.5 }]);
      expect(scrolled).toHaveBeenCalledTimes(2);
      expect(disconnect).not.toHaveBeenCalled();
      move();
      expect(disconnect).toHaveBeenCalled();
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('are gone after "Throw them away", after "Discard" and when nothing is changed any more', async () => {
    await leaveWithChanges();
    const { user, unmount } = open(three());
    await user.click(button('Throw them away'));
    expect(question()).toBeNull();
    expect(title()).toHaveValue('Notes that work');
    expect(readDraft(key)).toBeNull();

    await user.type(title(), '!');
    expect(readDraft(key)).not.toBeNull();
    await user.keyboard('{Backspace}');
    expect(readDraft(key)).toBeNull();

    await user.type(title(), '!');
    act(() =>
      routerMock.listeners.forEach((listener) =>
        listener({ detail: { visit: { only: [], except: [], url: new URL('http://localhost/x') } }, preventDefault: vi.fn() }),
      ),
    );
    await user.click(await screen.findByRole('button', { name: 'Discard' }));
    expect(readDraft(key)).toBeNull();
    unmount();
  });

  it('are never offered to another account, for another program, or after the text in the storage was damaged', async () => {
    await leaveWithChanges();
    const other = render(pageOf(three(), 'u2'));
    expect(question()).toBeNull();
    other.unmount();
    const another = open({ ...three(), cuid: 'p2' });
    expect(question()).toBeNull();
    another.unmount();
    window.sessionStorage.setItem(key, '{"version":4,"draft":{"words":1}}');
    open(three());
    expect(question()).toBeNull();
  });

  it('of an older version go through the window of a conflict', async () => {
    await leaveWithChanges();
    const { user } = open(stored([managed('a'), managed('b'), managed('c')], { version: 5, outcome: 'ten notes', state: 'published' }));
    await user.click(button('Take them back'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('This program was published in another place.')).toBeInTheDocument();
    expect(dialog.getByText('ten notes')).toBeInTheDocument();
    await user.click(dialog.getByRole('button', { name: 'Save mine too' }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved, with the changes from the other place'));
    expect(calls.update.mock.lastCall?.[2]).toMatchObject({ title: 'Notes that work!!!', expected_version: 5 });
    expect(calls.update.mock.lastCall?.[2]).not.toHaveProperty('outcome');
    expect(outcome()).toHaveValue('ten notes');
  });

  it('are still there after a second reload without an answer', async () => {
    await leaveWithChanges();
    open(three()).unmount();
    const { user } = open(three());
    await user.click(button('Take them back'));
    expect(title()).toHaveValue('Notes that work!!!');
  });

  it('wait for the answer: no key saves before it', async () => {
    await leaveWithChanges(null);
    const { user } = open(null);
    expect(question()).toHaveFocus();
    await user.keyboard('{Control>}s{/Control}');
    expect(question()).toHaveFocus();
    expect(status()).toHaveTextContent('Not saved yet');
    expect(calls.create).not.toHaveBeenCalled();
  });

  it('go through the window when only the state changed', async () => {
    await leaveWithChanges();
    const { user } = open({ ...three(), version: 5, state: 'published' });
    await user.click(button('Take them back'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('This program was published in another place.')).toBeInTheDocument();
  });

  it('are not offered when the program already has them', async () => {
    await leaveWithChanges();
    const same = readDraft(key);
    open(stored([managed('b'), managed('a'), managed('c')], { version: 5, title: 'Notes that work!!!' }));
    expect(same).not.toBeNull();
    expect(question()).toBeNull();
  });

  it('stay when "Save as a new program" makes another one', async () => {
    await leaveWithChanges(null);
    const { user } = open(three());
    await user.type(title(), '!');
    calls.update.mockResolvedValueOnce(refusal(404, 'Not found'));
    await user.click(button('Save the draft'));
    const answer = late(calls.create, () => ({
      ok: true,
      message: '',
      data: savedAs({ ...NEW, cuid: 'p9' }, { title: 'Notes that work!' }),
    }));
    await user.click(await screen.findByRole('button', { name: 'Save as a new program' }));
    expect(readDraft(key)).toMatchObject({ version: null, draft: { words: { title: 'Notes that work!' } } });
    await answer();
    await waitFor(() => expect(status()).toHaveTextContent('Saved as a new program.'));
    expect(readDraft(draftKey('u1', 'c1', null))).toMatchObject({ draft: { words: { title: '!!!' } } });
    expect(readDraft(key)).toBeNull();
  });

  it('are not needed for the work: a browser without a storage writes and saves', async () => {
    const full = () => {
      throw new Error('no storage');
    };
    const spies = (['getItem', 'setItem', 'removeItem'] as const).map((name) => vi.spyOn(Storage.prototype, name).mockImplementation(full));
    try {
      const { user } = open(three());
      await user.type(title(), '!');
      await user.click(button('Save the draft'));
      await saysOnly('Saved');
    } finally {
      spies.forEach((spy) => spy.mockRestore());
    }
  });

  it('of a new program come back too, and get the key of the program at the first save', async () => {
    await leaveWithChanges(null);
    const { user } = open(null);
    await user.click(button('Take them back'));
    expect(title()).toHaveValue('!!!');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(readDraft(draftKey('u1', 'c1', null))).toBeNull();
    await user.type(title(), '?');
    expect(readDraft(draftKey('u1', 'c1', null))).toBeNull();
    expect(readDraft(key)).toMatchObject({ version: 1, draft: { words: { title: '!!!?' } } });
  });
});

describe('the stages (#1865)', () => {
  const two = (changes: Partial<Program> = {}) =>
    stagedOf(
      [
        programStageOf('s1', [managed('a'), managed('b')], { title: 'Collect', result: 'Ten notes' }),
        programStageOf('s2', [managed('c')], { title: 'Connect', result: 'Ten links' }),
      ],
      { state: 'draft', version: 4, published_at: null, ...changes },
    );
  const stage = (number: number) => screen.getByRole('listitem', { name: `Stage ${number}` });
  const inStage = (number: number) => within(stage(number));
  const field = (number: number, name: string | RegExp) => inStage(number).getByRole('textbox', { name });
  const RESULT = 'At the end of this stage, they have';
  const titlesIn = (number: number) =>
    within(inStage(number).getByRole('list', { name: `Steps of stage ${number}` }))
      .getAllByRole('listitem')
      .map((item) => item.querySelector('button[aria-expanded]')?.textContent);
  const step = (name: string) => screen.getAllByRole('button', { name }).find((one) => one.hasAttribute('aria-expanded')) as HTMLElement;
  const more = async (user: ReturnType<typeof userEvent.setup>, number: number, item: string) => {
    await user.click(button(`More for stage ${number}`));
    await user.click(await screen.findByRole('menuitem', { name: item }));
  };
  const stagesSent = () =>
    calls.update.mock.lastCall?.[2].stages?.map(({ steps, ...words }) => [words, steps.map((one) => one.cuid ?? one.target)]);

  it('are not there for one stage: no title and no result, only the way to a second one', async () => {
    const { user } = open(three());
    expect(screen.queryByText(/Stage 1/)).toBeNull();
    expect(screen.queryByRole('textbox', { name: RESULT })).toBeNull();
    await user.click(step('Step a'));
    expect(screen.queryByRole('button', { name: /^Stage of/ })).toBeNull();
    expect(button('Add a second stage')).toBeInTheDocument();
    expect(screen.getByText('A long program is easier in stages. Each stage ends with a result.')).toBeInTheDocument();
  });

  it('wait for the first step: before it, there is no way to a second stage', () => {
    open(stored([]));
    expect(screen.queryByRole('button', { name: 'Add a second stage' })).toBeNull();
  });

  it('come one by one: the new stage has the focus in its title, and the first one shows its words', async () => {
    const { user } = open(three());
    await user.click(button('Add a second stage'));
    await waitFor(() => expect(field(2, 'Title')).toHaveFocus());
    expect(status()).toHaveTextContent('Stage 2 added');
    await user.keyboard('Connect');
    expect(inStage(2).getByText('No step yet')).toBeInTheDocument();
    expect(field(1, RESULT)).toHaveValue('Ten notes');
    await user.type(field(1, 'Title'), 'Collect');
    await write(field(2, RESULT), 'ten links');
    expect(await violations()).toEqual([]);
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(stagesSent()).toEqual([
      [{ cuid: 's1', title: 'Collect', text: null, result: 'Ten notes' }, ['a', 'b', 'c']],
      [{ title: 'Connect', text: null, result: 'ten links' }, []],
    ]);
    // The next save sends nothing twice, and the stage has its row now
    await user.type(field(2, RESULT), ' more');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenCalledTimes(2));
    expect(stagesSent()?.[1]?.[0]).toEqual({ cuid: 'saved-stage-1', title: 'Connect', text: null, result: 'ten links more' });
  });

  it('take the steps that the picker gives, each stage its own', async () => {
    const { user } = open(two());
    await user.click(button('Add steps to stage 1'));
    await user.click(await screen.findByRole('checkbox', { name: /A weekly review/ }));
    expect(within(screen.getByRole('dialog')).getByRole('heading', { name: 'Add steps to stage 1' })).toBeInTheDocument();
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: /^Add/ }));
    await windowIsGone();
    expect(titlesIn(1)).toEqual(['Step a', 'Step b', 'A weekly review']);
    expect(titlesIn(2)).toEqual(['Step c']);
    await waitFor(() => expect(button('Add steps to stage 1')).toHaveFocus());
    await user.click(button(/^Undo: adding/));
    await waitFor(() => expect(button('Add steps to stage 1')).toHaveFocus());
  });

  it('move with their steps, and the focus stays on the button', async () => {
    const { user } = open(two());
    expect(button('Move up: stage 1')).toHaveAttribute('aria-disabled', 'true');
    expect(button('Move down: stage 2')).toHaveAttribute('aria-disabled', 'true');
    await user.click(button('Move down: stage 1'));
    expect(field(1, 'Title')).toHaveValue('Connect');
    expect(titlesIn(2)).toEqual(['Step a', 'Step b']);
    expect(button('Move down: stage 2')).toHaveFocus();
    expect(status().textContent?.replace(/[\u2066-\u2069]/g, '')).toBe('Now stage 2, Collect');
    // The numbers that the members see follow
    expect(stage(1)).toHaveTextContent(/1Step c/);
    expect(stage(2)).toHaveTextContent(/2Step a/);
  });

  it('give a step to each other: with the arrows, with "Stage" and with a new stage that begins there', async () => {
    const { user } = open(two());
    await user.click(button('Move down: Step b'));
    expect([titlesIn(1), titlesIn(2)]).toEqual([['Step a'], ['Step b', 'Step c']]);
    expect(button('Move down: Step b')).toHaveFocus();

    await user.click(step('Step a'));
    await user.click(button(/^Stage of .?Step a.?: \d\. /));
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual(['1. Collect', '2. Connect']);
    await user.click(screen.getByRole('option', { name: '2. Connect' }));
    expect(titlesIn(2)).toEqual(['Step b', 'Step c', 'Step a']);
    // "Place" is beside it, and has the places of that stage
    await waitFor(() => expect(button(/^Stage of .?Step a.?: \d\. /)).toHaveFocus());
    await user.click(button(/^Place of .?Step a.?: /));
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
      'First',
      'After: 1. Step b',
      'After: 2. Step c',
    ]);
    await user.click(screen.getByRole('option', { name: 'After: 1. Step b' }));
    expect(titlesIn(2)).toEqual(['Step b', 'Step a', 'Step c']);

    await user.click(button('Start a new stage here'));
    await waitFor(() => expect(field(3, 'Title')).toHaveFocus());
    expect([titlesIn(2), titlesIn(3)]).toEqual([['Step b'], ['Step a', 'Step c']]);
    // The first step of a stage begins it already
    await user.click(step('Step a'));
    expect(screen.queryByRole('button', { name: 'Start a new stage here' })).toBeNull();
    await user.click(button('Undo: the new stage'));
    await waitFor(() => expect(button('Add a stage')).toHaveFocus());
    expect(titlesIn(2)).toEqual(['Step b', 'Step a', 'Step c']);
  });

  it('keep their steps when they are deleted, unless the person says another thing', async () => {
    const { user } = open(two());
    await more(user, 2, 'Delete the stage');
    const dialog = within(await screen.findByRole('dialog', { name: /^Delete stage 2/ }));
    expect(dialog.getByText('Its title and its result go. You can undo it until you leave the page.')).toBeInTheDocument();
    expect(dialog.getByRole('group', { name: 'Its step' })).toBeInTheDocument();
    expect(dialog.getByRole('radio', { name: /^Keep it, in stage 1/ })).toBeChecked();
    expect(await violations()).toEqual([]);
    await user.click(dialog.getByRole('button', { name: 'Delete the stage' }));
    await windowIsGone();
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    await waitFor(() => expect(button('Add a second stage')).toHaveFocus());
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    // Each step has its row still: what members did in it stays
    expect(stagesSent()).toEqual([[{ cuid: 's1', title: null, text: null, result: 'Ten notes' }, ['a', 'b', 'c']]]);

    // After the save too, "Undo" gives the stage back with its words, as a new one
    await user.click(button(/^Undo: removing stage 2/));
    await waitFor(() => expect(field(2, 'Title')).toHaveFocus());
    expect(field(1, 'Title')).toHaveValue('Collect');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenCalledTimes(2));
    expect(stagesSent()).toEqual([
      [{ cuid: 's1', title: 'Collect', text: null, result: 'Ten notes' }, ['a', 'b']],
      [{ title: 'Connect', text: null, result: 'Ten links' }, ['c']],
    ]);
  });

  it('take their steps with them when the person chooses it, and the choice is new for the next stage', async () => {
    const { user } = open(
      stagedOf(
        [
          programStageOf('s1', [managed('a'), managed('b')], { title: 'Collect' }),
          programStageOf('s2', [managed('c')], { title: 'Connect' }),
          programStageOf('s3', [managed('d')], { title: 'Share' }),
        ],
        { state: 'published', version: 4 },
      ),
    );
    await more(user, 1, 'Delete the stage');
    const dialog = within(await screen.findByRole('dialog', { name: /^Delete stage 1/ }));
    // A member can have marked the result of a stage of a published program
    expect(
      dialog.getByText('Members who said that they have its result lose that mark. What they did in its steps stays.'),
    ).toBeInTheDocument();
    expect(dialog.getByRole('radio', { name: /^Keep them, in stage 2/ })).toBeChecked();
    await user.click(dialog.getByRole('radio', { name: 'Remove them from the program too' }));
    await user.click(dialog.getByRole('button', { name: 'Delete the stage' }));
    await windowIsGone();
    expect([titlesIn(1), titlesIn(2)]).toEqual([['Step c'], ['Step d']]);
    await waitFor(() => expect(field(1, 'Title')).toHaveFocus());

    await more(user, 2, 'Delete the stage');
    expect(await screen.findByRole('radio', { name: /^Keep it, in stage 1/ })).toBeChecked();
    await user.click(button('Cancel'));
    await windowIsGone();
    expect(titlesIn(2)).toEqual(['Step d']);
  });

  it('go without a question when they are empty', async () => {
    const { user } = open(two());
    await user.click(button('Add a stage'));
    await waitFor(() => expect(field(3, 'Title')).toHaveFocus());
    await more(user, 3, 'Delete the stage');
    expect(screen.queryByRole('dialog')).toBeNull();
    await waitFor(() => expect(field(2, 'Title')).toHaveFocus());
    expect(screen.getAllByRole('listitem', { name: /^Stage \d$/ })).toHaveLength(2);
  });

  it('have a text before the steps for a person who asks for it, with its lines', async () => {
    const { user } = open(two());
    expect(screen.queryByRole('textbox', { name: /^Text before the steps/ })).toBeNull();
    await more(user, 2, 'Add a text');
    const text = field(2, /^Text before the steps/);
    await waitFor(() => expect(text).toHaveFocus());
    await user.keyboard('Take two notes.{Enter}No more.');
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(stagesSent()?.[1]?.[0]).toMatchObject({ text: 'Take two notes.\nNo more.' });
  });

  it('leave the text of the only stage in a field, because the members read it', async () => {
    const { user } = open(stored([], { stages: [programStageOf('s1', [managed('a')], { text: 'Bring two notes.' })] }));
    const text = screen.getByRole('textbox', { name: /^Text before the steps/ });
    await user.clear(text);
    // The field stays under the hands of the person
    expect(text).toHaveFocus();
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(stagesSent()?.[0]?.[0]).toMatchObject({ text: null });
  });

  it('say what each of them needs before the publication, and each line goes to its place', async () => {
    const { user } = open(
      stagedOf([programStageOf('s1', [managed('a')], { title: 'Collect', result: null }), programStageOf('s2', [], { title: 'Connect' })], {
        state: 'draft',
        version: 4,
        published_at: null,
      }),
    );
    expect(screen.queryByText('Write the result of stage 1.')).toBeNull();
    // The stage without a step is one of the stages that the person sees here
    expect(screen.getByText(/^2 stages, 1 step/)).toBeInTheDocument();
    await user.click(button('Publish'));
    await waitFor(() => expect(field(1, RESULT)).toHaveFocus());
    expect(field(1, RESULT)).toHaveAccessibleDescription(/^Write the result of stage 1\./);
    expect(inStage(2).getByText('Add a step to stage 2, or delete it.')).toBeInTheDocument();
    await user.click(bar().getByRole('button', { name: 'Add a step to stage 2, or delete it.' }));
    await waitFor(() => expect(button('Add steps to stage 2')).toHaveFocus());
    expect(calls.publish).not.toHaveBeenCalled();
  });

  it('are not red before the person writes, also after the saves of a published program', async () => {
    const { user } = open(two({ state: 'published', published_at: new Date('2026-12-20T10:00:00Z') }));
    const missing = (number: number) => screen.queryByText(`Write the title of stage ${number}.`);
    // A save that says what is missing, then one that works
    await user.clear(field(2, 'Title'));
    await user.click(button('Save'));
    await waitFor(() => expect(status()).toHaveTextContent('Not saved: a published program needs this. Write the title of stage 2.'));
    expect(field(2, 'Title')).toHaveAccessibleDescription(/^Write the title of stage 2\./);
    await user.type(field(2, 'Title'), 'Link');
    await user.click(button('Save'));
    await saysOnly('Saved');
    await user.click(button('Add a stage'));
    await waitFor(() => expect(field(3, 'Title')).toHaveFocus());
    expect(missing(3)).toBeNull();
    expect(field(3, 'Title')).not.toHaveAttribute('aria-invalid', 'true');
    await user.click(button('Save'));
    await waitFor(() => expect(field(3, 'Title')).toHaveAccessibleDescription(/^Write the title of stage 3\./));
  });

  it('have the refusals of the server and a text that is too long at their fields', async () => {
    const { user } = open(two());
    await user.type(field(2, 'Title'), '!');
    calls.update.mockResolvedValueOnce(refusal(422, 'Check the stages', { 'stages.1.title': ['This title is not possible'] }));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Not saved: This title is not possible'));
    await waitFor(() => expect(field(2, 'Title')).toHaveFocus());
    expect(field(2, 'Title')).toHaveAccessibleDescription(/^This title is not possible/);

    fireEvent.change(field(1, RESULT), { target: { value: 'a'.repeat(201) } });
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Not saved: a text is too long.'));
    await waitFor(() => expect(field(1, RESULT)).toHaveFocus());
    expect(calls.update).toHaveBeenCalledOnce();
  });

  it('are shown to a member as the page does, before the save', async () => {
    const { user } = open(two());
    await user.type(field(1, 'Title'), ' notes');
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    const page = within(screen.getByRole('article', { name: 'Notes that work' }));
    expect(page.getByRole('button', { name: /^Stage 1: Collect notes/ })).toBeInTheDocument();
    expect(page.getByText('Ten links')).toBeInTheDocument();
    expect(page.queryByRole('checkbox')).toBeNull();
  });

  it('of another manager are never replaced without a question, and come back with "Save mine"', async () => {
    const { user } = open(two());
    // The other manager deleted the second stage and kept its step
    server = stagedOf([programStageOf('s1', [managed('a'), managed('b'), managed('c')], { title: null })], {
      state: 'draft',
      version: 5,
      published_at: null,
    });
    await write(field(2, RESULT), ' and more');
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog', { name: 'This program was changed in another place' }));
    expect(dialog.getByText('1 stage removed')).toBeInTheDocument();
    expect(dialog.getByText(/The stage that was removed there comes back\./)).toBeInTheDocument();
    expect(server.version).toBe(5);
    await user.click(dialog.getByRole('button', { name: /mine|my version/i }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
    expect(stagesSent()).toEqual([
      [{ cuid: 's1', title: 'Collect', text: null, result: 'Ten notes' }, ['a', 'b']],
      [{ title: 'Connect', text: null, result: 'Ten links and more' }, ['c']],
    ]);
  });

  it('come back with the changes that the tab kept', async () => {
    const { user, unmount } = open(two());
    await user.click(button('Move down: Step b'));
    await user.type(field(2, 'Title'), ' them');
    unmount();
    const again = open(two());
    await again.user.click(button('Take them back'));
    expect(field(2, 'Title')).toHaveValue('Connect them');
    expect([titlesIn(1), titlesIn(2)]).toEqual([['Step a'], ['Step b', 'Step c']]);
  });

  it.each([
    ['up', 2, 1],
    ['down', 1, 2],
  ])('keep the focus on the button that moved them: %s', async (by, from, to) => {
    open(two());
    // As in a browser that does not focus a button on a press
    fireEvent.click(button(`Move ${by}: stage ${from}`));
    await waitFor(() => expect(button(`Move ${by}: stage ${to}`)).toHaveFocus());
  });

  it.each([
    [1, 'Add steps'],
    [2, 'Add a stage'],
    [MAX_STAGES_PER_PROGRAM, 'Add steps to stage 12'],
  ])('can be passed with one press on a long path of %s stages', async (count, goesTo) => {
    const stages = Array.from({ length: count }, (_, at) =>
      programStageOf(
        `s${at}`,
        Array.from({ length: 12 / count + 1 }, (_one, step) => managed(`${at}-${step}`)),
        { title: `Title ${at}` },
      ),
    );
    const { user } = open(stagedOf(stages, { state: 'draft', version: 4, published_at: null }));
    await user.click(button(/^Go past the \d+ steps$/));
    expect(button(goesTo)).toHaveFocus();
  });

  it('say that the members lose their mark also in a draft that was published once', async () => {
    const { user } = open(two({ published_at: new Date('2026-12-20T10:00:00Z') }));
    await more(user, 2, 'Delete the stage');
    const dialog = within(await screen.findByRole('dialog', { name: /^Delete stage 2/ }));
    expect(dialog.getByText(/^Members who said that they have its result lose that mark/)).toBeInTheDocument();
  });

  it('are saved in a body that the server takes, from two stages to one and with a reload after it', async () => {
    const { user, unmount } = open(two({ state: 'published', published_at: new Date('2026-12-20T10:00:00Z') }));
    await more(user, 1, 'Delete the stage');
    await user.click(await screen.findByRole('button', { name: 'Delete the stage' }));
    await windowIsGone();
    await user.click(button('Save'));
    await saysOnly('Saved');
    unmount();
    open(server);
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    expect(screen.queryByText(/^Stage 1/)).toBeNull();
  });
});

describe('a draft that was made from a course (#1865)', () => {
  const made = () =>
    stagedOf(
      [
        programStageOf('s1', [managed('a')], { title: 'Collect', result: null }),
        programStageOf('s2', [managed('b')], { title: 'Connect', result: null }),
      ],
      { state: 'draft', version: 1 },
    );
  afterEach(() => window.history.replaceState(null, '', '/'));

  it('says what was made, and what to write now', () => {
    window.history.replaceState(null, '', '/edit?made=from-course');
    const { unmount } = open(made());
    expect(screen.getByText('This draft has the lessons of the course')).toBeInTheDocument();
    expect(screen.getByText(/^Each section became a stage/)).toBeInTheDocument();
    unmount();
    open(three());
    expect(screen.getByText(/^Each lesson became a step/)).toBeInTheDocument();
  });

  it('keeps these words after a second stage: that one was not a section', async () => {
    window.history.replaceState(null, '', '/edit?made=from-course');
    const { user } = open(three());
    await user.click(button('Add a second stage'));
    expect(screen.getByText(/^Each lesson became a step/)).toBeInTheDocument();
    expect(screen.queryByText(/^Each section became a stage/)).toBeNull();
  });

  it('says nothing for another program', () => {
    open(made());
    expect(screen.queryByText('This draft has the lessons of the course')).toBeNull();
  });
});

describe('who can start the program', () => {
  const choice = (name: string) => screen.getByRole('radio', { name });
  const FOR_GROUPS = 'Only the people of these access groups';
  const group = (name: string) => screen.findByRole('checkbox', { name: new RegExp(`^${name}`) });
  const linkWords = () => screen.getByRole('textbox', { name: 'Words of the link' });
  const address = () => screen.getByRole('textbox', { name: 'Web address' });
  const GOLD = { cuid: 'g2', name: 'Gold' };
  const forGold = (changes: Partial<Program> = {}) =>
    stored([managed('a')], {
      door: 'groups',
      access_groups: [GOLD],
      way_in_name: 'See Gold',
      way_in_url: 'https://example.com/gold',
      ...changes,
    });

  it('saves the groups and the link, and nothing else of the program', async () => {
    const { user } = open(three());
    expect(choice('Every member')).toBeChecked();
    await user.click(choice(FOR_GROUPS));
    await user.click(await group('Gold'));
    await write(linkWords(), 'See Gold');
    await write(address(), 'example.com/gold');
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(calls.update).toHaveBeenLastCalledWith('c1', 'p1', {
      door: 'groups',
      access_groups: ['g2'],
      way_in_name: 'See Gold',
      way_in_url: 'https://example.com/gold',
      expected_version: 4,
    });
    expect(await violations()).toEqual([]);
  });

  it('keeps the words of the link and the groups when the person goes to every member and back, until a save', async () => {
    const { user } = open(forGold());
    expect(await group('Gold')).toBeChecked();
    await user.type(linkWords(), ' today');
    await user.click(choice('Every member'));
    expect(screen.queryByRole('textbox', { name: 'Web address' })).toBeNull();
    await user.click(choice(FOR_GROUPS));
    expect(await group('Gold')).toBeChecked();
    expect(linkWords()).toHaveValue('See Gold today');
    expect(address()).toHaveValue('https://example.com/gold');

    await user.click(choice('Every member'));
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(calls.update).toHaveBeenLastCalledWith('c1', 'p1', { door: 'members', expected_version: 4 });
    await user.click(choice(FOR_GROUPS));
    expect(await group('Gold')).not.toBeChecked();
    expect(linkWords()).toHaveValue('');
    expect(address()).toHaveValue('');
  });

  it('is no change when the person goes back to every member, and a newer load of the program keeps what they wrote', async () => {
    const program = three();
    const { user, rerender } = open(program);
    await user.click(choice(FOR_GROUPS));
    await write(linkWords(), 'See Gold');
    await user.click(choice('Every member'));
    await saysOnly('Everything is saved');
    rerender(pageOf({ ...program }));
    await user.click(choice(FOR_GROUPS));
    expect(linkWords()).toHaveValue('See Gold');
  });

  it.each([
    ['words without an address', 'See Gold', '', 'Web address', 'Write the web address of the link.'],
    ['an address without words', '', 'https://example.com', 'Words of the link', 'Write the words of the link.'],
    ['another scheme', 'See Gold', 'javascript:alert(1)', 'Web address', 'Write a web address, for example https://example.com/gold.'],
  ])('refuses %s at its field, and not for a program that is for every member', async (_what, name, url, field, text) => {
    const { user } = open(stored([managed('a')], { door: 'groups', access_groups: [GOLD], way_in_name: null, way_in_url: null }));
    if (name !== '') {
      await user.type(linkWords(), name);
    }
    if (url !== '') {
      await user.type(address(), url);
    }
    await user.click(button('Save the draft'));
    await saysOnly(`Not saved: ${text}`);
    const wrong = screen.getByRole('textbox', { name: field });
    await waitFor(() => expect(wrong).toHaveFocus());
    expect(wrong).toHaveAccessibleDescription(expect.stringContaining(text));
    expect(calls.update).not.toHaveBeenCalled();

    await user.click(choice('Every member'));
    await user.click(button('Save the draft'));
    await saysOnly('Saved');
  });

  it('asks for a group before the publication, and leads to the first one', async () => {
    const { user } = open(stored([managed('a')], { door: 'groups', access_groups: [], way_in_name: null, way_in_url: null }));
    const first = await group('Editors');
    await user.click(button('Publish'));
    expect(first).toHaveFocus();
    expect(first).toHaveAccessibleDescription('Choose at least one group, or open the program to every member.');
    expect(calls.update).not.toHaveBeenCalled();
    expect(calls.publish).not.toHaveBeenCalled();
    first.blur();
    await user.click(bar().getByRole('button', { name: 'Choose at least one group, or open the program to every member.' }));
    await waitFor(() => expect(first).toHaveFocus());
    await user.click(first);
    await user.click(button('Publish'));
    await saysOnly('Published');
  });

  it('keeps a group in a published program, and still saves the rest when its last group was deleted', async () => {
    const { user, unmount } = open(forGold({ state: 'published' }));
    await user.click(await group('Gold'));
    await user.click(button('Save'));
    await waitFor(() => expect(status()).toHaveTextContent('Not saved: a published program needs this. Choose at least one group'));
    expect(calls.update).not.toHaveBeenCalled();
    unmount();
    window.sessionStorage.clear();

    const { user: later } = open(forGold({ state: 'published', access_groups: [] }));
    await later.type(title(), ' again');
    await later.click(button('Save'));
    await saysOnly('Saved');
    expect(calls.update).toHaveBeenLastCalledWith('c1', 'p1', { title: 'Notes that work again', expected_version: 4 });
  });

  it('puts the refusal of the server at the groups', async () => {
    const { user } = open(forGold());
    calls.update.mockResolvedValueOnce(refusal(422, 'No', { access_groups: ['Choose groups of this community'] }));
    await user.click(await group('Editors'));
    await user.click(button('Save the draft'));
    await saysOnly('Not saved: Choose groups of this community');
    await waitFor(async () => expect(await group('Editors')).toHaveFocus());
    expect(await group('Editors')).toHaveAccessibleDescription(expect.stringContaining('Choose groups of this community'));
  });

  it('says in a conflict what the other place changed, and keeps the other parts of both', async () => {
    const { user } = open(forGold());
    server = { ...forGold(), version: 5, access_groups: [GOLD, { cuid: 'g1', name: 'Editors' }], way_in_name: null, way_in_url: null };
    await user.type(title(), ' again');
    await user.click(button('Save the draft'));
    const dialog = within(await screen.findByRole('dialog'));
    expect(dialog.getByText("The part 'Who can start it'").closest('li')).toHaveTextContent(
      'Only these access groups: Gold, EditorsBefore: Only these access groups: GoldThe link for the others: no linkBefore: See Gold (https://example.com/gold)',
    );
    await user.click(dialog.getByRole('button', { name: 'Save mine too' }));
    await waitFor(() => expect(calls.update).toHaveBeenLastCalledWith('c1', 'p1', { title: 'Notes that work again', expected_version: 5 }));
    await windowIsGone();
    expect(await group('Editors')).toBeChecked();
  });

  it('gives back a draft that the tab kept with the old names of the link (#1915)', async () => {
    const { user, unmount } = open(forGold());
    await user.type(linkWords(), ' today');
    unmount();
    const key = draftKey('u1', 'c1', 'p1');
    const kept = window.sessionStorage.getItem(key) ?? '';
    const old = kept.replaceAll('"wayInName"', '"offerName"').replaceAll('"wayInUrl"', '"offerUrl"');
    expect(old).toContain('"offerName":"See Gold today","offerUrl":"https://example.com/gold"');
    expect(old).not.toContain('wayIn');
    window.sessionStorage.setItem(key, old);

    const { user: later } = open(forGold());
    await later.click(button('Take them back'));
    expect(linkWords()).toHaveValue('See Gold today');
    expect(address()).toHaveValue('https://example.com/gold');
    await later.click(button('Save the draft'));
    await saysOnly('Saved');
    expect(calls.update).toHaveBeenLastCalledWith('c1', 'p1', {
      door: 'groups',
      access_groups: ['g2'],
      way_in_name: 'See Gold today',
      way_in_url: 'https://example.com/gold',
      expected_version: 4,
    });
  });

  it.each([
    ['only the words', ['wayInName', 'offerName']],
    ['only the address', ['wayInUrl', 'offerUrl']],
  ] as const)('gives back a draft with %s under an old name (#1915)', async (_what, [name, old]) => {
    const { user, unmount } = open(forGold());
    await user.type(linkWords(), ' today');
    unmount();
    const key = draftKey('u1', 'c1', 'p1');
    window.sessionStorage.setItem(key, (window.sessionStorage.getItem(key) ?? '').replaceAll(`"${name}"`, `"${old}"`));
    expect(readDraft(key)?.draft.door).toEqual({
      who: 'groups',
      groups: [GOLD],
      wayInName: 'See Gold today',
      wayInUrl: 'https://example.com/gold',
    });
  });

  it('gives the groups back after a reload of the page', async () => {
    const { user, unmount } = open(three());
    await user.click(choice(FOR_GROUPS));
    await user.click(await group('Gold'));
    unmount();
    open(server);
    await user.click(button('Take them back'));
    expect(await group('Gold')).toBeChecked();
  });
});

describe('the check of the program', () => {
  const line = (code: ProgramCheckLine['code'], text: string, step: string | null = null): ProgramCheckLine => ({
    code,
    text,
    step,
    asks: code === 'nobody_completes',
  });
  const NOBODY = line('nobody_completes', 'Nobody who starts by this group can complete this program: step 2 is closed for them.', 'b');
  const answerCheck = (...data: ProgramCheckLine[]) => calls.check.mockResolvedValue({ ok: true, message: '', data });
  const box = () => within(screen.getByRole('complementary', { name: 'Check of the program' }));
  // The page has the box two times, and CSS shows one of them: beside the path, or above it
  const lineButton = async (text: string) => (await box().findAllByRole('button', { name: text }))[0] as HTMLElement;
  const says = (text: string) => waitFor(() => expect(box().getAllByText(text)).not.toHaveLength(0));

  it('runs when the page opens and after each save, and not for a program that is not saved', async () => {
    const { unmount } = open(null);
    expect(calls.check).not.toHaveBeenCalled();
    expect(screen.queryByRole('complementary')).toBeNull();
    unmount();

    answerCheck(line('no_minutes', '1 step has no minutes, so the page shows no total.', 'c'));
    const { user } = open(three());
    await says('1 thing to look at');
    await says('None of this stops you.');
    expect(calls.check.mock.calls).toEqual([['c1', 'p1']]);
    await user.type(title(), ' again');
    await says('This is about the version that is saved. Save, and the check runs again.');
    answerCheck();
    await user.click(button('Save the draft'));
    await says('The check found nothing');
    expect(calls.check).toHaveBeenCalledTimes(2);
    expect(box().queryByText('None of this stops you.')).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('is not there for a program without a step, and never says that no group stops nobody', async () => {
    answerCheck(line('no_group', 'No group can start this program.'));
    const { unmount } = open(stored([], { door: 'groups', access_groups: [], way_in_name: null, way_in_url: null }));
    await waitFor(() => expect(calls.check).toHaveBeenCalled());
    expect(screen.queryByRole('complementary')).toBeNull();
    unmount();

    open(stored([managed('a')], { door: 'groups', access_groups: [], way_in_name: null, way_in_url: null }));
    await says('People who started it go on.');
    expect(box().queryByText('None of this stops you.')).toBeNull();
  });

  it('leads each line to its place', async () => {
    answerCheck(
      line('no_minutes', 'No minutes', 'c'),
      line('closed', 'Closed', 'b'),
      line('no_group', 'No group can start this program.'),
      line('closed', 'Taken out', 'z'),
    );
    const { user } = open(
      stored([managed('a'), managed('b'), managed('c')], { door: 'groups', access_groups: [], way_in_name: null, way_in_url: null }),
    );
    const editors = await screen.findByRole('checkbox', { name: /^Editors/ });
    await user.click(await lineButton('No minutes'));
    await waitFor(() => expect(screen.getByRole('textbox', { name: /Minutes/ })).toHaveFocus());
    // What is above each of them stays in view when the browser scrolls to it
    expect(document.activeElement).toHaveClass('scroll-mt-14');
    await user.click(await lineButton('Closed'));
    await waitFor(() => expect(row('Step b')).toHaveFocus());
    expect(document.activeElement).toHaveClass('scroll-mt-14');
    await user.click(await lineButton('No group can start this program.'));
    await waitFor(() => expect(editors).toHaveFocus());
    expect(editors.closest('.\\[\\&_input\\]\\:scroll-mt-14')).not.toBeNull();
    await user.click(await lineButton('Taken out'));
    await waitFor(() => expect(button('Add steps')).toHaveFocus());
  });

  it('asks one time before the publication when nobody can complete it, and goes to the step after a refusal', async () => {
    answerCheck(NOBODY, line('long_start', 'The first step is long.', 'a'));
    const { user } = open(three());
    await says('2 things to look at');
    await user.click(button('Publish'));
    const dialog = await screen.findByRole('dialog', { name: 'Publish it with closed steps?' });
    expect(dialog).toHaveAccessibleDescription(NOBODY.text);
    expect(await violations()).toEqual([]);
    await user.click(within(dialog).getByRole('button', { name: 'Go back to the steps' }));
    await saysOnly('Saved as a draft. Not published yet.');
    await waitFor(() => expect(row('Step b')).toHaveFocus());
    // At the opening, and one time for the version of the save
    expect(calls.check).toHaveBeenCalledTimes(2);
    expect(calls.update).toHaveBeenCalledTimes(1);
    expect(calls.publish).not.toHaveBeenCalled();

    await windowIsGone();
    await user.click(button('Publish'));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Publish it' }));
    await saysOnly('Published');
    expect(calls.publish).toHaveBeenCalledTimes(1);
    await windowIsGone();
    await waitFor(() => expect(button('Save')).toHaveFocus());
  });

  it('asks nothing for the other lines, nor at a save of a published program', async () => {
    answerCheck(line('closed', 'Step 2 is not open for Gold.', 'b'));
    const { user, unmount } = open(three());
    await user.click(button('Publish'));
    await saysOnly('Published');
    unmount();

    answerCheck(NOBODY);
    const { user: later } = open(stored([managed('a')], { state: 'published' }));
    await later.type(title(), ' again');
    await later.click(button('Save'));
    await saysOnly('Saved');
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('says that it did not load, never that it found nothing, and stops no publication', async () => {
    calls.check.mockResolvedValue(refusal(500, 'No'));
    const { user } = open(three());
    await says('The check did not load');
    expect(box().queryByText('The check found nothing')).toBeNull();
    await user.click(button('Publish'));
    await saysOnly('Published');
    answerCheck();
    await user.click(await lineButton('Try again'));
    await says('The check found nothing');
  });

  it('shows the answer of the last question', async () => {
    let answerFirst: (value: Awaited<ReturnType<typeof api.check>>) => void = () => undefined;
    calls.check.mockReturnValueOnce(new Promise((resolve) => (answerFirst = resolve)));
    const { user } = open(three());
    expect(box().getAllByText('Checking the program')).not.toHaveLength(0);
    await user.type(title(), ' again');
    await user.click(button('Save the draft'));
    await says('The check found nothing');
    await act(async () => answerFirst({ ok: true, message: '', data: [line('closed', 'Old', 'b')] }));
    await says('The check found nothing');
  });
});
