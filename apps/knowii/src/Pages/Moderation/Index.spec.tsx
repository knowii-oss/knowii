import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { Community, ModerationCase } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, MODERATION_GROUND_LABELS } from '@knowii/common';
import { emitConnectionState, emitSocketEvent, fakeEcho } from '@/test-utils/fake-echo';
import { sentenceText } from '@/test-utils/sentence-text';
import ModerationIndexPage from './Index';

const layout = vi.hoisted(() => ({ title: '', breadcrumb: [] as Array<{ label: string; href?: string }> }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => undefined },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/community/atlas/reports' }),
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'u1', show_online_status: true } } } }),
  usePresence: () => ({ members: [] }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({
    children,
    browserPageTitle,
    breadcrumbItems,
  }: {
    children: React.ReactNode;
    browserPageTitle: string;
    breadcrumbItems?: Array<{ label: string; href?: string }>;
  }) => {
    layout.title = browserPageTitle;
    layout.breadcrumb = breadcrumbItems ?? [];
    return <main>{children}</main>;
  },
}));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
  Object.defineProperty(window, 'Echo', { value: fakeEcho, writable: true });
  // jsdom has no layout
  Element.prototype.scrollIntoView = vi.fn();
});

const community = {
  cuid: 'c1',
  name: 'Atlas Garden',
  slug: 'atlas',
  visibility: 'private',
  is_member: true,
  unread_direct_messages: 0,
  open_moderation_cases: 2,
} as Community;

function line(cuid: string, changes: Partial<ModerationCase> = {}): ModerationCase {
  return {
    cuid,
    item_kind: 'post',
    item_cuid: `p-${cuid}`,
    source: 'report',
    status: 'open',
    space: { cuid: 's1', slug: 'general', name: 'General' },
    author: { cuid: 'u9', name: 'Bruno Author', username: 'bruno', avatar_url: null },
    content_title: 'A loud post',
    excerpt: 'Buy now at a link',
    reports_count: 3,
    reasons: ['spam', 'harassment'],
    result: 'Open',
    content_action: null,
    member_removed: false,
    ground: null,
    note: null,
    decided_by: null,
    decided_at: null,
    closed_at: null,
    created_at: new Date('2026-12-18T09:00:00Z'),
    ...changes,
  };
}

async function expectNoAxeViolations() {
  expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
}

function renderPage(status: 'open' | 'closed', cases: ModerationCase[], nextOffset: number | null = null) {
  return render(
    <AppDataProvider>
      <ModerationIndexPage community={community} spaceGroups={[]} status={status} cases={cases} nextOffset={nextOffset} />
    </AppDataProvider>,
  );
}

describe('the queue of the team (#1394, design 6.4 points 2 to 4)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    vi.mocked(router.reload).mockClear();
  });

  it('says that a case has no text to preview, and says nothing for a copy that is gone', async () => {
    renderPage('open', [
      line('m1', { content_title: null, excerpt: '' }),
      line('m2', { excerpt: '' }),
      line('m3', { status: 'gone', result: 'No longer there', excerpt: null, content_title: null }),
    ]);

    const [withoutTitle, withTitle, gone] = await screen.findAllByRole('article');
    expect(within(withoutTitle as HTMLElement).getByText('No text to preview')).toBeInTheDocument();
    expect(withTitle).toHaveTextContent('A loud post. No text to preview');
    expect(gone).not.toHaveTextContent('No text to preview');
  });

  it('has the space between the title and the text outside of both: each one has its own direction', () => {
    renderPage('open', [line('m1', { content_title: 'عنوان', excerpt: 'Buy now' })]);

    const title = screen.getByText('عنوان.');
    expect(title.textContent).toBe('عنوان.');
    expect(title).toHaveAttribute('dir', 'auto');
    expect(title.nextSibling?.textContent).toBe(' ');
    expect(title.nextSibling?.nextSibling).toHaveAttribute('dir', 'auto');
  });

  it('keeps the direction of the name of the space and of the author in the title of a case', () => {
    const author = { cuid: 'u9', name: 'דוד בן', username: 'david', avatar_url: null };
    renderPage('open', [line('m1', { space: { cuid: 's1', slug: 'garden', name: 'الحديقة' }, author })]);

    const title = screen.getByRole('link', { name: 'Post in الحديقة by דוד בן' });
    expect(within(title).getByText('الحديقة')).toHaveAttribute('dir', 'auto');
    expect(within(title).getByText('דוד בן')).toHaveAttribute('dir', 'auto');
  });

  it('lists the open reports: one heading link per case, the place, the author, the excerpt, the reasons in words, the age', async () => {
    const { container } = renderPage('open', [
      line('m1'),
      line('m2', { item_kind: 'direct_message', space: null, content_title: null, reports_count: 1, reasons: ['harassment'] }),
      line('m3', { item_kind: 'profile', space: null, author: null, content_title: null, reports_count: 1, reasons: ['other'] }),
    ]);

    expect(layout.title).toBe('Reports - Atlas Garden');
    expect(layout.breadcrumb.map((item) => item.label)).toEqual(['Atlas Garden', 'Reports']);
    expect(screen.getAllByRole('heading', { level: 1 }).map((heading) => heading.textContent)).toEqual(['Reports']);
    const tabs = screen.getByRole('navigation', { name: 'Reports by state' });
    expect(within(tabs).getByRole('link', { name: 'Open' })).toHaveAttribute('aria-current', 'page');
    expect(within(tabs).getByRole('link', { name: 'Closed' })).not.toHaveAttribute('aria-current');

    const list = screen.getByRole('list', { name: 'Open reports' });
    const items = within(list).getAllByRole('listitem');
    expect(items).toHaveLength(3);
    expect(
      within(list)
        .getAllByRole('heading', { level: 2 })
        .map((heading) => heading.textContent),
    ).toEqual(['Post in General by Bruno Author', 'Direct message by Bruno Author', 'Profile by Deleted member']);
    expect(within(items[0]!).getByRole('link', { name: 'Post in General by Bruno Author' })).toHaveAttribute(
      'href',
      '/moderation-cases.show/atlas/m1',
    );
    expect(items[0]).toHaveTextContent('A loud post. Buy now at a link');
    expect(items[0]).toHaveTextContent('3 people reported');
    expect(items[0]).toHaveTextContent('Spam, Harassment or hate');
    expect(items[0]).toHaveTextContent(/days? ago, Dec 18, 2026/);
    expect(items[1]).toHaveTextContent('1 person reported');
    // An open case has no result line
    expect(items[0]).not.toHaveTextContent('Decided by');
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('adds the result, in the words of the server, and who decided to a closed case', async () => {
    const { container } = renderPage('closed', [
      line('m1', {
        status: 'decided',
        result: 'Kept, and the author was removed from the community',
        decided_by: { cuid: 'u2', name: 'Ana Admin', username: 'ana', avatar_url: null },
        ground: 'community_rules',
        note: 'Rule 3: no selling.',
      }),
      line('m2', { status: 'gone', result: 'No longer there', excerpt: null, content_title: null }),
    ]);

    const items = within(screen.getByRole('list', { name: 'Closed reports' })).getAllByRole('listitem');
    expect(items[0]).toHaveTextContent('Kept, and the author was removed from the community. Decided by Ana Admin');
    expect(within(items[0] as HTMLElement).getByText('Ana Admin')).toHaveAttribute('dir', 'auto');
    expect(items[0]).toHaveTextContent(`Rule: ${MODERATION_GROUND_LABELS.community_rules}`);
    // Two lines of the note at most: the page of the case has the whole note
    expect(
      within(items[0] as HTMLElement)
        .getByText(sentenceText('Note to the author: Rule 3: no selling.'))
        .closest('p'),
    ).toHaveClass('line-clamp-2');
    expect(items[1]).toHaveTextContent('No longer there');
    expect(items[1]).not.toHaveTextContent('Decided by');
    expect(items[1]).not.toHaveTextContent('Rule:');
    expect(within(screen.getByRole('navigation', { name: 'Reports by state' })).getByRole('link', { name: 'Closed' })).toHaveAttribute(
      'aria-current',
      'page',
    );
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('says that the team found a removal without a report, not a number of people', () => {
    renderPage('closed', [line('m1', { status: 'decided', source: 'team', result: 'Removed', reports_count: 0, reasons: [] })]);

    expect(screen.getByText('The team found it')).toBeInTheDocument();
    expect(screen.queryByText(/reported/)).not.toBeInTheDocument();
  });

  it('says when nothing is open, and when nothing was decided', async () => {
    const { unmount } = renderPage('open', []);
    expect(screen.getByText('No open reports')).toBeInTheDocument();
    expect(screen.getByText('When a member reports something you can act on, it shows here.')).toBeInTheDocument();
    await expectNoAxeViolations();
    unmount();

    renderPage('closed', []);
    expect(screen.getByText('No decisions to show')).toBeInTheDocument();
    await expectNoAxeViolations();
  });

  it('loads the next 20 with "Load more", says it, and puts the focus on the first new case', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.moderationCases, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        items: [line('m2'), line('m3')],
        pagination: { limit: 20, offset: 20, previousOffset: 0, nextOffset: null, currentPage: 2, pageCount: 2, totalCount: 22 },
      },
    });
    renderPage('open', [line('m1'), line('m2')], 20);

    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));

    expect(list).toHaveBeenCalledWith('c1', 'open', 20, 20);
    // m2 shows already: only m3 is new
    await waitFor(() => expect(within(screen.getByRole('list', { name: 'Open reports' })).getAllByRole('listitem')).toHaveLength(3));
    expect(screen.getByRole('status')).toHaveTextContent('1 more loaded');
    await waitFor(() => expect(screen.getAllByRole('link', { name: 'Post in General by Bruno Author' })[2]).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument();
    await expectNoAxeViolations();
  });

  it('leaves the focus where the person went while the next 20 load', async () => {
    let answer: (value: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.moderationCases, 'list').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    renderPage('open', [line('m1')], 20);
    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
    const first = screen.getAllByRole('link', { name: 'Post in General by Bruno Author' })[0] as HTMLElement;
    act(() => first.focus());
    await act(async () => answer({ ok: true, message: '', data: { items: [line('m2')], pagination: { nextOffset: null } } } as never));

    expect(screen.getAllByRole('link', { name: 'Post in General by Bruno Author' })).toHaveLength(2);
    expect(first).toHaveFocus();
  });

  it('names the button of the closed list "Load older", and shows a failure as an alert', async () => {
    vi.spyOn(knowiiApiClient.communities.moderationCases, 'list').mockResolvedValue({
      ok: false,
      status: 500,
      message: 'Failed to load the reports.',
      errors: {},
    });
    renderPage('closed', [line('m1', { status: 'decided', result: 'Removed' })], 20);

    await userEvent.click(screen.getByRole('button', { name: 'Load older' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Failed to load the reports.');
    expect(screen.getByRole('button', { name: 'Load older' })).toBeInTheDocument();
    await expectNoAxeViolations();
  });

  it('loads the open list again when the queue of the person changes in this community', () => {
    renderPage('open', [line('m1')]);

    act(() => emitSocketEvent('user.u1', 'moderation_cases.changed', { community_cuid: 'other' }));
    expect(router.reload).not.toHaveBeenCalledWith(expect.objectContaining({ only: ['cases', 'nextOffset'] }));

    act(() => emitSocketEvent('user.u1', 'moderation_cases.changed', { community_cuid: 'c1' }));
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['cases', 'nextOffset'] }));
  });

  it.each([
    ['open', 1],
    ['closed', 0],
  ] as const)('loads the %s list again after the live connection ended, or leaves it: %i', (status, times) => {
    renderPage(status, [line('m1')]);
    const reloads = () => vi.mocked(router.reload).mock.calls.filter(([options]) => options?.only?.includes('cases'));

    act(() => emitConnectionState('connected', 'unavailable'));
    expect(reloads()).toHaveLength(0);
    act(() => emitConnectionState('unavailable', 'connected'));
    expect(reloads()).toHaveLength(times);
    // A connection that drops many times loads it once in a while only
    act(() => reloads()[0]?.[0]?.onFinish?.({} as never));
    act(() => emitConnectionState('connected', 'unavailable'));
    act(() => emitConnectionState('unavailable', 'connected'));
    expect(reloads()).toHaveLength(times);
  });

  it.each([
    [403, false],
    [503, false],
    [419, undefined],
  ])('leaves a refusal and a failure of that reload to the shell: %i', (status, handled) => {
    renderPage('open', [line('m1')]);
    act(() => emitSocketEvent('user.u1', 'moderation_cases.changed', { community_cuid: 'c1' }));

    const listReload = vi
      .mocked(router.reload)
      .mock.calls.map(([options]) => options)
      .find((options) => options?.only?.includes('cases'));
    expect(listReload?.onHttpException?.({ status, data: '', headers: {} })).toBe(handled);
  });

  it('keeps the closed list as it is on a live update', () => {
    renderPage('closed', [line('m1', { status: 'decided', result: 'Removed' })]);

    act(() => emitSocketEvent('user.u1', 'moderation_cases.changed', { community_cuid: 'c1' }));

    expect(router.reload).not.toHaveBeenCalledWith(expect.objectContaining({ only: ['cases', 'nextOffset'] }));
  });
});
