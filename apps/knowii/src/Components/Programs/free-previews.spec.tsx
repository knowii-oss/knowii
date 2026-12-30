import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { FreePreviewLink, Program, ProgramCheckLine, ProgramPageAccess, ProgramStep } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { closedStepOf, programOf, PROGRAM_COMMUNITY, programStageOf, programStepOf } from '@/test-utils/programs';
import { badgesWith, badgeWith } from '@/test-utils/badges';
import { ProgramEditor } from './ProgramEditor';
import { draftOf, newStep } from './path-editor';
import { draftKey, keepDraft } from './stored-draft';
import answers from '../../../../../tests/Fixtures/free-preview-answers.json';

/*
 * The free previews in the editor of a program (#1881, free-preview.md, 9.1): what a creator sees of them, and how they change
 * them without leaving the editor. The marks themselves are in use-free-previews.spec.ts.
 */

vi.mock('@inertiajs/react', () => ({
  router: { on: () => () => undefined, replace: vi.fn(), visit: vi.fn(), reload: vi.fn() },
  Link: ({ children, preserveState: _state, ...props }: React.ComponentProps<'a'> & { preserveState?: boolean }) => (
    <a {...props}>{children}</a>
  ),
}));

const { programs, freePreviews, accessGroups } = knowiiApiClient.communities;
const update = vi.spyOn(programs, 'update');
const check = vi.spyOn(programs, 'check');
const askServer = freePreviews.change.bind(freePreviews);
const change = vi.spyOn(freePreviews, 'change');
const reload = vi.mocked(router.reload);
const list = vi.spyOn(freePreviews, 'list');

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

type Access = ProgramPageAccess['access'];
const accessOf = (access: Access, changes: Partial<ProgramPageAccess> = {}): ProgramPageAccess => ({
  access,
  space_name: 'Writing course',
  can_set_free_preview: access !== 'members',
  ...changes,
});
const stepOf = (cuid: string, access: Access, changes: Partial<ProgramStep> = {}): ProgramStep =>
  programStepOf(cuid, { own_title: null, target_title: `Step ${cuid}`, gone: false, page_access: accessOf(access), ...changes });
const program = (steps: ProgramStep[], changes: Partial<Program> = {}): Program =>
  programOf(steps, {
    state: 'draft',
    version: 4,
    published_at: null,
    door: 'groups',
    access_groups: [{ cuid: 'g1', name: 'Gold' }],
    way_in_name: null,
    way_in_url: null,
    ...changes,
  });
const EVENT_STEP: Partial<ProgramStep> = { type: 'event', target: null, page_access: { access: 'hidden' } };
const line = (code: ProgramCheckLine['code'], text: string, step: string | null = null): ProgramCheckLine => ({
  code,
  text,
  step,
  asks: false,
});
const listOf = (cuids: string[]) => ({
  ok: true as const,
  message: '',
  data: {
    items: cuids.map((cuid): FreePreviewLink => ({ cuid, slug: cuid, title: cuid, type: 'lesson' })),
    pagination: { limit: 100, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: cuids.length },
  },
});

let checkLines: ProgramCheckLine[];
beforeEach(() => {
  vi.clearAllMocks();
  window.sessionStorage.clear();
  checkLines = [];
  check.mockImplementation(async () => ({ ok: true, message: '', data: checkLines }));
  vi.spyOn(accessGroups, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
  list.mockResolvedValue(listOf([]));
  change.mockImplementation(async (_community, pages) => ({
    ok: true,
    message: '',
    data: pages.map(({ cuid, free_preview }) => ({ cuid, page_access: accessOf(free_preview ? 'free' : 'locked') })),
  }));
});

const pageOf = (shown: Program | null) => (
  <AppDataProvider>
    <main>
      <ProgramEditor account="u1" community={PROGRAM_COMMUNITY} program={shown} />
    </main>
  </AppDataProvider>
);
const open = (shown: Program | null) => ({ user: userEvent.setup(), ...render(pageOf(shown)) });

const button = (name: string | RegExp) => screen.getByRole('button', { name });
const steps = () => screen.getByRole('list', { name: 'Steps' });
const row = (name: string) => within(steps()).getByRole('button', { name });
const item = (name: string) => row(name).closest('li') as HTMLElement;
const freeSwitch = () => screen.getByRole('switch', { name: /^Free preview: / });
const bar = () => within(screen.getByRole('group', { name: 'Save the program' }));
// The box is beside the path and above it: a width shows one of them
const checkLine = async (name: RegExp) => (await screen.findAllByRole('button', { name }))[0] as HTMLElement;
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
const dialog = async () => within(await screen.findByRole('dialog', { name: 'Choose the free steps' }));

describe('a step', () => {
  it('says what a person without access can open, also when it is closed', () => {
    const { rerender } = open(program([stepOf('a', 'free'), stepOf('b', 'members'), stepOf('c', 'locked'), stepOf('d', 'hidden')]));
    expect(badgeWith('Free preview', item('Step a'))).toHaveClass('border-border-strong');
    expect(item('Step b')).toHaveTextContent('open to every member');
    for (const name of ['Step c', 'Step d']) {
      expect(item(name)).not.toHaveTextContent(/Free preview|open to every member/);
    }
    // When each step is open to every member, a label on each row says nothing
    rerender(pageOf(program([stepOf('a', 'members'), stepOf('b', 'members')])));
    expect(steps()).not.toHaveTextContent('open to every member');
    // Also beside a step that lost its target: the server says nothing of it
    const { page_access: _access, ...gone } = stepOf('c', 'locked', { gone: true, target: null });
    rerender(pageOf(program([stepOf('a', 'members'), stepOf('b', 'members'), gone], { version: 5 })));
    expect(within(steps()).getAllByRole('listitem').length).toBeGreaterThan(2);
    expect(steps()).not.toHaveTextContent('open to every member');
  });

  it('becomes free with one press, without a save, and keeps what the person writes', async () => {
    const { user } = open(program([stepOf('a', 'locked'), stepOf('b', 'locked')]));
    await user.click(row('Step a'));
    await user.type(screen.getByRole('textbox', { name: 'Title', hidden: false }), ' that last');
    expect(freeSwitch()).toHaveAccessibleDescription(
      /^Every member of Tests can open this lesson, also in its course and in other programs\. They see the name of its space: .*Writing course.*\. It works at once, also while the program is a draft\.$/,
    );
    await user.click(freeSwitch());
    expect(change).toHaveBeenCalledExactlyOnceWith('c1', [{ cuid: 'page-a', free_preview: true }]);
    await waitFor(() => expect(freeSwitch()).toBeChecked());
    expect(freeSwitch()).toHaveFocus();
    expect(screen.getByText('This lesson is free now.').closest('[role=status]')).not.toBeNull();
    expect(within(item('Step a')).getAllByText('Free preview').length).toBeGreaterThan(1);
    // On its row, and beside the switch: a name of its own would say "Free preview" two times
    expect(badgesWith('Free preview', item('Step a')).length).toBeGreaterThan(0);

    // The mark is no part of the program: "Undo" of the bar does not have it, and the save does not send it
    expect(update).not.toHaveBeenCalled();
    expect(bar().queryByRole('button', { name: /^Undo/ })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('is not changed by "Undo" of the bar, and "Save" does not send the mark', async () => {
    const { user } = open(program([stepOf('a', 'locked'), stepOf('b', 'locked')]));
    await user.click(button('Move down: Step a'));
    await user.click(row('Step a'));
    await user.click(freeSwitch());
    await waitFor(() => expect(freeSwitch()).toBeChecked());
    await user.click(bar().getByRole('button', { name: /^Undo/ }));
    expect(within(item('Step a')).getAllByText('Free preview').length).toBeGreaterThan(0);

    await user.click(button('Move down: Step a'));
    await user.click(button('Save the draft'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(1));
    expect(JSON.stringify(update.mock.calls[0])).not.toMatch(/free|access"/);
    expect(change).toHaveBeenCalledTimes(1);
  });

  it('says why the server refuses, and the limit leads to the free ones of the space', async () => {
    const full = 'A space has at most 20 free previews. Take one away first.';
    change.mockResolvedValue({ ok: false, status: 422, message: full, errors: { pages: [full] } });
    const { user } = open(program([stepOf('a', 'locked')]));
    await user.click(row('Step a'));
    await user.click(freeSwitch());
    expect(await screen.findByText(full)).toBeInTheDocument();
    expect(freeSwitch()).not.toBeChecked();
    const link = screen.getByRole('link', { name: /^See the free ones in .*Writing course.* \(opens in a new tab\)$/ });
    expect(link).toHaveAttribute('href', '/spaces.show/tests/course');
    expect(link).toHaveAttribute('target', '_blank');
  });

  it.each<[string, ProgramStep, string | null]>([
    ['a lesson of a space for every member', stepOf('a', 'members'), 'Every member can open this lesson already.'],
    ['a page of such a space', stepOf('a', 'members', { type: 'page' }), 'Every member can open this page already.'],
    [
      'a free lesson in a space that the person cannot open',
      stepOf('a', 'free', { page_access: accessOf('free', { can_set_free_preview: false }) }),
      'Every member can open this lesson. You cannot change this: the lesson is in a space that you cannot open.',
    ],
    [
      'a whole course',
      stepOf('a', 'locked', {
        type: 'course',
        target: { type: 'course', cuid: 'course', slug: 'course', lesson: null },
        page_access: { access: 'locked', space_name: 'Writing course' },
      }),
      'Free preview is for a lesson or a page. Add the lessons of this course as steps to make some of them free.',
    ],
    ['a web address', stepOf('a', 'members', { type: 'link', target: { type: 'link', url: 'https://example.com' } }), null],
    [
      'a step that the person cannot open',
      closedStepOf('a', { title: 'Step a', own_title: 'Step a', target_title: null, gone: false }),
      null,
    ],
    ['a lesson that was deleted', stepOf('a', 'locked', { gone: true, target: null }), null],
  ])('has a reason in the place of the switch: %s', async (_name, step, reason) => {
    const { user } = open(program([step]));
    await user.click(row('Step a'));
    expect(screen.queryByRole('switch', { name: /Free preview/ })).toBeNull();
    if (reason === null) {
      expect(item('Step a')).not.toHaveTextContent(/free|already/i);
    } else {
      expect(screen.getByText(reason)).toBeInTheDocument();
    }
    // The one that is free has the label a second time, over its reason
    expect(badgesWith('Free preview', item('Step a'))).toHaveLength(step.page_access?.access === 'free' ? 2 : 0);
  });

  it('stays free when it leaves the program, and the bar says it', async () => {
    const { user } = open(program([stepOf('a', 'free'), stepOf('b', 'locked')]));
    await user.click(row('Step a'));
    await user.click(button('Remove'));
    expect(bar().getByRole('status')).toHaveTextContent('Removed: Step a. The lesson stays free.');
    await user.click(row('Step b'));
    await user.click(button('Remove'));
    expect(bar().getByRole('status')).toHaveTextContent(/^Removed: Step b$/);
  });
});

it('says that the free lessons stay free before the program goes or is a draft again', async () => {
  const { user, rerender } = open(program([stepOf('a', 'free')], { state: 'published' }));
  for (const name of ['Back to draft', 'Delete the program']) {
    await user.click(button('More for this program'));
    await user.click(await screen.findByRole('menuitem', { name }));
    expect(await screen.findByRole('dialog')).toHaveAccessibleDescription(
      /The free lessons stay free\. You can change this on each of them\./,
    );
    await user.click(button('Cancel'));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  }
  rerender(pageOf(program([stepOf('a', 'locked')], { state: 'published', version: 5 })));
  await user.click(button('More for this program'));
  await user.click(await screen.findByRole('menuitem', { name: 'Delete the program' }));
  expect(await screen.findByRole('dialog')).not.toHaveAccessibleDescription(/stay free/);
});

describe('changes that the tab kept', () => {
  const page = (cuid: string, access: Access) =>
    newStep({
      type: 'page',
      cuid,
      slug: cuid,
      title: `Step ${cuid}`,
      minutes: 5,
      space: { cuid: 'course', slug: 'course', name: 'Writing course' },
      page_access: accessOf(access),
    });

  it('come back with the marks of now, not with the ones of the moment when the tab kept them', async () => {
    // At that moment `a` and `new` were closed, and `old` was free. Another person changed all three
    const before = draftOf(program([stepOf('a', 'locked')]));
    const kept = {
      ...before,
      steps: [...before.steps, { ...page('new', 'locked'), stage: 's1' }, { ...page('old', 'free'), stage: 's1' }],
    };
    keepDraft(draftKey('u1', 'c1', 'p1'), { version: 4, state: 'draft', base: before, draft: kept });
    list.mockResolvedValue(listOf(['page-a', 'new']));

    const { user } = open(program([stepOf('a', 'free')]));
    await user.click(button('Take them back'));
    await waitFor(() => expect(within(item('Step new')).getByText('Free preview')).toBeInTheDocument());
    expect(within(item('Step a')).getByText('Free preview')).toBeInTheDocument();
    expect(item('Step old')).not.toHaveTextContent('Free preview');
    expect(list).toHaveBeenCalledExactlyOnceWith('c1', 100, 0);
    // The switch of a step that is not saved works
    await user.click(row('Step old'));
    await user.click(freeSwitch());
    expect(change).toHaveBeenCalledExactlyOnceWith('c1', [{ cuid: 'old', free_preview: true }]);
    await waitFor(() => expect(freeSwitch()).toBeChecked());
  });

  it('are not changes when only a mark is another one', () => {
    const before = draftOf(program([stepOf('a', 'locked')]));
    keepDraft(draftKey('u1', 'c1', 'p1'), { version: 4, state: 'draft', base: before, draft: before });
    open(program([stepOf('a', 'free')]));
    expect(screen.queryByRole('button', { name: 'Take them back' })).toBeNull();
    expect(bar().queryByRole('button', { name: /^Undo/ })).toBeNull();
  });
});

describe('several at once', () => {
  it('makes the first three steps free from the line above the path, with one way back', async () => {
    const { user } = open(program(['a', 'b', 'c', 'd'].map((cuid) => stepOf(cuid, 'locked'))));
    await user.click(button('Make the first 3 steps free'));
    const window = await dialog();
    expect(window.getAllByRole('checkbox').map((box) => (box as HTMLInputElement).checked)).toEqual([true, true, true, false]);
    expect(await violations()).toEqual([]);
    await user.click(window.getByRole('button', { name: 'Make 3 steps free' }));
    expect(change).toHaveBeenCalledExactlyOnceWith(
      'c1',
      ['a', 'b', 'c'].map((cuid) => ({ cuid: `page-${cuid}`, free_preview: true })),
    );
    await waitFor(() => expect(screen.getByText('3 of 4 steps are a free preview.')).toHaveFocus());
    expect(screen.getByText('3 steps are free now.').closest('[role=status]')).not.toBeNull();

    await user.click(button('Undo the change of the free steps'));
    expect(await screen.findByText('3 steps are not free any more.')).toBeInTheDocument();
    expect(steps()).not.toHaveTextContent('Free preview');
    expect(update).not.toHaveBeenCalled();
  });

  it('adds and takes away in one request, with a reason on each step that cannot be free', async () => {
    const { user } = open(
      program([
        stepOf('a', 'free'),
        stepOf('b', 'locked'),
        stepOf('c', 'members'),
        closedStepOf('d', { title: 'Step d', own_title: 'Step d', gone: false }),
        stepOf('e', 'free', { page_access: accessOf('free', { can_set_free_preview: false }) }),
        stepOf('f', 'hidden', { type: 'event', target: null, page_access: { access: 'hidden' } }),
      ]),
    );
    expect(screen.getByText('2 of 6 steps are a free preview, and 1 more is open to every member.')).toBeInTheDocument();
    await user.click(button('Change the free steps'));
    const window = await dialog();
    expect(window.getAllByRole('checkbox')).toHaveLength(2);
    for (const reason of [
      'Open to every member already',
      'You cannot open this step',
      'In a space that you cannot open',
      'An event cannot be free',
    ]) {
      expect(window.getByText(reason)).toBeInTheDocument();
    }
    expect(window.getByRole('button', { name: 'Done' })).toBeInTheDocument();
    await user.click(window.getByRole('checkbox', { name: /Step a/ }));
    expect(window.getByRole('button', { name: 'Take 1 free preview away' })).toBeInTheDocument();
    await user.click(window.getByRole('checkbox', { name: /Step b/ }));
    await user.click(window.getByRole('button', { name: 'Make 1 free, take 1 away' }));
    expect(change).toHaveBeenCalledExactlyOnceWith('c1', [
      { cuid: 'page-a', free_preview: false },
      { cuid: 'page-b', free_preview: true },
    ]);
  });

  it('keeps the choice in the window when the server refuses it', async () => {
    const full = 'Writing course can have 20 free previews, and this makes 22. Choose 2 fewer.';
    change.mockResolvedValue({ ok: false, status: 422, message: full, errors: { pages: [full] } });
    const { user } = open(program(['a', 'b', 'c', 'd'].map((cuid) => stepOf(cuid, 'locked'))));
    await user.click(button('Make the first 3 steps free'));
    const window = await dialog();
    await user.click(window.getByRole('button', { name: 'Make 3 steps free' }));
    expect(await window.findByText(full)).toBeInTheDocument();
    expect(window.getAllByRole('checkbox', { checked: true })).toHaveLength(3);
    await user.click(window.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(steps()).not.toHaveTextContent('Free preview');
  });

  describe('when the server does not take one of the steps', () => {
    const open4 = async (changesOf: (shown: ProgramStep[]) => ProgramStep[] = (shown) => shown, second: Partial<ProgramStep> = {}) => {
      const before = [stepOf('a', 'locked'), stepOf('b', 'locked', second), stepOf('c', 'free'), stepOf('d', 'locked')];
      const page = open(program(before));
      // The page of the server after the refusal
      reload.mockImplementation((options) => {
        page.rerender(pageOf(program(changesOf(before))));
        options?.onFinish?.({} as never);
      });
      // WARNING: aligned with SetFreePreviewsTest.php, which compares this answer with the one of the server
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify(answers['a lesson that is deleted']), { status: 422 })));
      change.mockImplementationOnce(askServer);
      await page.user.click(button('Change the free steps'));
      const window = await dialog();
      const box = (name: RegExp) => window.getByRole('checkbox', { name });
      await page.user.click(box(/Step a/));
      await page.user.click(box(/Step b/));
      await page.user.click(box(/Step c/));
      await page.user.click(window.getByRole('button', { name: 'Make 2 free, take 1 away' }));
      return { ...page, window, box, alert: await window.findByRole('alert') };
    };
    const without = (cuid: string, step: ProgramStep) => (shown: ProgramStep[]) => shown.map((one) => (one.cuid === cuid ? step : one));
    afterEach(() => {
      vi.unstubAllGlobals();
      reload.mockReset();
    });

    it('names an optional step without a number', async () => {
      const gone = stepOf('b', 'locked', { type: 'page', target: null, target_title: null, gone: true, can_open: false, required: false });
      const { alert } = await open4(without('b', gone), { required: false });
      expect(alert).toHaveTextContent(/^The optional step .*Step b[^,]* was deleted, so nothing changed\. Try again without it\.$/);
    });

    it.each<[string, ProgramStep, RegExp, string]>([
      [
        'deleted',
        stepOf('b', 'locked', { type: 'page', target: null, target_title: null, gone: true, can_open: false }),
        /^Step 2, .*Step b.*, was deleted, so nothing changed\. Try again without it\.$/,
        'It was deleted',
      ],
      [
        'closed for this person',
        closedStepOf('b', { gone: false, target_title: null }),
        /^Step 2, .*Step b.*, is closed for you now, so nothing changed\. Try again without it\.$/,
        'You cannot open this step',
      ],
    ])('names the step, marks its row and keeps the other choices: %s', async (_name, now, words, reason) => {
      const { user, window, box, alert } = await open4(without('b', now));
      expect(alert).toHaveTextContent(words);
      const refused = window.getByText(reason).closest('li') as HTMLElement;
      expect(refused).toHaveTextContent(/2\. Step b/);
      expect(refused).toHaveClass('border-l-danger-text');
      expect(within(refused).queryByRole('checkbox')).toBeNull();
      expect([box(/1\. Step a/), box(/3\. Step c/), box(/4\. Step d/)].map((one) => (one as HTMLInputElement).checked)).toEqual([
        true,
        false,
        false,
      ]);
      expect(await violations()).toEqual([]);

      await user.click(window.getByRole('button', { name: 'Make 1 free, take 1 away' }));
      expect(change).toHaveBeenLastCalledWith('c1', [
        { cuid: 'page-a', free_preview: true },
        { cuid: 'page-c', free_preview: false },
      ]);
    });

    it('describes the checkbox of the step with the reason when the step is still there', async () => {
      const { user, window, box, alert } = await open4();
      expect(alert).toHaveTextContent(
        /^Step 2, .*Step b.*: You cannot open this page any more\. Nothing changed\. Take this step out of your choice, then try again\.$/,
      );
      expect(box(/Step b/)).toBeChecked();
      expect(box(/Step b/)).toBeInvalid();
      expect(box(/Step b/)).toHaveAccessibleDescription(/^Step 2, /);
      expect(box(/Step a/)).toBeValid();
      await user.click(box(/Step b/));
      expect(window.getByRole('button', { name: 'Make 1 free, take 1 away' })).toBeInTheDocument();
    });

    it('takes the mark away with the next press, and does not name the step for another reason', async () => {
      const { user, window, box } = await open4();
      expect(box(/Step b/)).toBeInvalid();
      let answer: () => void = () => undefined;
      change.mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            answer = () => resolve({ ok: false, status: 0, message: '', errors: {} });
          }),
      );
      await user.click(window.getByRole('button', { name: 'Make 2 free, take 1 away' }));
      expect(box(/Step b/)).toBeValid();
      expect(window.queryByRole('alert')).toBeNull();

      await act(async () => answer());
      expect(await window.findByRole('alert')).toHaveTextContent(/no connection/i);
      expect(window.getByRole('alert')).not.toHaveTextContent('Step b');
      expect(box(/Step b/)).toBeValid();
    });

    it('does not say "Try again" when no other step is chosen', async () => {
      const gone = stepOf('b', 'locked', { type: 'page', target: null, target_title: null, gone: true, can_open: false });
      const { user, window, box, alert } = await open4(without('b', gone));
      await user.click(box(/Step a/));
      await user.click(box(/Step c/));
      expect(alert).toHaveTextContent(/was deleted, so nothing changed\.$/);
      expect(window.getByRole('button', { name: 'Done' })).toBeInTheDocument();
    });
  });

  it('follows what another person does with a step that this person did not touch', async () => {
    const { user, rerender } = open(program([...['a', 'b', 'c', 'd'].map((cuid) => stepOf(cuid, 'locked')), stepOf('e', 'free')]));
    await user.click(button('Change the free steps'));
    const window = await dialog();
    const checked = () => window.getAllByRole('checkbox').map((box) => (box as HTMLInputElement).checked);
    await user.click(window.getByRole('checkbox', { name: /Step a/ }));
    await user.click(window.getByRole('checkbox', { name: /Step b/ }));
    // Back to what it was: not touched
    await user.click(window.getByRole('checkbox', { name: /Step c/ }));
    await user.click(window.getByRole('checkbox', { name: /Step c/ }));
    expect(checked()).toEqual([true, true, false, false, true]);

    rerender(
      pageOf(program([stepOf('a', 'free'), stepOf('b', 'locked'), stepOf('c', 'free'), stepOf('d', 'free'), stepOf('e', 'locked')])),
    );
    expect(checked()).toEqual([true, true, true, true, false]);
    rerender(
      pageOf(program([stepOf('a', 'free'), stepOf('b', 'locked'), stepOf('c', 'free'), stepOf('d', 'locked'), stepOf('e', 'free')])),
    );
    expect(checked()).toEqual([true, true, true, false, true]);
    // Only what is still another one than now
    await user.click(window.getByRole('button', { name: 'Make 1 step free' }));
    expect(change).toHaveBeenCalledExactlyOnceWith('c1', [{ cuid: 'page-b', free_preview: true }]);
  });

  it('says what a new change did after an "Undo" that did not work', async () => {
    const { user } = open(program(['a', 'b', 'c', 'd'].map((cuid) => stepOf(cuid, 'locked'))));
    await user.click(button('Make the first 3 steps free'));
    await user.click((await dialog()).getByRole('button', { name: 'Make 3 steps free' }));
    await screen.findByText('3 steps are free now.');
    let answer: () => void = () => undefined;
    change.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          answer = () => resolve({ ok: false, status: 0, message: '', errors: {} });
        }),
    );
    await user.dblClick(button('Undo the change of the free steps'));
    // The second press does nothing
    expect(screen.getByText('3 steps are free now.')).toBeInTheDocument();
    await act(async () => answer());
    expect(await screen.findByText('The free preview did not change: no connection. Try again.')).toBeInTheDocument();

    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await user.click(button('Change the free steps'));
    const window = await dialog();
    await user.click(window.getByRole('checkbox', { name: /Step d/ }));
    await user.click(window.getByRole('button', { name: 'Make 1 step free' }));
    expect(await screen.findByText('1 step is free now.')).toBeInTheDocument();
    expect(screen.queryByText(/did not change/)).toBeNull();
  });

  it('has the window by stage, with the words of each step, and it does not close while it saves', async () => {
    const stages = [
      programStageOf('s1', [stepOf('a', 'locked'), stepOf('gone', 'locked', { gone: true, target: null })], { title: 'Collect' }),
      programStageOf('s2', [stepOf('b', 'locked', { required: false })], { title: 'Write' }),
    ];
    const { user } = open(program([], { stages }));
    await user.click(button('Choose the free steps'));
    const window = await dialog();
    expect(window.getByRole('heading', { name: 'Stage 1: Collect' })).toBeInTheDocument();
    expect(within(window.getByRole('list', { name: 'Stage 1: Collect' })).getAllByRole('listitem')).toHaveLength(1);
    expect(within(window.getByRole('list', { name: 'Stage 1: Collect' })).getByRole('listitem')).toHaveTextContent(
      /1\. Step a.*Lesson, 10 min, in .*Writing course/,
    );
    expect(within(window.getByRole('list', { name: 'Stage 2: Write' })).getByRole('listitem')).toHaveTextContent(/^Step b.*\. Optional$/);

    let answer: () => void = () => undefined;
    change.mockImplementationOnce(
      (_community, pages) =>
        new Promise((resolve) => {
          answer = () => resolve({ ok: true, message: '', data: pages.map(({ cuid }) => ({ cuid, page_access: accessOf('free') })) });
        }),
    );
    await user.click(window.getByRole('checkbox', { name: /Step a/ }));
    await user.click(window.getByRole('button', { name: 'Make 1 step free' }));
    await user.keyboard('{Escape}');
    const isGone = waitFor(() => expect(screen.queryByRole('dialog')).toBeNull(), { timeout: 300 });
    await expect(isGone).rejects.toThrow();
    await act(async () => answer());
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('keeps the choice and the words of the button while it saves, also when the program loads again', async () => {
    const { user, rerender } = open(program(['a', 'b'].map((cuid) => stepOf(cuid, 'locked'))));
    await user.click(button('Choose the free steps'));
    const window = await dialog();
    change.mockImplementationOnce(() => new Promise(() => undefined));
    await user.click(window.getByRole('checkbox', { name: /Step a/ }));
    await user.click(window.getByRole('button', { name: 'Make 1 step free' }));

    await user.click(window.getByRole('checkbox', { name: /Step b/ }));
    rerender(pageOf(program([stepOf('a', 'free'), stepOf('b', 'locked')])));
    expect(window.getByRole('checkbox', { name: /Step b/ })).not.toBeChecked();
    expect(window.getByRole('button', { name: /Make 1 step free/ })).toBeInTheDocument();
  });

  it('offers the choice, and not the first three, when none of the first three can be free', () => {
    open(program([...['a', 'b', 'c'].map((cuid) => stepOf(cuid, 'hidden', EVENT_STEP)), stepOf('d', 'locked')]));
    expect(button('Choose the free steps')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Make the first 3 steps free' })).toBeNull();
  });

  it('takes the way back away after a change of one step, and the words of a step after a change of several', async () => {
    const { user } = open(program(['a', 'b', 'c', 'd'].map((cuid) => stepOf(cuid, 'locked'))));
    await user.click(button('Make the first 3 steps free'));
    await user.click((await dialog()).getByRole('button', { name: 'Make 3 steps free' }));
    await waitFor(() => expect(button('Undo the change of the free steps')).toBeInTheDocument());
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await user.click(row('Step a'));
    await user.click(freeSwitch());
    expect(await screen.findByText('This lesson is not free any more.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Undo the change of the free steps' })).toBeNull();

    await user.click(button('Change the free steps'));
    const window = await dialog();
    await user.click(window.getByRole('checkbox', { name: /Step a/ }));
    await user.click(window.getByRole('button', { name: 'Make 1 step free' }));
    await screen.findByText('1 step is free now.');
    expect(screen.queryByText('This lesson is not free any more.')).toBeNull();
  });

  it('offers the choice of a short path, and nothing when no step can be free', () => {
    const { rerender } = open(program([stepOf('a', 'locked')]));
    expect(button('Choose the free steps')).toBeInTheDocument();
    rerender(pageOf(program([stepOf('a', 'members')])));
    expect(screen.queryByRole('button', { name: /free steps/ })).toBeNull();
  });
});

describe('the lines of the check', () => {
  it('lead to the first steps and to the switch, and the check follows each mark', async () => {
    checkLines = [line('nothing_to_try', 'A person without access cannot try any lesson of this program.')];
    const { user, rerender } = open(program(['a', 'b', 'c', 'd'].map((cuid) => stepOf(cuid, 'locked'))));
    await user.click(await checkLine(/cannot try any lesson of this program\.\s*Make the first 3 steps free/));
    const window = await dialog();
    expect(window.getAllByRole('checkbox', { checked: true })).toHaveLength(3);
    await user.click(window.getByRole('checkbox', { name: /Step a/ }));
    checkLines = [line('closed_start', 'Step 1 is closed for a person without access, and step 2 is free.', 'a')];
    await user.click(window.getByRole('button', { name: 'Make 2 steps free' }));
    await waitFor(() => expect(check).toHaveBeenCalledTimes(2));

    // The window gives the focus back first
    await waitFor(() => expect(screen.getByText('2 of 4 steps are a free preview.')).toHaveFocus());
    await user.click(await checkLine(/^Step 1 is closed.*Go to the switch of step 1/));
    await waitFor(() => expect(freeSwitch()).toHaveFocus());
    expect(freeSwitch()).toHaveAccessibleName('Free preview: Step a');
    checkLines = [];
    await user.keyboard(' ');
    await waitFor(() => expect(check).toHaveBeenCalledTimes(3));
    await waitFor(() => expect(screen.queryByRole('button', { name: /^Step 1 is closed/ })).toBeNull());

    // Another person takes one away: the version is the same, and the check is an old one
    rerender(pageOf(program([stepOf('a', 'free'), stepOf('b', 'free'), stepOf('c', 'locked'), stepOf('d', 'locked')])));
    await waitFor(() => expect(check).toHaveBeenCalledTimes(4));
    await act(async () => undefined);
    expect(check).toHaveBeenCalledTimes(4);
  });
});

describe('"Without access"', () => {
  it('shows the page with the words and the marks of now, before a save', async () => {
    const { user } = open(program([stepOf('a', 'locked'), stepOf('b', 'locked')]));
    await user.click(row('Step a'));
    await user.click(freeSwitch());
    await waitFor(() => expect(freeSwitch()).toBeChecked());
    await user.type(screen.getByRole('textbox', { name: /^Title in this program/ }), 'My words');
    await user.click(screen.getByRole('radio', { name: 'Without access' }));

    const page = within(screen.getByRole('article', { name: /Notes that work/ }));
    expect(screen.getByText(/^This is the page for a member who is in no access group\./)).toBeInTheDocument();
    expect(page.getByText('You can already open 1 of the 2 steps.')).toBeInTheDocument();
    expect(page.getByRole('link', { name: 'Try the first lesson' })).toBeInTheDocument();
    const [first, second] = within(page.getByRole('list', { name: 'Steps' })).getAllByRole('listitem');
    expect(first).toHaveTextContent(/My words.*Free preview/);
    expect(second).toHaveTextContent(/^Lesson, not open for you yet.*Writing course/);
    expect(update).not.toHaveBeenCalled();
  });
});

it('asks for the marks of now when the program goes back to draft with changes that are not saved', async () => {
  const published = program([stepOf('a', 'locked'), stepOf('b', 'locked')], { state: 'published' });
  vi.spyOn(programs, 'unpublish').mockResolvedValue({ ok: true, message: '', data: { ...published, state: 'draft', version: 5 } });
  const { user, rerender } = open(published);
  await user.click(button('Move down: Step a'));
  // Another person makes the lesson free. The version is the same, so the page keeps the program that the person changes
  rerender(pageOf(program([stepOf('a', 'free'), stepOf('b', 'locked')], { state: 'published' })));
  expect(within(item('Step a')).getByText('Free preview')).toBeInTheDocument();
  await user.click(button('More for this program'));
  await user.click(await screen.findByRole('menuitem', { name: 'Back to draft' }));
  await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Back to draft' }));
  await waitFor(() => expect(vi.mocked(router.replace)).toHaveBeenCalled());
  expect(vi.mocked(router.reload)).toHaveBeenCalledWith(expect.objectContaining({ only: ['program'] }));
  // A refused answer leaves the page with what the person writes
  const reload = vi
    .mocked(router.reload)
    .mock.calls.map(([options]) => options)
    .find((options) => options?.only?.[0] === 'program');
  expect([reload?.onHttpException?.({} as never), reload?.onNetworkError?.(new Error('Lost'))]).toEqual([false, false]);
});
