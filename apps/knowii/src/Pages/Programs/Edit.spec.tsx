import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import userEvent from '@testing-library/user-event';
import type { ClosedGates, Program } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { router } from '@inertiajs/react';
import EditProgramPage from './Edit';

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } } }),
  router: { on: () => () => undefined, replace: vi.fn(), reload: vi.fn(), visit: vi.fn() },
  Link: ({ children, preserveState: _state, ...props }: React.ComponentProps<'a'> & { preserveState?: boolean }) => (
    <a {...props}>{children}</a>
  ),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({
    children,
    browserPageTitle,
    breadcrumbItems,
  }: {
    children: React.ReactNode;
    browserPageTitle: string;
    breadcrumbItems: { label: string; href?: string }[];
  }) => (
    <main
      data-testid="layout"
      data-title={browserPageTitle}
      data-path={breadcrumbItems.map((item) => `${item.label}${item.href ? ` (${item.href})` : ''}`).join(' > ')}
    >
      {children}
    </main>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => children }));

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

// The tab keeps what a person wrote
beforeEach(() => window.sessionStorage.clear());

const show = (program: Program | null) =>
  render(
    <AppDataProvider>
      <EditProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} />
    </AppDataProvider>,
  );
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

describe('the page of the editor when the plan of the community has no programs (#1910)', () => {
  const viewOf = (program: Program | null, closed: ClosedGates) => (
    <AppDataProvider>
      <EditProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} closed_gates={closed} />
    </AppDataProvider>
  );
  const noPrograms = { programs: { message: 'Programs are in the plan Oak.', plan_url: '/tests/plan' } };
  const noSteps = {
    steps: { message: 'You can correct this program. New steps and a new publication are in the plan Oak.', plan_url: '/tests/plan' },
  };
  const title = () => screen.queryByRole('textbox', { name: 'Title' });

  it('has the notice in the place of the editor of a new program, until the plan has programs', async () => {
    const { rerender } = render(viewOf(null, noPrograms));

    // One title in each state (`page-heading.spec.ts` counts the one of the editor)
    expect(screen.getAllByRole('heading', { level: 1 }).map((title) => title.textContent)).toEqual(['New program']);
    expect(screen.getByText('Programs are in the plan Oak.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
    expect(title()).toBeNull();
    expect(await violations()).toEqual([]);

    rerender(viewOf(null, null));
    expect(title()).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(screen.queryByRole('link', { name: 'See the plans' })).toBeNull();
  });

  it('keeps a new program that a person writes when the plan ends meanwhile', async () => {
    const { rerender } = render(viewOf(null, null));
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), 'Letters');

    rerender(viewOf(null, noPrograms));
    expect(title()).toHaveValue('Letters');
    expect(title()).toHaveFocus();
    expect(screen.getByText('Programs are in the plan Oak.')).toBeInTheDocument();
    // Nothing that is written is lost: the plans open beside it
    expect(screen.getByRole('link', { name: 'See the plans (in a new tab)' })).toHaveAttribute('target', '_blank');
  });

  it('offers a new program that the tab still has after a reload, also when the plan has none', async () => {
    const { unmount } = render(viewOf(null, null));
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), 'Letters');
    unmount();

    render(viewOf(null, noPrograms));
    expect(screen.getByText('Programs are in the plan Oak.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Take them back' }));
    expect(title()).toHaveValue('Letters');
  });

  it('goes back to the programs when the person throws the kept program away and the plan has none', async () => {
    const { unmount } = render(viewOf(null, null));
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), 'Letters');
    unmount();
    const again = render(viewOf(null, noPrograms));
    await userEvent.click(screen.getByRole('button', { name: 'Throw them away' }));
    expect(vi.mocked(router.visit).mock.calls).toEqual([[expect.stringContaining(PROGRAM_COMMUNITY.slug)]]);
    again.unmount();

    // Nothing is offered a second time, and with a plan that has programs the empty editor stays
    vi.mocked(router.visit).mockClear();
    const other = render(viewOf(null, null));
    expect(screen.queryByRole('button', { name: 'Throw them away' })).toBeNull();
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), 'Letters');
    other.unmount();
    render(viewOf(null, null));
    await userEvent.click(screen.getByRole('button', { name: 'Throw them away' }));
    expect(title()).toHaveValue('');
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('stays on a program of before when the person throws the kept changes away', async () => {
    const before = () => viewOf(programOf([], { state: 'published' }), noSteps);
    const { unmount } = render(before());
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), ' and more');
    unmount();
    vi.mocked(router.visit).mockClear();
    render(before());
    await userEvent.click(screen.getByRole('button', { name: 'Throw them away' }));
    expect(router.visit).not.toHaveBeenCalled();
    expect(title()).toBeInTheDocument();
  });

  it('keeps the editor of a program of before, and says at the top what does not work', async () => {
    render(
      viewOf(programOf([programStepOf('a', { own_title: null, target_title: 'Step a', gone: false })], { state: 'published' }), noSteps),
    );

    expect(screen.getByText(noSteps.steps.message)).toBeInTheDocument();
    expect(title()).toHaveValue('Notes that work');
    expect(screen.getByRole('button', { name: 'Step a' })).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });

  // Before a program goes out of the catalog: the way back is closed too
  it.each([
    ['Back to draft', 'Take this program back to draft?', 'until you publish it again'],
    ['Archive the program', 'Archive this program?', 'You can publish it again.'],
  ])('says in the question of "%s" that the way back is closed', async (item, question, wayBack) => {
    const program = programOf([programStepOf('a', { own_title: null, target_title: 'Step a', gone: false })], { state: 'published' });
    const { rerender } = render(viewOf(program, noSteps));
    await userEvent.click(screen.getByRole('button', { name: 'More for this program' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: item }));

    const dialog = await screen.findByRole('dialog', { name: question });
    expect(dialog).toHaveTextContent('You cannot publish it again at the moment: the top of this page says what to do.');
    expect(dialog).not.toHaveTextContent(wayBack);
    rerender(viewOf(program, null));
    expect(dialog).toHaveTextContent(wayBack);
  });
});

describe('the page of the editor of programs (#1863)', () => {
  it('is the page of a new program, empty, under the programs of the community', async () => {
    show(null);

    expect(screen.getByTestId('layout')).toHaveAttribute('data-title', 'New program - Tests');
    expect(screen.getByTestId('layout').dataset['path']).toMatch(/^Tests \(.+\) > Programs \(\/programs\.index\/tests\) > New program$/);
    expect(screen.getByRole('heading', { level: 1, name: /New program/ })).toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveValue('');
    expect(await violations()).toEqual([]);
  });

  it('says that a course can become a program, until the new program has a step', async () => {
    render(
      <AppDataProvider>
        <EditProgramPage
          community={PROGRAM_COMMUNITY}
          spaceGroups={[]}
          program={null}
          course={{ count: 1, name: 'Guitar basics', slug: 'guitar' }}
        />
      </AppDataProvider>,
    );

    const link = screen.getByRole('link', { name: 'Guitar basics' });
    expect(link).toHaveAttribute('href', '/spaces.show/tests/guitar');
    expect(link.closest('p')).toHaveTextContent('You have a course? Make a program from it: Guitar basics');
    expect(await violations()).toEqual([]);
  });

  it('is the page of one program, under the page that the members see', async () => {
    show(programOf([programStepOf('a', { own_title: null, target_title: 'Step a', gone: false })], { state: 'published', version: 2 }));

    expect(screen.getByTestId('layout')).toHaveAttribute('data-title', 'Edit: Notes that work - Tests');
    expect(screen.getByTestId('layout').dataset['path']).toMatch(/ > Notes that work \(\/programs\.show\/tests\/notes-that-work\) > Edit$/);
    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveValue('Notes that work');
    expect(screen.getByRole('button', { name: 'Step a' })).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });
});
