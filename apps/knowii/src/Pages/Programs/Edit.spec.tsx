import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { Program } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import EditProgramPage from './Edit';

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } } }),
  router: { on: () => () => undefined, replace: vi.fn(), visit: vi.fn() },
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

const show = (program: Program | null) =>
  render(
    <AppDataProvider>
      <EditProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} />
    </AppDataProvider>,
  );
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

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
