import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { Community, ModerationCase } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, MODERATION_GROUND_LABELS } from '@knowii/common';
import { fakeEcho } from '@/test-utils/fake-echo';
import { sentenceText } from '@/test-utils/sentence-text';
import ModerationShowPage from './Show';

const layout = vi.hoisted(() => ({ title: '', breadcrumb: [] as Array<{ label: string; href?: string }> }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => undefined },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/community/atlas/reports/m1' }),
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({
    props: { auth: { user: { cuid: 'u1', show_online_status: true } }, instance: { contactEmail: 'help@example.com' } },
  }),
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

const ana = { cuid: 'u2', name: 'Ana Admin', username: 'ana', avatar_url: null };

const current = { is_marker: false, title: 'A loud post', copy: 'Buy now', changed: false, url: '/the-post', replies_count: 0 };

const openCase: ModerationCase = {
  cuid: 'm1',
  item_kind: 'post',
  item_cuid: 'p1',
  source: 'report',
  status: 'open',
  space: { cuid: 's1', slug: 'general', name: 'General' },
  author: { cuid: 'u9', name: 'Bruno Author', username: 'bruno', avatar_url: null },
  content_title: 'A loud post',
  excerpt: 'Buy now',
  reports_count: 2,
  reasons: ['spam', 'other'],
  result: 'Open',
  content_action: null,
  member_removed: false,
  ground: null,
  note: null,
  decided_by: null,
  decided_at: null,
  closed_at: null,
  created_at: new Date('2026-12-18T09:00:00Z'),
  content_copy: 'Buy now\nat a link',
  content_copied_at: new Date('2026-12-18T09:00:00Z'),
  current,
  reports: [
    {
      cuid: 'r1',
      reporter: { cuid: 'u1', name: 'Mo Moderator', username: 'mo', avatar_url: null },
      reason: 'spam',
      text: null,
      good_faith: false,
      created_at: new Date('2026-12-18T09:00:00Z'),
      is_mine: true,
    },
    {
      cuid: 'r2',
      reporter: null,
      reason: 'other',
      text: 'It sells a scam',
      good_faith: false,
      created_at: new Date('2026-12-19T09:00:00Z'),
      is_mine: false,
    },
  ],
  earlier_decisions: [],
  held: false,
  can_remove_member: false,
  next_case_cuid: 'm2',
};

async function expectNoAxeViolations() {
  expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
}

function page(moderationCase: ModerationCase) {
  return (
    <AppDataProvider>
      <ModerationShowPage community={community} spaceGroups={[]} moderationCase={moderationCase} />
    </AppDataProvider>
  );
}

function renderPage(moderationCase: ModerationCase) {
  return render(page(moderationCase));
}

// A date of another year is written with its year
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-20T12:00:00Z') });
});
afterEach(() => {
  vi.useRealTimers();
});

describe('the page of a report (#1394, design 6.4 points 5 to 9)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    vi.mocked(router.reload).mockClear();
  });

  it('names a removal that the team found a decision, with the copy of that day and no report', async () => {
    renderPage({
      ...openCase,
      source: 'team',
      status: 'decided',
      result: 'Removed',
      content_action: 'removed',
      ground: 'policy_spam',
      note: 'The same link in every space',
      decided_by: ana,
      decided_at: new Date('2026-12-18T09:00:00Z'),
      closed_at: new Date('2026-12-18T09:00:00Z'),
      current: null,
      reports: [],
      reports_count: 0,
      reasons: [],
      next_case_cuid: null,
    });

    expect(screen.getByRole('heading', { level: 1, name: 'Decision on a post by Bruno Author' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'The content' })).toHaveTextContent('As it was on Dec 18, 2026');
    expect(screen.getByRole('region', { name: 'Reports' })).toHaveTextContent('The team found it.');
    expect(screen.getByText(sentenceText('Decided by Ana Admin on Dec 18, 2026: Removed.'))).toBeInTheDocument();
    await expectNoAxeViolations();
  });

  it('keeps the direction of the name of the author in the heading and in the title of the browser', () => {
    renderPage({ ...openCase, author: { cuid: 'u9', name: 'דוד בן', username: 'david', avatar_url: null } });

    expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('Report on a post by \u2068דוד בן\u2069');
    expect(layout.title).toBe('Report on a post by \u2068דוד בן\u2069, Fri 18 Dec, 09:00 - Atlas Garden');
  });

  it('shows the content as reported, the reports with who sent them, and the form; one h1 and an h2 per part', async () => {
    const { container } = renderPage(openCase);

    // Two reports on two posts of one person: the day and the hour tell the tabs apart (#1580)
    expect(layout.title).toBe('Report on a post by Bruno Author, Fri 18 Dec, 09:00 - Atlas Garden');
    expect(layout.breadcrumb.map((item) => item.label)).toEqual(['Atlas Garden', 'Reports', 'Report on a post by Bruno Author']);
    expect(screen.getAllByRole('heading', { level: 1 }).map((heading) => heading.textContent)).toEqual([
      'Report on a post by Bruno Author',
    ]);
    // The headings of the page, after the one of the online members of the navigation
    expect(
      within(screen.getByRole('main'))
        .getAllByRole('heading', { level: 2 })
        .map((heading) => heading.textContent)
        .filter((text) => !text?.startsWith('Online now')),
    ).toEqual(['The content', 'Reports', 'Your decision']);

    const content = screen.getByRole('region', { name: 'The content' });
    expect(content).toHaveTextContent('As reported on Dec 18, 2026');
    expect(content).toHaveTextContent('A loud post');
    expect(content).toHaveTextContent('Buy now at a link');
    expect(within(content).queryByText('Changed since the report')).not.toBeInTheDocument();

    const reports = within(screen.getByRole('region', { name: 'Reports' })).getAllByRole('listitem');
    expect(within(reports[0]!).getByRole('link', { name: 'Mo Moderator' })).toHaveAttribute('href', '/members.show/atlas/mo');
    expect(within(reports[0]!).getByRole('link', { name: 'Mo Moderator' })).toHaveClass('min-w-0', 'wrap-anywhere');
    expect(reports[0]).toHaveTextContent('Spam');
    expect(reports[0]).toHaveTextContent('You reported this');
    // The name has a tall touch area on a small screen: the words of the line are at its middle
    expect(within(reports[0]!).getByRole('link', { name: 'Mo Moderator' }).closest('p')).toHaveClass('items-center');
    expect(reports[1]).toHaveTextContent('Deleted member');
    expect(reports[1]).toHaveTextContent('Something else');
    expect(reports[1]).toHaveTextContent('It sells a scam');
    expect(reports[1]).not.toHaveTextContent('You reported this');

    expect(screen.getByRole('group', { name: 'What do you do?' })).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('says that the item changed since the report, with a link to the current version', async () => {
    renderPage({ ...openCase, current: { ...current, changed: true } });

    const content = screen.getByRole('region', { name: 'The content' });
    expect(content).toHaveTextContent('Changed since the report');
    expect(within(content).getByRole('link', { name: 'Open the current version' })).toHaveAttribute('href', '/the-post');
    await expectNoAxeViolations();
  });

  it('names an event with its article, and links to its page: the copy leaves out the meeting link and the place', async () => {
    const event = { ...openCase, item_kind: 'event' as const, content_title: 'A free seminar' };
    const { unmount } = renderPage(event);

    expect(screen.getByRole('heading', { level: 1, name: 'Report on an event by Bruno Author' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the event' })).toHaveAttribute('href', '/the-post');
    expect(screen.getByRole('radio', { name: 'Remove the event' })).toBeInTheDocument();
    await expectNoAxeViolations();
    unmount();

    // One link only once the event changed
    const changed = renderPage({ ...event, current: { ...current, changed: true } });
    expect(screen.getByRole('link', { name: 'Open the current version' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Open the event' })).toBeNull();
    changed.unmount();

    // A draft has no address for a moderator, and the other kinds have no such link
    const draft = renderPage({ ...event, current: { ...current, title: null, copy: null, url: null } });
    expect(screen.queryByRole('link', { name: 'Open the event' })).toBeNull();
    expect(screen.getByRole('radio', { name: 'Keep it' })).toBeInTheDocument();
    draft.unmount();
    const post = renderPage(openCase);
    expect(screen.queryByRole('link', { name: 'Open the event' })).toBeNull();
    post.unmount();

    // A closed case has no link
    renderPage({ ...event, status: 'decided', content_action: 'kept', decided_at: new Date('2026-12-20T09:00:00Z') });
    expect(screen.queryByRole('radio', { name: 'Keep it' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Open the event' })).toBeNull();
  });

  it('gives no link to a direct message that changed since the report: only its participants open a conversation', () => {
    renderPage({
      ...openCase,
      item_kind: 'direct_message',
      space: null,
      content_title: null,
      current: { ...current, title: null, changed: true, url: null, replies_count: null },
    });

    const content = screen.getByRole('region', { name: 'The content' });
    expect(content).toHaveTextContent('Changed since the report');
    expect(within(content).queryByRole('link')).toBeNull();
  });

  it('labels the message of a direct message case', async () => {
    renderPage({ ...openCase, item_kind: 'direct_message', space: null, content_title: null });

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Report on a direct message by Bruno Author');
    expect(screen.getByRole('region', { name: 'The content' })).toHaveTextContent('Reported message');
    await expectNoAxeViolations();
  });

  it('says that the operator holds a case with no report left', async () => {
    renderPage({ ...openCase, held: true, reports: [], reports_count: 0, reasons: [] });

    expect(screen.getByRole('region', { name: 'Reports' })).toHaveTextContent('No report is left. The operator holds this case.');
    await expectNoAxeViolations();
  });

  it('gives the profile of a person who left the form with "Keep it" only, and no "no longer there"', async () => {
    renderPage({ ...openCase, item_kind: 'profile', space: null, content_title: null, current: null });

    expect(screen.getByText('Bruno Author is no longer a member of this community.')).toBeInTheDocument();
    expect(screen.getAllByRole('radio').map((radio) => radio.closest('label')?.textContent)).toEqual(['Keep it']);
    expect(screen.queryByText(/is no longer there/)).not.toBeInTheDocument();
    await expectNoAxeViolations();
  });

  it('gives the profile of a deleted account the "no longer there" line and no form', () => {
    renderPage({ ...openCase, item_kind: 'profile', space: null, content_title: null, current: null, author: null });

    expect(screen.getByText('This profile is no longer there. The report closes by itself.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Save decision' })).not.toBeInTheDocument();
  });

  it('shows no form when the item is gone, and says that the report closes by itself', async () => {
    const { container } = renderPage({ ...openCase, current: null });

    expect(screen.getByText('This post is no longer there. The report closes by itself.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Save decision' })).not.toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('shows the earlier decisions on the item, in the words of the server', async () => {
    renderPage({
      ...openCase,
      earlier_decisions: [
        {
          cuid: 'm0',
          result: 'Kept',
          content_action: 'kept',
          member_removed: true,
          ground: 'policy_harassment',
          note: 'It insults a member',
          decided_by: ana,
          decided_at: new Date('2026-12-10T09:00:00Z'),
        },
      ],
    });

    const earlier = screen.getByRole('region', { name: 'Earlier decisions on this item' });
    expect(earlier).toHaveTextContent('Kept. Decided by Ana Admin on Dec 10, 2026.');
    expect(within(earlier).getByText('Ana Admin')).toHaveAttribute('dir', 'auto');
    expect(within(earlier).getByText(`Rule: ${MODERATION_GROUND_LABELS.policy_harassment}`)).toBeInTheDocument();
    expect(within(earlier).getByText('It insults a member')).toHaveAttribute('dir', 'auto');
    // The open case has no decision of its own
    expect(screen.getAllByText(/^Rule: /)).toHaveLength(1);
    await expectNoAxeViolations();
  });

  it('shows a closed case with its state line and the next open report, and no form', async () => {
    renderPage({
      ...openCase,
      status: 'decided',
      result: 'Removed',
      content_action: 'removed',
      ground: 'policy_spam',
      note: 'The same link\nin every space',
      decided_by: ana,
      decided_at: new Date('2026-12-20T09:00:00Z'),
      closed_at: new Date('2026-12-20T09:00:00Z'),
    });

    const state = screen.getByText(sentenceText('Decided by Ana Admin on Dec 20, 2026: Removed.'));
    expect(state.closest('p')).toHaveClass('wrap-anywhere');
    expect(screen.getByText('Ana Admin')).toHaveAttribute('dir', 'auto');
    const rule = screen.getByText(`Rule: ${MODERATION_GROUND_LABELS.policy_spam}`);
    const note = screen.getByText(sentenceText('Note to the author: The same link\nin every space'));
    // The whole note, with its lines
    expect(note).toHaveClass('whitespace-pre-wrap');
    // The decision reads in one go: who, the rule, the note
    expect(state.compareDocumentPosition(rule)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(rule.compareDocumentPosition(note)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(screen.getByRole('link', { name: 'Next open report' })).toHaveAttribute('href', '/moderation-cases.show/atlas/m2');
    expect(screen.queryByRole('group', { name: 'What do you do?' })).not.toBeInTheDocument();
    await expectNoAxeViolations();
  });

  it('after the save, puts the focus on the state line, offers the next open report and loads the count again', async () => {
    vi.spyOn(knowiiApiClient.communities.moderationCases, 'decide').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        ...openCase,
        status: 'decided',
        result: 'Kept',
        content_action: 'kept',
        decided_by: ana,
        decided_at: new Date('2026-12-20T09:00:00Z'),
        closed_at: new Date('2026-12-20T09:00:00Z'),
      },
    });
    renderPage(openCase);

    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    const state = (await screen.findByText(sentenceText('Decided by Ana Admin on Dec 20, 2026: Kept.'))).closest('p');
    await waitFor(() => expect(state).toHaveFocus());
    expect(screen.getByRole('link', { name: 'Next open report' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Save decision' })).not.toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledWith({ only: ['community'] });
    await expectNoAxeViolations();
  });

  it.each([
    [409, 'Ana Admin decided already: Kept.'],
    [422, 'This post is no longer there.'],
  ])('shows the answer %i of the server as an alert and loads the case again', async (status, message) => {
    vi.spyOn(knowiiApiClient.communities.moderationCases, 'decide').mockResolvedValue({ ok: false, status, message, errors: {} });
    renderPage(openCase);

    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    // One alert, next to "Save decision" while the case is open
    expect(await screen.findByRole('alert')).toHaveTextContent(message);
    expect(within(screen.getByRole('region', { name: 'Your decision' })).getByRole('alert')).toHaveTextContent(message);
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['moderationCase', 'community'] }));
    await expectNoAxeViolations();
  });

  it.each([
    [
      'decided',
      {
        status: 'decided' as const,
        result: 'Kept',
        content_action: 'kept' as const,
        decided_by: ana,
        decided_at: new Date('2026-12-20T09:00:00Z'),
      },
    ],
    ['gone', { current: null }],
  ])('says the answer at the top once the form is gone: the case is %s, and the focus is there', async (_state, changes) => {
    const message = 'The answer of the server.';
    vi.spyOn(knowiiApiClient.communities.moderationCases, 'decide').mockResolvedValue({ ok: false, status: 409, message, errors: {} });
    const { rerender } = renderPage(openCase);
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    await screen.findByRole('alert');

    // The page loads the case again
    rerender(page({ ...openCase, ...changes }));
    const { onSuccess } = vi.mocked(router.reload).mock.lastCall?.[0] as { onSuccess: () => void };
    act(() => onSuccess());

    expect(screen.queryByRole('button', { name: 'Save decision' })).not.toBeInTheDocument();
    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent(message);
    // It holds the name of a person: a long one breaks
    expect(alert).toHaveClass('wrap-anywhere');
    await waitFor(() => expect(alert).toHaveFocus());
  });

  describe('the window of a direct message (design 5.3)', () => {
    const bruno = { cuid: 'u9', name: 'Bruno Author', username: 'bruno', avatar_url: null };
    const directMessage: ModerationCase = {
      ...openCase,
      item_kind: 'direct_message',
      space: null,
      content_title: null,
      context: [
        { kind: 'message', author: bruno, body: 'First line', is_deleted: false, created_at: new Date('2026-12-17T09:00:00Z') },
        { kind: 'other', author: null, body: null, is_deleted: false, created_at: null },
        { kind: 'message', author: bruno, body: null, is_deleted: true, created_at: new Date('2026-12-18T08:00:00Z') },
      ],
    };

    it('shows the earlier messages in their order, with one line for the other participants', async () => {
      renderPage(directMessage);

      const lines = within(screen.getByRole('list', { name: 'Earlier messages in this conversation' })).getAllByRole('listitem');
      expect(lines.map((line) => line.textContent)).toEqual([
        'Bruno AuthorDec 17, 2026First line',
        'A message of another participant',
        'Bruno AuthorDec 18, 2026This message was deleted.',
      ]);
      expect(within(lines[0]!).getByText('Bruno Author')).toHaveClass('min-w-0', 'wrap-anywhere');
      await expectNoAxeViolations();
    });

    it('does not show for a closed case, nor without an earlier message', () => {
      const { unmount } = renderPage({ ...directMessage, status: 'decided', result: 'Kept' });
      expect(screen.queryByText('Earlier messages in this conversation')).not.toBeInTheDocument();
      unmount();

      renderPage({ ...directMessage, context: [] });
      expect(screen.queryByText('Earlier messages in this conversation')).not.toBeInTheDocument();
    });
  });
});
