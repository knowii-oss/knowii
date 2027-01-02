import { describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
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

const layout = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, ...props }: { children: React.ReactNode }) => {
    layout.props = props;
    return <main>{children}</main>;
  },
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
const personal = (description = ''): Community => ({ ...community('p1', "Nina's place"), description, visibility: 'personal' });

function renderDashboard(communities: Community[]) {
  return render(
    <AppDataProvider>
      <DashboardPage communities={communities} gettingStarted={null} programs={[]} showCommunity={false} />
    </AppDataProvider>,
  );
}

const headings = () => screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent);

describe('The start page', () => {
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

  it('has one name, in the tab and as its title, and no path: the header has the way home (#1580)', () => {
    renderDashboard([community('c1', 'Garden Club')]);

    expect(screen.getByRole('heading', { level: 1, name: 'Home' })).toBeInTheDocument();
    expect(layout.props).toEqual({ browserPageTitle: 'Home' });
  });

  it('has a link to each community, then "New community"', () => {
    renderDashboard([community('c1', 'Garden Club'), community('c2', 'Evening Choir')]);

    const places = screen.getAllByRole('listitem').map((place) => {
      const link = within(place).queryByRole('link');
      return link ? link.getAttribute('href') : within(place).getByRole('button').textContent;
    });
    expect(places).toEqual(['/communities.show/c1', '/communities.show/c2', 'New community']);
    // Rows close to each other on a phone
    expect(screen.getByRole('list')).toHaveClass('gap-2', 'md:gap-4');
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
    expect(router.reload).toHaveBeenCalledExactlyOnceWith({
      only: ['communities', 'showCommunity', 'gettingStarted', 'programs', 'cohorts'],
    });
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
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['programs', 'cohorts'] }));
    vi.useRealTimers();
  });

  it('shows the "Getting started" card before "Your communities" (#1398)', () => {
    const card = gettingStartedFixture({}, { card: { community: { cuid: 'c1', name: 'Garden Club', slug: 'garden' } } });
    const { unmount } = render(
      <AppDataProvider>
        <DashboardPage communities={[community('c1', 'Garden Club')]} gettingStarted={card} programs={[]} showCommunity={false} />
      </AppDataProvider>,
    );
    expect(screen.getByRole('heading', { level: 1, name: 'Home' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual([
      'Getting started in Garden Club',
      'Your communities',
    ]);
    unmount();

    renderDashboard([community('c1', 'Garden Club')]);
    expect(headings()).toEqual(['Your communities']);
  });

  it('has the programs that the person goes on with, each with its community, after "Your communities" (#1868, #1580)', async () => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
    const choir = userProgramOf({ cuid: 'p2', title: 'Read music', community: { cuid: 'c2', name: 'Evening Choir', slug: 'choir' } });
    render(
      <AppDataProvider>
        <DashboardPage
          communities={[community('c1', 'Garden Club')]}
          gettingStarted={null}
          programs={[userProgramOf(), choir]}
          showCommunity
        />
      </AppDataProvider>,
    );

    const section = within(screen.getByRole('region', { name: 'Your programs' }));
    expect(section.getAllByRole('heading', { level: 3 }).map((title) => title.textContent)).toEqual(['🌱Notes that work', '🌱Read music']);
    expect(section.getByRole('link', { name: 'See all your programs' })).toHaveAttribute('href', '/my-programs.index/');
    expect(section.getByRole('region', { name: 'Read music' })).toHaveTextContent('In Evening Choir');
    // One main action, and the name of the program in the others
    expect(section.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    expect(section.getByRole('link', { name: 'Continue: Read music' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((title) => title.textContent)).toEqual(['Your communities', 'Your programs']);
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  describe('says where to start (#1575)', () => {
    it.each([
      ['has only the personal community', [personal()], ['Where to start', 'Your personal community']],
      ['deleted the personal community', [], ['Where to start']],
      ['has two personal communities', [personal(), { ...personal(), cuid: 'p2', name: 'Drafts' }], ['Where to start', 'Your communities']],
      ['has one shared community', [community('c1', 'Garden Club'), personal()], ['Your communities']],
    ])('when the person %s', (_name, communities, expected) => {
      renderDashboard(communities);

      expect(headings()).toEqual(expected);
      expect(screen.queryByText('No community matches')).toBeNull();
      // One way to create a community, never two
      expect(screen.getAllByRole('button', { name: 'New community' })).toHaveLength(1);
    });

    it('stops when the list of the server has a shared community: "Back" after the first one', () => {
      const pageOf = (communities: Community[]) => (
        <AppDataProvider>
          <DashboardPage communities={communities} gettingStarted={null} programs={[]} showCommunity={false} />
        </AppDataProvider>
      );
      const { rerender } = render(pageOf([personal()]));
      expect(headings()).toContain('Where to start');

      rerender(pageOf([community('c1', 'Garden Club'), personal()]));

      expect(headings()).toEqual(['Your communities']);
      expect(screen.getAllByRole('article')).toHaveLength(2);
    });

    it('says how to join a community and what a community of their own is', async () => {
      renderDashboard([personal()]);

      const card = within(screen.getByRole('region', { name: 'Where to start' }));
      expect(card.getAllByRole('heading', { level: 3 }).map((title) => title.textContent)).toEqual([
        'Join a community',
        'Start your own community',
      ]);
      expect(card.getByText(/Do you have a link or an invitation email\?/)).toBeInTheDocument();
      expect(card.getByText('A place where your members talk, learn and meet.')).toBeInTheDocument();
      expect(card.getByRole('button', { name: 'New community' })).toHaveClass('touch-target');
      expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    });

    it('opens the new community without the choice "Personal": the person has one already', async () => {
      renderDashboard([personal()]);

      await userEvent.click(screen.getByRole('button', { name: 'New community' }));

      const dialog = within(await screen.findByRole('dialog', { name: 'New community' }));
      expect(dialog.getAllByRole('radio').map((radio) => radio.getAttribute('value') ?? '')).not.toContain('personal');
      expect(dialog.queryByRole('radio', { name: 'Personal' })).toBeNull();
      expect(dialog.getByRole('radio', { name: 'Private' })).toBeChecked();
    });

    it('says who can join a new community where nobody can choose it, and offers no "Private" (#1910)', async () => {
      const page = (communities: Community[]) => (
        <AppDataProvider>
          <DashboardPage
            communities={communities}
            gettingStarted={null}
            programs={[]}
            showCommunity={false}
            new_community={{ visibility: 'public', join_policy: 'open' }}
          />
        </AppDataProvider>
      );
      const everybody = 'Everybody with an account can join a new community here. You choose for each space who can read it.';
      const { unmount } = render(page([personal()]));
      await userEvent.click(screen.getByRole('button', { name: 'New community' }));
      const first = within(await screen.findByRole('dialog', { name: 'New community' }));
      expect(first.getByText(everybody)).toBeInTheDocument();
      expect(first.queryByRole('radio')).toBeNull();
      unmount();

      render(page([community('c1', 'Garden Club')]));
      await userEvent.click(screen.getByRole('button', { name: 'New community' }));
      const dialog = within(await screen.findByRole('dialog', { name: 'New community' }));
      expect(dialog.getAllByRole('radio').map((radio) => radio.closest('label')?.textContent)).toEqual(['Personal', 'Shared']);
      expect(dialog.getByText(everybody)).toBeInTheDocument();
    });

    it('keeps the choice "Personal" for a person who deleted the personal one', async () => {
      renderDashboard([]);

      await userEvent.click(screen.getByRole('button', { name: 'New community' }));

      const dialog = within(await screen.findByRole('dialog', { name: 'New community' }));
      expect(dialog.getByRole('radio', { name: 'Personal' })).toBeInTheDocument();
    });

    it('keeps the choice "Personal" for a person who is in a shared community', async () => {
      renderDashboard([community('c1', 'Garden Club')]);

      await userEvent.click(screen.getByRole('button', { name: 'New community' }));

      const dialog = within(await screen.findByRole('dialog', { name: 'New community' }));
      expect(dialog.getByRole('radio', { name: 'Personal' })).toBeInTheDocument();
    });

    it('says on a phone too what the personal community is for, and only then (#1580)', () => {
      const description = 'Only you. A place for your own notes and resources.';
      const { unmount } = renderDashboard([personal()]);
      expect(screen.getByText(description)).not.toHaveClass('max-md:hidden');
      unmount();

      renderDashboard([community('c1', 'Garden Club'), personal()]);
      expect(screen.getByText(description)).toHaveClass('max-md:hidden');
    });

    it('says who sees a personal community until the person writes a description', () => {
      renderDashboard([personal()]);
      expect(screen.getByText('Only you. A place for your own notes and resources.')).toBeInTheDocument();
    });

    it('shows the description that the person wrote', () => {
      renderDashboard([personal('My reading notes')]);
      expect(screen.getByText('My reading notes')).toBeInTheDocument();
      expect(screen.queryByText(/^Only you\./)).toBeNull();
    });
  });

  describe('the search and the filter (#1575)', () => {
    const NAMES = ['Garden Club', 'Evening Choir', 'Book Circle', 'Chess Friends', 'Bread Bakers', 'City Walks'];
    const MORE = ['Film Night', 'Old Maps', 'Paper Craft', 'River Swim', 'Star Gazers', 'Tea Table'];
    const twelve = [...NAMES, ...MORE].map((name, at) => community(`c${at}`, name));

    it('show from twelve communities: a shorter list needs none (#1580)', () => {
      const { unmount } = renderDashboard(twelve.slice(0, 11));
      expect(screen.queryByRole('searchbox', { name: 'Search communities' })).toBeNull();
      expect(screen.queryByRole('button', { name: /Filter by visibility/ })).toBeNull();
      unmount();

      renderDashboard(twelve);
      expect(screen.getByRole('searchbox', { name: 'Search communities' })).toBeInTheDocument();
    });

    it('find a personal community by the words that its card shows', async () => {
      renderDashboard([...twelve, personal()]);

      await userEvent.type(screen.getByRole('searchbox', { name: 'Search communities' }), 'your own notes');

      expect(screen.getAllByRole('article')).toHaveLength(1);
      expect(screen.getByRole('article')).toHaveTextContent("Nina's place");
    });

    it('have "Clear filters" only when there is something to clear', async () => {
      renderDashboard(twelve);
      expect(screen.queryByRole('button', { name: 'Clear filters' })).toBeNull();

      await userEvent.type(screen.getByRole('searchbox', { name: 'Search communities' }), 'choir');

      expect(screen.getAllByRole('article')).toHaveLength(1);
      expect(screen.getByRole('button', { name: 'Clear filters' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'New community' })).toBeInTheDocument();
    });

    it('have "Clear filters" for the visibility alone, which shows every community again', async () => {
      renderDashboard([...twelve.slice(0, 11), { ...community('c12', 'Quiet Readers'), visibility: 'private' }]);

      await userEvent.click(screen.getByRole('button', { name: /Filter by visibility/ }));
      await userEvent.click(await screen.findByRole('option', { name: 'Private' }));
      expect(screen.getAllByRole('article')).toHaveLength(1);

      await userEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
      expect(screen.getAllByRole('article')).toHaveLength(12);
    });

    it('say that nothing matches, and "Clear filters" shows every community and gives the focus to the search', async () => {
      renderDashboard(twelve);
      const search = screen.getByRole('searchbox', { name: 'Search communities' });

      await userEvent.type(search, 'zzzz');

      expect(screen.queryAllByRole('article')).toHaveLength(0);
      expect(screen.getByRole('status')).toHaveTextContent('No community matches');
      expect(screen.getByText('Change the search or the filter, or show all your communities.')).toBeInTheDocument();
      // "New community" is no answer to a search without a result
      expect(screen.queryByRole('button', { name: 'New community' })).toBeNull();

      await userEvent.click(screen.getByRole('button', { name: 'Clear filters' }));

      expect(screen.getAllByRole('article')).toHaveLength(12);
      expect(screen.getByRole('status')).toBeEmptyDOMElement();
      expect(search).toHaveValue('');
      await waitFor(() => expect(search).toHaveFocus());
    });
  });
});
