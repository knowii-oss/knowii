import { describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import type { Community } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { router } from '@inertiajs/react';
import * as history from '@/history-moves';
import DashboardPage from './Dashboard';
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
        <DashboardPage communities={[community('c1', 'My own community')]} gettingStarted={null} />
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
        <DashboardPage communities={[]} gettingStarted={null} />
      </AppDataProvider>
    );
    vi.mocked(router.reload).mockReset();
    render(page).unmount();
    expect(router.reload).not.toHaveBeenCalled();

    const fromHistory = vi.spyOn(history, 'cameFromHistory').mockReturnValue(true);
    render(page);
    expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['gettingStarted'] });
    fromHistory.mockRestore();
  });

  it('shows the "Getting started" card before "My Communities" (#1398)', () => {
    const card = gettingStartedFixture({}, { card: { community: { cuid: 'c1', name: 'Garden Club', slug: 'garden' } } });
    const { unmount } = render(
      <AppDataProvider>
        <DashboardPage communities={[community('c1', 'Garden Club')]} gettingStarted={card} />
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
        <DashboardPage communities={[]} gettingStarted={null} />
      </AppDataProvider>,
    );
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual(['My Communities']);
  });
});
