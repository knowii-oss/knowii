import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Community } from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import NoAccessPage from './NoAccess';

const layout = vi.hoisted(() => ({ title: '', breadcrumb: [] as Array<{ label: string; href?: string }>, home: {} as unknown }));
const router = vi.hoisted(() => ({ visit: vi.fn(), reload: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router,
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  // The page is for a signed-in person only
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'u9' } } } }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({
    children,
    browserPageTitle,
    breadcrumbItems,
    breadcrumbHome,
    titleInContent = false,
  }: {
    children: React.ReactNode;
    browserPageTitle: string;
    breadcrumbItems?: Array<{ label: string; href?: string }>;
    breadcrumbHome?: unknown;
    titleInContent?: boolean;
  }) => {
    layout.title = browserPageTitle;
    layout.breadcrumb = breadcrumbItems ?? [];
    layout.home = breadcrumbHome;
    // As the layout: it has the title of the page, unless the content has one
    return (
      <div>
        {!titleInContent && <h1>{browserPageTitle}</h1>}
        {children}
      </div>
    );
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
  Element.prototype.scrollIntoView = vi.fn();
});

const community = {
  cuid: 'c1',
  name: 'Atlas Garden',
  slug: 'atlas-garden',
  description: 'A garden',
  visibility: 'private',
  is_member: false,
} as Community;

describe('The page without access (#1561)', () => {
  it('open community: the heading, the reason with the name of the community, and "Join Atlas Garden"', () => {
    render(
      <AppDataProvider>
        <NoAccessPage kind="space" community={{ ...community, join_policy: 'open' }} />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1, name: 'You do not have access to this page' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading')).toHaveLength(1);
    expect(screen.getByText('This space is for the members of Atlas Garden.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Join Atlas Garden' })).toBeInTheDocument();
    expect(screen.queryByText('This community is by invitation. Ask the team for an invitation.')).toBeNull();
    expect(screen.queryByRole('link', { name: 'Go to your communities' })).toBeNull();
    expect(layout.title).toBe('You do not have access to this page');
    // The community is a link of the path, and the page is where the person is
    expect(layout.breadcrumb).toEqual([
      expect.objectContaining({ label: 'Atlas Garden', href: '/communities.show/atlas-garden' }),
      { label: 'You do not have access to this page' },
    ]);
  });

  it('a page of the community itself: "This page is for the members of"', () => {
    render(
      <AppDataProvider>
        <NoAccessPage kind="community" community={{ ...community, join_policy: 'open' }} />
      </AppDataProvider>,
    );

    expect(screen.getByText('This page is for the members of Atlas Garden.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Join Atlas Garden' })).toBeInTheDocument();
  });

  it('community by invitation: the reason, the invitation text, and a link to the public page, no "Join"', () => {
    render(<NoAccessPage kind="space" community={{ ...community, join_policy: 'invitation' }} />);

    expect(screen.getByRole('heading', { level: 1, name: 'You do not have access to this page' })).toBeInTheDocument();
    expect(screen.getByText('This space is for the members of Atlas Garden.')).toBeInTheDocument();
    expect(screen.getByText('This community is by invitation. Ask the team for an invitation.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Go to the community page' })).toHaveAttribute('href', '/communities.show/atlas-garden');
    // The text says it once: the page does not show it a second time
    expect(screen.getAllByText('This community is by invitation. Ask the team for an invitation.')).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
  });

  it('community that cannot be shown: the general text and a link to the communities of the person, nothing of a community', () => {
    const { container } = render(<NoAccessPage kind="space" community={null} />);

    expect(screen.getByRole('heading', { level: 1, name: 'You do not have access to this page' })).toBeInTheDocument();
    expect(
      screen.getByText(
        'This page is for the members of a community. If a member gave you this link, ask them to get you an invitation from the team.',
      ),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Go to your communities' })).toHaveAttribute('href', '/dashboard');
    expect(screen.getAllByRole('link')).toHaveLength(1);
    expect(screen.queryByRole('button')).toBeNull();
    expect(container.textContent).not.toContain('Atlas Garden');
    expect(layout.breadcrumb).toEqual([{ label: 'You do not have access to this page' }]);
  });
});

describe('The door of a public and open community (#1910)', () => {
  const open = { cuid: 'c1', name: 'Writers Club', slug: 'writers-club', join_policy: 'open' } as const;
  const TITLE = 'You do not have access to this page';
  const ADDRESS = '/community/writers-club/space/lounge';

  function renderDoor() {
    window.history.replaceState({}, '', ADDRESS);
    return render(
      <AppDataProvider>
        <main>
          <NoAccessPage kind="open" community={open} />
        </main>
        <Toaster />
      </AppDataProvider>,
    );
  }

  it('says whose page it is, who can join, what the button joins, and who then sees the person, in this order', () => {
    const { container } = renderDoor();

    expect(screen.getByRole('heading', { level: 1, name: TITLE })).toBeInTheDocument();
    expect(screen.getAllByRole('heading')).toHaveLength(1);
    expect(screen.getByRole('button', { name: 'Join Writers Club' })).toHaveAccessibleDescription(
      'Members see your name and profile. You can leave at any time.',
    );
    expect(container.querySelector('section')?.textContent?.replace(/[\u2068\u2069]/g, '')).toBe(
      `${TITLE}This page is for the members of Writers Club. Anyone with an account can join this community and read its members-only spaces.` +
        'Join Writers ClubMembers see your name and profile. You can leave at any time.Go to your communities',
    );
    expect(layout.title).toBe(TITLE);
  });

  it('speaks of a page and never of a space: the words are the same for an address of nothing', () => {
    const { container } = renderDoor();

    expect(container.textContent).not.toContain('This space');
    expect(container.textContent).not.toContain('lounge');
  });

  it('names the community at the top without a link: the page does not know what this person can read of it', () => {
    renderDoor();

    expect(layout.breadcrumb).toEqual([{ label: 'Writers Club' }, { label: TITLE }]);
    expect(screen.getAllByRole('link')).toHaveLength(1);
    expect(screen.getByRole('link', { name: 'Go to your communities' })).toHaveAttribute('href', '/dashboard');
    // And the way home before it, as on each page
    expect(layout.home).toEqual(expect.objectContaining({ label: 'Home' }));
  });

  it('has no fault of accessibility', async () => {
    renderDoor();
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('keeps a name of the other direction in its place in the sentence', () => {
    const name = 'نادي الكتاب';
    render(
      <AppDataProvider>
        <NoAccessPage kind="open" community={{ ...open, name }} />
      </AppDataProvider>,
    );

    expect(screen.getByText(new RegExp('^This page is for the members of')).textContent).toContain(`members of ${isolate(name)}. Anyone`);
  });

  it('joins only after a press, with the address of the page, and a refusal shows at the button', async () => {
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'You cannot join this community by yourself. Ask the team for an invitation.',
      errors: {},
    });
    renderDoor();
    expect(join).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Join Writers Club' }));

    expect(join).toHaveBeenCalledExactlyOnceWith('c1', ADDRESS);
    expect(await screen.findByRole('alert')).toHaveTextContent(
      'You cannot join this community by yourself. Ask the team for an invitation.',
    );
    // The page loads again under the message: it says what is true by now
    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('opens the page of the server after the join, and says nothing of a program', async () => {
    router.visit.mockClear();
    const landing = '/community/writers-club';
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community as Community, metadata: { hidden_from_member_list: false, landing } },
    });
    renderDoor();

    await userEvent.click(screen.getByRole('button', { name: 'Join Writers Club' }));

    expect(router.visit).toHaveBeenCalledExactlyOnceWith(landing, expect.anything());
    await waitFor(() => expect(document.body.textContent).toContain('You joined Writers Club'));
    expect(screen.queryByText('We did not find the program of this link.')).toBeNull();
  });
});

describe('The page of a link to a program of an open community (#1883)', () => {
  // The four fields that the server sends
  const open = { cuid: 'c1', name: 'Writers Club', slug: 'writers-club', join_policy: 'open' } as const;
  const TITLE = 'This link leads to a program of Writers Club';
  const PROGRAM = '/community/writers-club/program/first-steps';

  function renderPage() {
    window.history.replaceState({}, '', PROGRAM);
    return render(
      <AppDataProvider>
        <main>
          <NoAccessPage kind="program" community={open} />
        </main>
        <Toaster />
      </AppDataProvider>,
    );
  }

  it('says where the link leads, what to do, what a join does, and the way out, in this order', () => {
    const { container } = renderPage();

    expect(screen.getByRole('heading', { level: 1, name: TITLE })).toBeInTheDocument();
    expect(screen.getAllByRole('heading')).toHaveLength(1);
    expect(screen.getByRole('button', { name: 'Join Writers Club' })).toHaveAccessibleDescription(
      'Members see your name and profile. You can leave at any time.',
    );
    expect(screen.getByRole('link', { name: 'Go to your communities' })).toHaveAttribute('href', '/dashboard');
    expect(container.querySelector('section')?.textContent).toBe(
      `${TITLE}Join the community to open it. Anyone with an account can join this community and read its members-only spaces.` +
        'Join Writers ClubMembers see your name and profile. You can leave at any time.Go to your communities',
    );
    expect(layout.title).toBe(TITLE);
  });

  it('names the community at the top without a link: its page is not for this person yet', () => {
    renderPage();

    expect(layout.breadcrumb).toEqual([{ label: 'Writers Club' }]);
    expect(screen.getAllByRole('link')).toHaveLength(1);
  });

  it('gives the focus to the title at the load, and Tab goes to "Join"', async () => {
    renderPage();

    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    await userEvent.tab();
    expect(screen.getByRole('button', { name: 'Join Writers Club' })).toHaveFocus();
  });

  it('joins only after a press', async () => {
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'You cannot join this community by yourself. Ask the team for an invitation.',
      errors: {},
    });
    renderPage();
    expect(join).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Join Writers Club' }));

    expect(join).toHaveBeenCalledExactlyOnceWith('c1', PROGRAM);
    expect(await screen.findByRole('alert')).toHaveTextContent(
      'You cannot join this community by yourself. Ask the team for an invitation.',
    );
    expect(screen.getByRole('heading', { level: 1, name: TITLE })).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('says after the join that the program was not found, when the server answers another page', async () => {
    const landing = '/community/writers-club/space/welcome';
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community as Community, metadata: { hidden_from_member_list: false, landing } },
    });
    renderPage();

    await userEvent.click(screen.getByRole('button', { name: 'Join Writers Club' }));

    expect(await screen.findByText('We did not find the program of this link.')).toBeInTheDocument();
    expect(router.visit).toHaveBeenCalledWith(landing, expect.anything());
  });

  it('keeps the direction of a name apart from the words around it', () => {
    // A name of right-to-left letters: `isolate` adds nothing to another one
    const name = 'נתיב';
    render(
      <AppDataProvider>
        <NoAccessPage kind="program" community={{ ...open, name }} />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1 }).textContent).toBe(`This link leads to a program of ${isolate(name)}`);
    expect(isolate(name)).not.toBe(name);
  });

  it('leaves the focus where it is on the other pages without access', () => {
    render(<NoAccessPage kind="community" community={null} />);

    expect(document.body).toHaveFocus();
  });
});

describe('the door of a community without a free place (#1910)', () => {
  const full = { cuid: 'c1', name: 'Writers Club', slug: 'writers-club', join_policy: 'open', is_full: true } as const;
  const sentence = 'Writers Club is full at the moment. You can join when there is a place.';

  it.each([
    ['open', 'This page is for the members of Writers Club.'],
    ['program', 'Only the members of the community can open it.'],
  ] as const)('%s: whose page it is, that there is no place, and the way out. It does not say that anyone can join', (kind, reason) => {
    render(
      <AppDataProvider>
        <NoAccessPage kind={kind} community={full} />
      </AppDataProvider>,
    );

    expect(screen.getByText(reason)).toBeInTheDocument();
    expect(screen.getByText(sentence)).toBeInTheDocument();
    expect(screen.queryByText(/can join this community|Anyone/)).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.getByRole('link', { name: 'Go to your communities' })).toBeInTheDocument();
  });

  it.each(['open', 'program'] as const)(
    '%s: the last place goes while the page is open, and no text says any more that anyone can join',
    async (kind) => {
      const { is_full: _, ...free } = full;
      const page = (state: typeof free | typeof full) => (
        <AppDataProvider>
          <NoAccessPage kind={kind} community={state} />
        </AppDataProvider>
      );
      vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
        ok: false,
        status: 403,
        message: sentence,
        errors: {},
        isOfPlan: true,
      });
      const { rerender } = render(page(free));
      router.reload.mockImplementationOnce(() => rerender(page(full)));
      expect(screen.getByText(/Anyone/)).toBeInTheDocument();
      await userEvent.click(screen.getByRole('button', { name: 'Join Writers Club' }));

      expect(await screen.findByText(sentence)).toHaveFocus();
      expect(screen.queryByText(/can join this community|Anyone/)).toBeNull();
    },
  );

  it('a page of a community that has a public page says it too', () => {
    render(
      <AppDataProvider>
        <NoAccessPage kind="space" community={{ ...community, join_policy: 'open', is_full: true }} />
      </AppDataProvider>,
    );

    expect(screen.getByText('Atlas Garden is full at the moment. You can join when there is a place.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
  });
});

describe('the door of a community during a pause of the joins (#1910)', () => {
  const paused = {
    cuid: 'c1',
    name: 'Writers Club',
    slug: 'writers-club',
    join_policy: 'open',
    joins_paused_until: '2031-01-06T13:05:27Z',
  } as const;

  it.each([
    ['open', 'This page is for the members of Writers Club.'],
    ['program', 'Only the members of the community can open it.'],
  ] as const)('%s: whose page it is, until when nobody new can join, and the way out', (kind, reason) => {
    render(
      <AppDataProvider>
        <NoAccessPage kind={kind} community={paused} />
      </AppDataProvider>,
    );

    expect(screen.getByText(reason)).toBeInTheDocument();
    expect(screen.getByText(/^Nobody new can join Writers Club until Mon 6 Jan 2031, /)).toBeInTheDocument();
    expect(screen.queryByText(/can join this community|Anyone/)).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.getByRole('link', { name: 'Go to your communities' })).toBeInTheDocument();
  });
});
