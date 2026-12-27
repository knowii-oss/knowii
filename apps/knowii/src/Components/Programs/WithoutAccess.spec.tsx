import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Program, ProgramPageAccess, ProgramStep } from '@knowii/common';
import { afterAll, beforeAll, expect, it, vi } from 'vitest';
import { closedStepOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { draftOf, outsideOf } from './path-editor';
import { WithoutAccess } from './WithoutAccess';

const visit = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, preserveState: _state, onClick, ...props }: React.ComponentProps<'a'> & { preserveState?: boolean }) => (
    <a
      {...props}
      onClick={(event) => {
        onClick?.(event);
        visit(props.href);
      }}
    >
      {children}
    </a>
  ),
}));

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

const stepOf = (cuid: string, access: ProgramPageAccess['access'], changes: Partial<ProgramStep> = {}) =>
  programStepOf(cuid, {
    page_access: { access, space_name: 'Writing course' },
    target_title: `Step ${cuid}`,
    own_title: null,
    gone: false,
    ...changes,
  });
const unknown = (cuid: string, changes: Partial<ProgramStep> = {}) =>
  closedStepOf(cuid, { own_title: `Step ${cuid}`, title: `Step ${cuid}`, target_title: null, gone: false, ...changes });
const show = (program: Program) => {
  const draft = draftOf(program);
  return render(
    <WithoutAccess id="p" community={PROGRAM_COMMUNITY} program={outsideOf(draft, program, (step) => step.access)} steps={draft.steps} />,
  );
};
const GROUPS: Partial<Program> = { door: 'groups', access_groups: [{ cuid: 'g', name: 'Gold' }], way_in_name: null, way_in_url: null };
const EXPLAINED = 'This is the page for a member who is in no access group. Its buttons and links do nothing here.';

it('shows the page of a person who tries, and a press on a link stays in the editor', async () => {
  const user = userEvent.setup();
  const { container } = show(programOf([stepOf('a', 'free'), stepOf('b', 'locked')], GROUPS));
  expect(screen.getByText(EXPLAINED)).toBeInTheDocument();
  expect(screen.getByRole('heading', { level: 2, name: /Notes that work/ })).toBeInTheDocument();
  expect(screen.getByRole('list', { name: /steps/i })).toHaveTextContent('Writing course');

  const links = screen.getAllByRole('link');
  expect(links.length).toBeGreaterThan(2);
  const wasPrevented: boolean[] = [];
  container.addEventListener('click', (event) => wasPrevented.push(event.defaultPrevented));
  for (const link of links) {
    await user.click(link);
  }
  expect(visit).not.toHaveBeenCalled();
  expect(wasPrevented.every(Boolean)).toBe(true);
  expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
});

it('still opens the fold of the optional steps', async () => {
  const user = userEvent.setup();
  const { container } = show(programOf([stepOf('a', 'free'), stepOf('b', 'locked', { required: false })], GROUPS));
  const fold = container.querySelector('details') as HTMLDetailsElement;
  expect(fold.open).toBe(false);
  await user.click(fold.querySelector('summary') as HTMLElement);
  expect(fold.open).toBe(true);
});

it.each<[string, ProgramStep[], string]>([
  ['one step', [stepOf('a', 'free'), unknown('b')], `${EXPLAINED} You cannot open step 2, so we show it closed here.`],
  [
    'several, one of them optional',
    [stepOf('a', 'free'), unknown('b'), unknown('c'), unknown('d', { required: false })],
    `${EXPLAINED} You cannot open steps 2 and 3 and "Step d", so we show them closed here.`,
  ],
  [
    'many, one after the other',
    [stepOf('a', 'free'), unknown('b'), unknown('c'), unknown('d'), stepOf('e', 'free'), unknown('f')],
    `${EXPLAINED} You cannot open steps 2 to 4 and 6, so we show them closed here.`,
  ],
  [
    'a range, and two optional ones',
    [unknown('a'), unknown('b'), unknown('c'), unknown('d', { required: false }), unknown('e', { required: false })],
    `${EXPLAINED} You cannot open steps 1 to 3, "Step d", and "Step e", so we show them closed here.`,
  ],
])('says which steps the person who writes cannot open: %s', (_name, steps, text) => {
  show(programOf(steps, GROUPS));
  expect(screen.getByText(text)).toBeInTheDocument();
});

it('says that every member can start a program with a door for all', () => {
  show(programOf([stepOf('a', 'locked')], { door: 'members' }));
  expect(
    screen.getByText(
      'Every member can start this program. This is its page for a member who is in no access group. Its buttons and links do nothing here.',
    ),
  ).toBeInTheDocument();
});

it('says nothing of a step that lost its target, and only what the page is without a step', () => {
  const gone = stepOf('b', 'locked', { gone: true, can_open: false, target: null });
  const { unmount } = show(programOf([stepOf('a', 'free'), gone], GROUPS));
  expect(screen.getByText(EXPLAINED)).toBeInTheDocument();
  unmount();
  show(programOf([], GROUPS));
  expect(screen.getByText('Its buttons and links do nothing here.')).toBeInTheDocument();
});
