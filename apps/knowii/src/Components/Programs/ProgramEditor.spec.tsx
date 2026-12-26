import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiReplaceResult, Program, ProgramChanges, ProgramInput, ProgramStep, ProgramTarget } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { closedStepOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { ProgramEditor } from './ProgramEditor';

type Listener = (event: { detail: { visit: { only: string[]; except: string[]; url: URL } }; preventDefault: () => void }) => void;
const routerMock = vi.hoisted(() => ({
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
  remove: vi.spyOn(api, 'remove'),
  findTargets: vi.spyOn(api, 'findTargets'),
  targetCourse: vi.spyOn(api, 'targetCourse'),
};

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
  const { stages, expected_version: _version, ...words } = input as ProgramChanges;
  const old = new Map((before.stages?.[0]?.steps ?? []).map((step) => [step.cuid, step]));
  const steps = stages?.[0]?.steps.map((entry, at): ProgramStep => {
    const kept = entry.cuid === undefined ? undefined : old.get(entry.cuid);
    const page = entry.target?.type === 'page' ? PAGES.find((one) => one.cuid === (entry.target as { cuid: string }).cuid) : undefined;
    const title = entry.title ?? null;
    const words = { own_title: title, minutes: entry.minutes ?? null, required: entry.required ?? true, only_if: entry.only_if ?? null };
    if (kept) {
      return { ...kept, ...words, title: title ?? kept.target_title ?? null };
    }
    return managed(`saved-${at}`, {
      ...words,
      title: title ?? page?.title ?? null,
      target_title: page?.title ?? null,
      ...(entry.target?.type === 'link' ? { type: 'link', target: entry.target } : { type: 'page' }),
    });
  });
  return stored(steps ?? before.stages?.[0]?.steps ?? [], {
    ...before,
    ...Object.fromEntries(Object.entries(words).filter(([, value]) => value !== undefined)),
    emoji: words.emoji === undefined ? before.emoji : (words.emoji ?? ''),
    version: (before.version ?? 0) + 1,
    ...(steps === undefined ? {} : { stages: [{ cuid: 's1', title: null, text: null, result: null, steps }] }),
  });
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
  routerMock.listeners.clear();
  server = NEW;
  const save = (input: ProgramInput | ProgramChanges): ApiReplaceResult<Program> => {
    server = savedAs(server, input);
    return { ok: true, message: '', data: server };
  };
  calls.create.mockImplementation(async (_community, input) => save(input) as { ok: true; message: string; data: Program });
  calls.update.mockImplementation(async (_community, _program, input) =>
    input.expected_version === server.version ? save(input) : { ...refusal(409, 'Changed'), current: server },
  );
  calls.publish.mockImplementation(async () => {
    server = { ...server, state: 'published' };
    return { ok: true, message: '', data: server };
  });
  calls.unpublish.mockImplementation(async () => {
    server = { ...server, state: 'draft' };
    return { ok: true, message: '', data: server };
  });
  calls.remove.mockResolvedValue({ ok: true, message: '', data: undefined });
  calls.findTargets.mockResolvedValue({ ok: true, message: '', data: { courses: [], pages: PAGES } });
});

const pageOf = (program: Program | null) => (
  <AppDataProvider>
    <main>
      <ProgramEditor community={PROGRAM_COMMUNITY} program={program} />
    </main>
    <Toaster />
  </AppDataProvider>
);
function open(program: Program | null) {
  if (program !== null) {
    server = program;
  }
  return { user: userEvent.setup(), ...render(pageOf(program)) };
}

const title = () => screen.getByRole('textbox', { name: 'Title' });
const outcome = () => screen.getByRole('textbox', { name: 'At the end:' });
const button = (name: string | RegExp) => screen.getByRole('button', { name });
const bar = () => within(screen.getByRole('group', { name: 'Save the program' }));
const status = () => bar().getByRole('status');
const rows = () => within(screen.getByRole('list', { name: 'Steps' })).getAllByRole('listitem');
const row = (name: string) => within(screen.getByRole('list', { name: 'Steps' })).getByRole('button', { name });
const rowTitles = () => rows().map((item) => item.querySelector('button[aria-expanded]')?.textContent);
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
const stepsSent = (call: ProgramInput | ProgramChanges | undefined) => call?.stages?.[0]?.steps;

describe('a first program', () => {
  it('is made with the keyboard alone, and nothing is sent before the save', async () => {
    const { user } = open(null);
    expect(title()).toHaveFocus();
    expect(status()).toHaveTextContent('Not saved yet');
    await user.keyboard('Notes that work');
    await user.tab();
    expect(outcome()).toHaveFocus();
    await user.keyboard('ten notes{Tab}{Tab}');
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

    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent('Published'));
    expect(calls.create).toHaveBeenCalledExactlyOnceWith('c1', {
      title: 'Notes that work',
      outcome: 'ten notes',
      stages: [
        {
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
    expect(calls.publish).toHaveBeenCalledExactlyOnceWith('c1', 'p1');
    // "Publish" is gone, and the page is now the page of this program
    await waitFor(() => expect(button('Save')).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
    expect(screen.getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/tests/notes-that-work');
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
    await user.click(button('Write the outcome.'));
    expect(outcome()).toHaveFocus();
    expect(outcome()).toHaveAccessibleDescription(/^Write the outcome\./);
    await user.keyboard('ten notes');
    expect(bar().queryByRole('button', { name: 'Write the outcome.' })).toBeNull();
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
    await user.type(outcome(), 'ten notes');
    await user.click(button('Save the draft'));
    await waitFor(() => expect(calls.update).toHaveBeenCalledExactlyOnceWith('c1', 'p1', { outcome: 'ten notes', expected_version: 1 }));
  });

  it('stays a draft with everything in it when the publication fails', async () => {
    const { user } = open(three());
    calls.publish.mockResolvedValueOnce(refusal(0, ''));
    await user.click(button('Publish'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved as a draft. Not published: no connection.'));
    expect(button('Publish')).toBeInTheDocument();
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
    await user.click(button('Place of: Step a'));
    await user.click(await screen.findByRole('option', { name: 'First' }));
    expect(rowTitles()).toEqual(['Step a', 'Step b', 'Step c']);
    await waitFor(() => expect(row('Step a')).toHaveFocus());
    // The first step stays under the keyboard, and does not move up
    expect(button('Move up: Step a')).toHaveAttribute('aria-disabled', 'true');
    await user.click(button('Move down: Step a'));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(stepsSent(calls.update.mock.calls[0]?.[2])?.map((step) => step.cuid)).toEqual(['b', 'a', 'c']));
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
    await user.type(own, 'Step 2: write');
    expect(panel.getByText('Write names, not numbers: the order can change.')).toBeInTheDocument();
    await user.clear(own);
    await user.type(own, 'Write');
    await user.clear(screen.getByRole('textbox', { name: 'Minutes' }));
    await user.click(screen.getByRole('checkbox', { name: 'Optional: members can leave it out' }));
    await user.type(screen.getByRole('textbox', { name: 'For whom' }), 'On a tablet');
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
    expect(rows()[1]).toHaveTextContent('The page of this step was deleted. Members do not see the step.');
    await user.click(button('Publish'));
    await user.click(bar().getByRole('button', { name: '1 step lost its page.' }));
    expect(row('Read the guide (optional)')).toHaveFocus();

    await user.click(button('Choose another page for: Read the guide'));
    const picker = within(await screen.findByRole('dialog', { name: 'Choose another page' }));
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
    await user.type(address, 'javascript:alert(1)');
    expect(screen.queryByRole('link', { name: /in a new tab/ })).toBeNull();
    await user.click(button('Save the draft'));
    await waitFor(() => expect(address).toHaveFocus());
    expect(address).toHaveAccessibleDescription(/^Write a web address/);
    expect(calls.update).not.toHaveBeenCalled();
    await user.clear(address);
    await user.type(address, 'example.com/film');
    await user.click(button('Save the draft'));
    await waitFor(() =>
      expect(stepsSent(calls.update.mock.calls[0]?.[2])?.[0]?.target).toEqual({ type: 'link', url: 'https://example.com/film' }),
    );
  });

  it('shows the page as a member sees it now, before the save', async () => {
    const { user } = open(stored([managed('a'), closed('x', { gone: true })]));
    await user.type(title(), ' for you');
    await user.click(screen.getByRole('radio', { name: 'As a member' }));
    const page = within(screen.getByRole('article', { name: 'Notes that work for you' }));
    expect(page.getAllByRole('listitem')).toHaveLength(1);
    expect(page.queryByText('Draft')).toBeNull();
    expect(await violations()).toEqual([]);
    await user.click(screen.getByRole('radio', { name: 'Edit' }));
    expect(title()).toHaveValue('Notes that work for you');
  });
});

describe('a save that is refused', () => {
  it.each([
    [refusal(0, ''), 'Not saved: no connection. Your changes are still here.'],
    [refusal(401, 'Unauthenticated.'), 'Not saved: you are signed out. Sign in again in another tab, then save here.'],
    [refusal(403, 'Forbidden'), 'Not saved: you can no longer change the programs of this community. Your changes are still here.'],
    [refusal(404, 'Not found'), 'Not saved: this program was deleted. Your changes are still here.'],
    [refusal(500, 'Server Error'), 'Not saved: Server Error'],
  ])('keeps the work: %o', async (answer, words) => {
    const { user } = open(three());
    await user.type(title(), '!');
    await user.click(button('Move down: Step a'));
    calls.update.mockResolvedValueOnce(answer);
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent(words));
    expect(title()).toHaveValue('Notes that work!');
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'Step c']);
    // The same button sends it again
    await user.click(button('Save the draft'));
    await waitFor(() => expect(status()).toHaveTextContent('Saved'));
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
    expect(status()).toHaveTextContent('Not saved: a published program needs this. Write the outcome.');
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
    await user.type(outcome(), ' and more');
    await user.click(button('Move down: Step a'));
    // One save at a time
    await user.keyboard('{Control>}s{/Control}');
    expect(calls.update).toHaveBeenCalledOnce();
    await act(async () => answer());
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
      expect(status()).toHaveTextContent('Not saved: another manager is saving this program too. Your changes are still here.'),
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
    const dialog = within(await screen.findByRole('dialog', { name: 'Another manager changed this program' }));
    expect(dialog.getByText('The outcome').closest('li')).toHaveTextContent(
      'The outcometen notesBefore: a small set of notes that you use each day',
    );
    expect(dialog.getByText('You changed the title. That is another part, so both can stay.')).toBeInTheDocument();
    expect(await violations()).toEqual([]);
    await waitFor(() => expect(dialog.getByRole('button', { name: 'Save mine too' })).toHaveFocus());
    await user.click(dialog.getByRole('button', { name: 'Save mine too' }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved, with the changes of the other manager'));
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
    const dialog = within(await screen.findByRole('dialog', { name: 'Another manager changed this program' }));
    await waitFor(() => expect(dialog.getByRole('button', { name: 'Go on editing' })).toHaveFocus());
    expect(dialog.getByText('1 step added').closest('li')).toHaveTextContent('1 step addedA step that you cannot open');
    expect(dialog.getByText('You both changed the steps')).toBeInTheDocument();
    expect(dialog.getByText(/so it does not come back/)).toHaveTextContent('A step that you cannot open');
    expect(dialog.getByRole('button', { name: 'Replace with mine' })).toHaveClass('bg-danger');

    await user.keyboard('{Enter}');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(rowTitles()).toEqual(['Step b', 'Step a', 'A step that you cannot open']);
    expect(calls.update).toHaveBeenCalledOnce();

    await user.click(button('See what changed'));
    await user.click(await screen.findByRole('button', { name: 'Replace with mine' }));
    await waitFor(() => expect(status()).toHaveTextContent('Saved. Your version replaced theirs'));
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
    const dialog = within(await screen.findByRole('dialog', { name: 'Another manager changed this program' }));
    expect(calls.publish).not.toHaveBeenCalled();
    await user.click(dialog.getByRole('button', { name: 'Show their version' }));
    expect(title()).toHaveValue('Another title');
    expect(calls.update).toHaveBeenCalledOnce();
    await user.click(button('Publish'));
    await waitFor(() => expect(calls.publish).toHaveBeenCalledOnce());
  });

  it('shows the new version after a live event, and never under the hands of a person who writes', async () => {
    const { user, rerender } = open(three());
    rerender(pageOf({ ...three(), version: 5, title: 'Another title' }));
    await waitFor(() => expect(title()).toHaveValue('Another title'));
    expect(status()).toHaveTextContent('Another manager changed this program: this is the version of now');
    await user.type(title(), '!');
    rerender(pageOf({ ...three(), version: 6, title: 'A third title' }));
    expect(title()).toHaveValue('Another title!');
  });
});

describe('the life of a program', () => {
  it('goes back to draft, and what is not saved stays', async () => {
    const { user } = open(stored([managed('a')], { state: 'published' }));
    expect(screen.getByText('Members see each change that you save.')).toBeInTheDocument();
    await user.type(title(), '!');
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name: 'Back to draft' }));
    expect(await screen.findByText('Back to draft. The members do not see it any more.')).toBeInTheDocument();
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
