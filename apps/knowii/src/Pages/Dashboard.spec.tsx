import { describe, expect, it, vi } from 'vitest';
import { act, render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { Community } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { router } from '@inertiajs/react';
import * as history from '@/history-moves';
import DashboardPage from './Dashboard';
import { userProgramOf } from '@/test-utils/programs';
import { gettingStartedFixture } from '@/test-utils/getting-started';
import { emitSocketEvent } from '@/test-utils/fake-echo';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { visit: vi.fn(), reload: vi.fn() },
  usePage: () => ({ props: { legalPages: [] } }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children }: { children: React.ReactNode }) => <main>{children}</main>,
}));

vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
}));

const now = new Date();
const community = (cuid: string, name: string): Community =>
  ({
    cuid,
    name,
    slug: cuid,
    description: `About ${name}`,
    visibility: 'public',
    join_policy: 'open',
    is_member: true,
    created_at: now,
    updated_at: now,
  }) as unknown as Community;

describe('Dashboard', () => {
  it('lists only the communities of the person: a community that another person creates never shows', () => {
    render(
      <AppDataProvider>
        <DashboardPage communities={[community('c1', 'My own community')]} gettingStarted={null} programs={[]} showCommunity={false} />
      </AppDataProvider>,
    );
    expect(screen.getByText('My own community')).toBeInTheDocument();

    // The channel of every public community does not exist any more; nothing that comes on it adds a card
    act(() => emitSocketEvent('communities', 'community.created', community('c2', 'Another community')));

    expect(screen.queryByText('Another community')).not.toBeInTheDocument();
    expect(screen.getByText('My own community')).toBeInTheDocument();
  });

  it('reads "Getting started" again when the page comes from the history of the tab', () => {
    const page = (
      <AppDataProvider>
        <DashboardPage communities={[]} gettingStarted={null} programs={[]} showCommunity={false} />
      </AppDataProvider>
    );
    vi.mocked(router.reload).mockReset();
    render(page).unmount();
    expect(router.reload).not.toHaveBeenCalled();

    const fromHistory = vi.spyOn(history, 'cameFromHistory').mockReturnValue(true);
    render(page);
    expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['gettingStarted', 'programs'] });
    fromHistory.mockRestore();
  });

  it('loads the programs again when the person comes back to the tab, at most once in 10 seconds', () => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
    vi.useFakeTimers({ toFake: ['performance'] });
    vi.mocked(router.reload).mockReset();
    render(
      <AppDataProvider>
        <DashboardPage communities={[]} gettingStarted={null} programs={[userProgramOf()]} showCommunity={false} />
      </AppDataProvider>,
    );
    const comeBack = () => act(() => void window.dispatchEvent(new Event('focus')));
    comeBack();
    expect(router.reload).not.toHaveBeenCalled();
    vi.advanceTimersByTime(10_000);
    comeBack();
    comeBack();
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['programs'] }));
    vi.useRealTimers();
  });

  it('shows the "Getting started" card before "My Communities" (#1398)', () => {
    const card = gettingStartedFixture({}, { card: { community: { cuid: 'c1', name: 'Garden Club', slug: 'garden' } } });
    const { unmount } = render(
      <AppDataProvider>
        <DashboardPage communities={[community('c1', 'Garden Club')]} gettingStarted={card} programs={[]} showCommunity={false} />
      </AppDataProvider>,
    );
    expect(screen.getByRole('heading', { level: 1, name: 'Dashboard' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual([
      'Getting started in Garden Club',
      'My Communities',
    ]);
    unmount();

    render(
      <AppDataProvider>
        <DashboardPage communities={[]} gettingStarted={null} programs={[]} showCommunity={false} />
      </AppDataProvider>,
    );
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual(['My Communities']);
  });

  it('has the programs that the person goes on with, each with its community, before "My Communities" (#1868)', async () => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
    const choir = userProgramOf({ cuid: 'p2', title: 'Read music', community: { cuid: 'c2', name: 'Evening Choir', slug: 'choir' } });
    render(
      <AppDataProvider>
        <DashboardPage communities={[]} gettingStarted={null} programs={[userProgramOf(), choir]} showCommunity />
      </AppDataProvider>,
    );

    const section = within(screen.getByRole('region', { name: 'Your programs' }));
    expect(section.getAllByRole('heading', { level: 3 }).map((title) => title.textContent)).toEqual(['🌱Notes that work', '🌱Read music']);
    expect(section.getByRole('link', { name: 'See all your programs' })).toHaveAttribute('href', '/my-programs.index/');
    expect(section.getByRole('region', { name: 'Read music' })).toHaveTextContent('In Evening Choir');
    // One main action, and the name of the program in the others
    expect(section.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    expect(section.getByRole('link', { name: 'Continue: Read music' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((title) => title.textContent)).toEqual(['Your programs', 'My Communities']);
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });
});
