import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ApiResult, Program, ProgramStage, ProgramStep } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { currentItemClasses, Toaster } from '@/Components/ui';
import { followedOf, programOf, PROGRAM_COMMUNITY, programStageOf, programStepOf, stagedOf } from '@/test-utils/programs';
import ProgramPage from './Show';

/*
 * The page of a program with several stages (#1865, design 6.2)
 */
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), on: vi.fn() },
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
Element.prototype.scrollIntoView = () => undefined;

let previousRoute: unknown;
beforeAll(() => {
  previousRoute = (globalThis as { route?: unknown }).route;
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`,
    writable: true,
  });
});
afterAll(() => {
  Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
});

const { programs } = knowiiApiClient.communities;
const good = (data: Program): ApiResult<Program> => ({ ok: true, message: 'Done', data });
const refusal = (status: number) => ({ ok: false as const, status, message: 'The text of the server', errors: {} });

/** What the small server holds: the steps that are done, and the stages whose result the person has */
let held: { done: string[]; results: string[] };
const step = (cuid: string, title: string, changes: Partial<ProgramStep> = {}) => programStepOf(cuid, { title, ...changes });
const stage = (cuid: string, title: string, result: string | null, steps: ProgramStep[], changes: Partial<ProgramStage> = {}) =>
  programStageOf(
    cuid,
    steps.map((one) => ({ ...one, done: held.done.includes(one.cuid) })),
    { title, result, has_result: held.results.includes(cuid), ...changes },
  );
const stages = () => [
  stage('s1', 'Collect', 'ten notes', [step('a', 'Write one note'), step('b', 'Write nine more')]),
  stage('s2', 'Connect', 'ten links', [step('c', 'Link two notes'), step('o', 'On a tablet', { required: false })], {
    text: 'Take your notes.',
  }),
  stage('s3', 'Share', null, [step('d', 'Show it')]),
];
const DAY = new Date(new Date().getFullYear(), 2, 3, 12);
const now = (): Program => {
  const program = followedOf(stagedOf(stages()));
  return program.progress?.done === program.counts.steps
    ? { ...program, progress: { ...(program.progress as NonNullable<Program['progress']>), completed_at: DAY } }
    : program;
};
const read = () => stagedOf(stages(), { can_start: true });

const pageOf = (program: Program) => (
  <AppDataProvider>
    <ProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} />
    <Toaster />
  </AppDataProvider>
);
const show = (program: Program = now()) => render(pageOf(program));
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
const fold = (name: string) => screen.getByRole('button', { name: new RegExp(`^Stage \\d: ${name}`) });
const row = (name: string) => within(fold(name).closest('li') as HTMLElement);
const isOpen = (name: string) => fold(name).getAttribute('aria-expanded') === 'true';
const mark = vi.spyOn(programs, 'markStep');
const markResult = vi.spyOn(programs, 'markResult');
const unmarkResult = vi.spyOn(programs, 'unmarkResult');

beforeEach(() => {
  vi.clearAllMocks();
  held = { done: [], results: [] };
  mark.mockImplementation(async (_community, _program, cuid) => {
    held.done = [...held.done, cuid];
    return good(now());
  });
  markResult.mockImplementation(async (_community, _program, cuid) => {
    held.results = [...held.results, cuid];
    return good(now());
  });
  unmarkResult.mockImplementation(async (_community, _program, cuid) => {
    held.results = held.results.filter((one) => one !== cuid);
    return good(now());
  });
});

describe('the path in stages, before a start', () => {
  it('is open as a whole, and each stage says what they will have at its end', async () => {
    show(read());
    expect(screen.getByText('3 stages, 4 steps, about 40 min')).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 3 }).map((title) => title.textContent)).toEqual([
      'Stage 1: Collect',
      'Stage 2: Connect',
      'Stage 3: Share',
    ]);
    expect(['Collect', 'Connect', 'Share'].map(isOpen)).toEqual([true, true, true]);
    expect(row('Collect').getByText('ten notes').closest('p')).toHaveTextContent('You will have: ten notes');
    expect(row('Collect').getByText('2 steps, about 20 min')).toBeInTheDocument();
    expect(row('Connect').getByText('Take your notes.')).toBeInTheDocument();
    // Without a result, the stage promises nothing
    expect(row('Share').queryByText('You will have:')).toBeNull();
    expect(document.querySelector('li[aria-current]')).toBeNull();
    // The numbers go on from one stage to the next
    expect(row('Connect').getByText('Link two notes').closest('li')).toHaveTextContent(/^3Link two notes/);
    expect(row('Connect').getByRole('list', { name: /Connect/ })).toBeInTheDocument();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /I know this already/ })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('has no stage at all when there is one only', () => {
    held.results = ['s1'];
    show(followedOf(programOf([step('a', 'Write one note'), step('b', 'Link two notes')])));
    expect(screen.queryByText(/Stage/)).toBeNull();
    expect(screen.queryByText('Ten notes')).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.getByText('2 steps, about 20 min')).toBeInTheDocument();
  });
});

describe('the path in stages, after a start', () => {
  it('opens the stage to work on, and shows the others as one line with what they give', async () => {
    held.done = ['a'];
    show();
    expect(['Collect', 'Connect', 'Share'].map(isOpen)).toEqual([true, false, false]);
    expect(row('Collect').getByText('1 of 2 done')).toBeInTheDocument();
    expect(row('Connect').getByText('1 step, about 10 min')).toBeInTheDocument();
    expect(row('Connect').getByText('ten links')).toBeInTheDocument();
    // The stage to work on has the sign of a current item, not only a stronger line: on its next step while it is open, and on its
    // title when it is folded (#1602)
    const current = (name: string) => fold(name).closest('li');
    const title = (name: string) => fold(name).closest('.relative');
    // One of them has it, never the stage and its step together: a screen reader says it one time
    expect(document.querySelectorAll('[aria-current="step"]')).toHaveLength(1);
    expect(current('Collect')).not.toHaveAttribute('aria-current');
    expect(title('Collect')).not.toHaveClass('before:border-l-4');
    expect(
      row('Collect')
        .getByRole('link', { name: /Write nine more/ })
        .closest('li'),
    ).toHaveClass(...currentItemClasses.split(' '));
    await userEvent.click(fold('Collect'));
    expect(current('Collect')).toHaveAttribute('aria-current', 'step');
    expect(title('Collect')).toHaveClass(...currentItemClasses.split(' '));
    await userEvent.click(fold('Collect'));
    expect(current('Connect')).not.toHaveAttribute('aria-current');
    expect(title('Connect')).not.toHaveClass('before:border-l-4');
    expect(screen.queryByText('Link two notes')).toBeNull();
    await userEvent.click(fold('Connect'));
    expect(row('Connect').getByRole('link', { name: 'Link two notes' })).toBeInTheDocument();
    await userEvent.click(fold('Connect'));
    expect(screen.queryByText('Link two notes')).toBeNull();
  });

  it('opens the next stage after the last step of one, and closes nothing under the hands of the person', async () => {
    held.done = ['a'];
    show();
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done: Write nine more' }));
    await waitFor(() => expect(isOpen('Connect')).toBe(true));
    expect(isOpen('Collect')).toBe(true);
    expect(fold('Collect')).toHaveAccessibleName(/\(done\)$/);
    expect(row('Collect').getByText('ten notes').closest('p')).toHaveTextContent('The result: ten notes');
    expect(screen.getByRole('button', { name: 'Undo: Write nine more' })).toHaveFocus();
  });

  it('says "I know this already" for one stage, and names it', async () => {
    held.done = ['c'];
    show();
    expect(screen.getAllByRole('button', { name: /^I know this already/ })).toHaveLength(1);
    await userEvent.click(screen.getByRole('button', { name: /^I know this already ?: Collect$/ }));
    expect(await screen.findByRole('dialog', { name: 'Mark 2 steps of this stage as done?' })).toBeInTheDocument();
  });

  it('asks a person who did nothing to press a number, once', () => {
    show();
    expect(screen.getAllByText('Did a step? Press its number.')).toHaveLength(1);
  });
});

describe('"I have the result"', () => {
  const box = (name = 'I have the result: ten notes. Only you see this.') => screen.getByRole('checkbox', { name });

  it('is there in the open stage, and in one that ended without it, and nothing waits for it', async () => {
    held.done = ['a', 'b'];
    show();
    // The first stage is folded, and its question is not
    expect(isOpen('Collect')).toBe(false);
    expect(box()).not.toBeChecked();
    expect(box('I have the result: ten links. Only you see this.')).toBeInTheDocument();
    // The way on is the next step, with or without the result
    expect(screen.getByRole('link', { name: /^Continue/ })).toBeInTheDocument();
    expect(await violations()).toEqual([]);

    await userEvent.click(box());
    expect(markResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's1');
    await waitFor(() =>
      expect(row('Collect').getByText('ten notes', { selector: 'span[dir]' }).closest('p')).toHaveTextContent('You now have: ten notes'),
    );
    expect(box()).toBeChecked();
    // It stays while the person is here: they can take their word back
    await userEvent.click(box());
    expect(unmarkResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's1');
    await waitFor(() => expect(box()).not.toBeChecked());
  });

  it('is not asked in an open stage without a result', async () => {
    held = { done: [], results: [] };
    show();
    const before = screen.getAllByRole('checkbox').length;
    await userEvent.click(fold('Share'));
    expect(isOpen('Share')).toBe(true);
    expect(screen.getAllByRole('checkbox')).toHaveLength(before);
  });

  it('is not asked in a folded stage that the person did not do, nor again for one that they have', () => {
    held = { done: ['a', 'b'], results: ['s1'] };
    show();
    expect(screen.getAllByRole('checkbox')).toHaveLength(1);
    expect(box('I have the result: ten links. Only you see this.')).toBeInTheDocument();
  });

  it('answers at once, and goes back when it did not work', async () => {
    held.done = ['a', 'b'];
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    markResult.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
    show();
    await userEvent.click(box());
    expect(box()).toBeChecked();
    await act(async () => answer(refusal(401)));
    await waitFor(() => expect(box()).not.toBeChecked());
    expect(await screen.findByText(/^The result is not marked/)).toBeInTheDocument();
    expect(box()).toHaveFocus();
  });

  it('says for the undo that the result is still marked', async () => {
    held = { done: ['a'], results: ['s1'] };
    unmarkResult.mockResolvedValueOnce(refusal(401));
    show();
    await userEvent.click(box());
    expect(await screen.findByText(/^The result is still marked/)).toBeInTheDocument();
    await waitFor(() => expect(box()).toBeChecked());
  });

  it('says that the stage is gone, and reads the program again', async () => {
    held.done = ['a', 'b'];
    markResult.mockResolvedValueOnce(refusal(404));
    show();
    await userEvent.click(box());
    expect(await screen.findByText('This stage is not in the program any more.')).toBeInTheDocument();
    await waitFor(() => expect(router.reload).toHaveBeenCalled());
  });

  describe('pressed again before the answer', () => {
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    const press = async (times: number) => {
      held.done = ['a', 'b'];
      markResult.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
      const page = show();
      for (let time = 0; time < times; time++) {
        await userEvent.click(box());
      }
      return page;
    };
    const marked = () => {
      held.results = ['s1'];
      return good(now());
    };

    it('keeps the last wish, and sends it after the answer', async () => {
      await press(2);
      expect(box()).not.toBeChecked();
      expect(unmarkResult).not.toHaveBeenCalled();
      await act(async () => answer(marked()));
      expect(unmarkResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's1');
      expect(markResult).toHaveBeenCalledOnce();
      expect(box()).not.toBeChecked();
      expect(held.results).toEqual([]);
      // The next press is a new one
      await userEvent.click(box());
      expect(markResult).toHaveBeenCalledTimes(2);
      await waitFor(() => expect(held.results).toEqual(['s1']));
      expect(box()).toBeChecked();
    });

    it('sends nothing more when the last wish is the one on its way', async () => {
      await press(3);
      expect(box()).toBeChecked();
      await act(async () => answer(marked()));
      expect(markResult).toHaveBeenCalledOnce();
      expect(unmarkResult).not.toHaveBeenCalled();
      expect(box()).toBeChecked();
    });

    it('sends the last of four wishes, one time', async () => {
      await press(4);
      expect(box()).not.toBeChecked();
      await act(async () => answer(marked()));
      expect(markResult).toHaveBeenCalledOnce();
      expect(unmarkResult).toHaveBeenCalledOnce();
      expect(box()).not.toBeChecked();
    });

    it('says one time what the server holds when both answers are a refusal: nothing is marked', async () => {
      await press(2);
      unmarkResult.mockResolvedValueOnce(refusal(401));
      await act(async () => answer(refusal(401)));
      expect(await screen.findByText(/^The result is not marked/)).toBeInTheDocument();
      expect(screen.queryByText(/^The result is still marked/)).toBeNull();
      expect(box()).not.toBeChecked();
    });

    it('goes back to the answer in the middle when the last wish is refused', async () => {
      await press(2);
      unmarkResult.mockResolvedValueOnce(refusal(401));
      await act(async () => answer(marked()));
      expect(await screen.findByText(/^The result is still marked/)).toBeInTheDocument();
      expect(box()).toBeChecked();
    });

    it('sends the last wish also when the person went to another page', async () => {
      const { unmount } = await press(2);
      unmount();
      await act(async () => answer(marked()));
      expect(unmarkResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's1');
    });
  });

  it('says that the person left the program in another tab', async () => {
    held.done = ['a', 'b'];
    markResult.mockResolvedValueOnce(refusal(422));
    vi.spyOn(programs, 'get').mockResolvedValueOnce(good(read()));
    show();
    await userEvent.click(box());
    expect(await screen.findByText('You left this program.')).toBeInTheDocument();
    expect(screen.queryByText(/^The result is not marked/)).toBeNull();
  });

  it('is not asked in a folded stage in which no step counts: it is not done', () => {
    held.done = ['a'];
    const [first, second] = stages() as [ProgramStage, ProgramStage];
    show(followedOf(stagedOf([first, { ...second, steps: second.steps.slice(1), counts: { steps: 0, minutes: null, done: 0 } }])));
    expect(isOpen('Connect')).toBe(false);
    expect(fold('Connect')).not.toHaveAccessibleName(/\(done\)$/);
    expect(row('Connect').queryByRole('checkbox')).toBeNull();
  });

  it('has the title, the result and the text of a stage in the direction of their own words', () => {
    show();
    expect(row('Collect').getByText('Collect')).toHaveAttribute('dir', 'auto');
    expect(row('Collect').getByText('ten notes', { selector: 'p > span' })).toHaveAttribute('dir', 'auto');
  });

  it('is not asked for a stage that only the managers see: all its steps lost what they point at', () => {
    const [first, second] = stages() as [ProgramStage, ProgramStage];
    const lost = {
      ...second,
      steps: second.steps.slice(0, 1).map((one) => ({ ...one, gone: true })),
      counts: { steps: 0, minutes: null, done: 0 },
    };
    show(followedOf(stagedOf([lost, first])));
    fireEvent.click(fold('Connect').getAttribute('aria-expanded') === 'true' ? fold('Collect') : fold('Connect'));
    expect(isOpen('Connect')).toBe(true);
    expect(row('Connect').queryByRole('checkbox')).toBeNull();
  });
});

describe('the end of a program with stages', () => {
  it('has the results in one list at the top, with the ones that the person has', async () => {
    held = { done: ['a', 'b', 'c', 'd'], results: ['s1'] };
    show();
    // One box is empty: the person does not have everything yet
    const list = within(screen.getByRole('group', { name: 'What do you have now?' }));
    // The stage without a result is not in it
    expect(list.getAllByRole('checkbox').map((one) => [one.closest('label')?.textContent, (one as HTMLInputElement).checked])).toEqual([
      ['ten notes', true],
      ['ten links', false],
    ]);
    expect(list.getByText('Only you see this.')).toBeInTheDocument();
    // Once: the stages do not ask it again, and the outcome is what the program promised
    expect(screen.getAllByRole('checkbox')).toHaveLength(2);
    expect(screen.getByText('a small set of notes that you use each day').closest('p')).toHaveTextContent(/^At the end:/);
    expect(await violations()).toEqual([]);

    await userEvent.click(list.getByRole('checkbox', { name: 'ten links' }));
    expect(markResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's2');
    await waitFor(() => expect(list.getByRole('checkbox', { name: 'ten links' })).toBeChecked());
    expect(screen.getByRole('group', { name: 'You now have:' })).toBeInTheDocument();
  });

  it('has no list for one result: the outcome says it', () => {
    held.done = ['a', 'b'];
    const [first] = stages();
    const last = stage('s3', 'Share', null, [step('b', 'Show it')]);
    show(
      followedOf(
        stagedOf([
          { ...(first as ProgramStage), steps: (first as ProgramStage).steps.slice(0, 1), counts: { steps: 1, minutes: 10, done: 1 } },
          last,
        ]),
        { completed_at: DAY, next_step: null },
      ),
    );
    expect(screen.queryByRole('group')).toBeNull();
    expect(screen.getByText('a small set of notes that you use each day').closest('p')).toHaveTextContent(/^You now have:/);
  });
});
