import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ModerationDecision, Report } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import UserReportsPage from './Index';

const inertia = vi.hoisted(() => ({ navigated: new Set<() => void>() }));

vi.mock('@inertiajs/react', () => ({
  router: {
    on: (_event: 'navigate', listener: () => void) => {
      inertia.navigated.add(listener);
      return () => inertia.navigated.delete(listener);
    },
  },
  Link: ({ children, href, preserveState: _state, ...props }: { children: React.ReactNode; href: string; preserveState?: boolean }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({
    props: { auth: { user: { cuid: 'u1' } }, instance: { operator: 'Example Ltd', contactEmail: 'help@example.com' } },
    url: '/user/reports',
  }),
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `?${new URLSearchParams(params).toString()}` : ''}`,
    writable: true,
  });
  Element.prototype.scrollIntoView = vi.fn();
  window.scrollTo = vi.fn();
});

afterEach(() => {
  vi.restoreAllMocks();
  window.history.replaceState(null, '', '/');
});

const atlas = { cuid: 'c1', slug: 'atlas', name: 'Atlas Garden' };

const report = (values: Partial<Report> = {}): Report => ({
  cuid: 'r1',
  community: atlas,
  item_kind: 'post',
  item_cuid: 'p1',
  reason: 'spam',
  text: 'The same link\nagain',
  good_faith: false,
  result: 'open',
  result_label: 'Open',
  result_text: null,
  item_url: '/the-post',
  created_at: new Date('2026-12-18T09:00:00Z'),
  ...values,
});

const decision = (values: Partial<ModerationDecision> = {}): ModerationDecision => ({
  cuid: 'd1',
  community: atlas,
  item_kind: 'post',
  item_cuid: 'p1',
  source: 'report',
  content_action: 'removed',
  member_removed: false,
  ground: 'policy_spam',
  note: 'Rule 3: no selling.',
  decided_at: new Date('2026-12-18T09:00:00Z'),
  statement: {
    decision: 'On December 18, 2026, the team of Atlas Garden removed your post "A loud post".',
    about: null,
    rule: 'It breaks: Spam. The content policy forbids spam.',
    origin: 'This started with a report of a member.',
    effect: 'Your post is removed everywhere on the platform, for good.',
    contest: 'If you think this is wrong, write to help@example.com.',
  },
  content_title: 'A loud post',
  content_copy: 'Buy **now**',
  content_copied_at: null,
  ...values,
});

function renderPage(props: Partial<Parameters<typeof UserReportsPage>[0]> = {}) {
  render(
    <AppDataProvider>
      <UserReportsPage view="sent" reports={[]} decisions={[]} nextOffset={null} {...props} />
      <Toaster />
    </AppDataProvider>,
  );
  return userEvent.setup();
}

const renderDecisions = (decisions: ModerationDecision[]) =>
  render(
    <AppDataProvider>
      <UserReportsPage view="decisions" reports={[]} decisions={decisions} nextOffset={null} />
    </AppDataProvider>,
  );

const page = <T,>(items: T[], nextOffset: number | null) => ({
  ok: true as const,
  message: '',
  data: {
    items,
    pagination: { limit: 20, offset: 20, previousOffset: 0, nextOffset, currentPage: 2, pageCount: 2, totalCount: 21 },
  },
});

describe('"Reports you sent" (#1394, design 6.3)', () => {
  it('shows each report with the words of the server, and the link only while the item can be read', async () => {
    renderPage({
      reports: [
        report(),
        report({ cuid: 'r2', result: 'kept_member_removed', result_label: 'Words of the server', item_url: null, text: null }),
        report({
          cuid: 'r3',
          result: 'not_decided',
          result_label: 'Not decided',
          result_text: 'The words of the server on how to contest.',
          item_url: null,
        }),
        report({ cuid: 'r4', item_url: null }),
        report({ cuid: 'r5', item_kind: 'event', item_url: '/the-event', result: 'removed', result_label: 'Removed' }),
      ],
    });

    expect(screen.getByRole('link', { name: 'Reports you sent' })).toHaveAttribute('aria-current', 'page');
    const rows = within(screen.getByRole('list', { name: 'Reports you sent' })).getAllByRole('listitem') as [
      HTMLElement,
      HTMLElement,
      HTMLElement,
      HTMLElement,
      HTMLElement,
    ];
    expect(within(rows[0]).getByRole('heading', { name: 'Post in Atlas Garden' })).toBeInTheDocument();
    expect(within(rows[0]).getByRole('link', { name: 'Open the post' })).toHaveAttribute('href', '/the-post');
    expect(rows[0]).toHaveTextContent('Reason: Spam');
    expect(within(rows[4]).getByRole('heading', { name: 'Event in Atlas Garden' })).toBeInTheDocument();
    expect(within(rows[4]).getByRole('link', { name: 'Open the event' })).toHaveAttribute('href', '/the-event');
    expect(within(rows[1]).getByText('Words of the server')).toBeInTheDocument();
    expect(within(rows[1]).queryByRole('link')).not.toBeInTheDocument();
    // Only an open report can be withdrawn
    expect(screen.getAllByRole('button', { name: /^Withdraw/ })).toHaveLength(2);
    // An open report on an item that the reader can no longer open
    expect(within(rows[3]).getByRole('button', { name: /^Withdraw/ })).toBeInTheDocument();
    expect(within(rows[3]).queryByText('Open the post')).not.toBeInTheDocument();
    // How to contest: the words of the server only (#1480)
    expect(rows[2]).toHaveTextContent('The words of the server on how to contest.');
    expect(document.body).not.toHaveTextContent('help@example.com');
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('asks before a withdraw, takes the row away and moves the focus to the next one', async () => {
    const withdraw = vi
      .spyOn(knowiiApiClient.communities.reports, 'withdraw')
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    const user = renderPage({ reports: [report(), report({ cuid: 'r2', result: 'kept', result_label: 'Kept' })] });

    await user.click(screen.getByRole('button', { name: 'Withdraw your report: Post in Atlas Garden' }));
    const dialog = await screen.findByRole('dialog', { name: 'Withdraw your report?' });
    expect(withdraw).not.toHaveBeenCalled();
    await user.click(within(dialog).getByRole('button', { name: 'Withdraw' }));

    await waitFor(() => expect(document.getElementById('report-r2')).toHaveFocus());
    expect(withdraw).toHaveBeenCalledExactlyOnceWith('c1', 'r1');
    expect(document.getElementById('report-r1')).toBeNull();
    expect(screen.getByText('Report withdrawn')).toBeInTheDocument();
  });

  const refuse = (status: number, message: string) =>
    vi.spyOn(knowiiApiClient.communities.reports, 'withdraw').mockResolvedValue({ ok: false, status, message, errors: {} });
  const withdrawFirst = async (user: ReturnType<typeof userEvent.setup>) => {
    await user.click(screen.getAllByRole('button', { name: /^Withdraw/ })[0] as HTMLElement);
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Withdraw' }));
  };

  it('shows the new state of a report that was decided before the withdraw, and says why', async () => {
    refuse(422, 'This report is closed.');
    const decided = report({ result: 'kept', result_label: 'Kept' });
    const list = vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue(page([decided], null));
    const user = renderPage({ reports: [report(), report({ cuid: 'r2' })] });

    await withdrawFirst(user);

    expect(await screen.findByText('This report is closed.')).toBeInTheDocument();
    const row = document.getElementById('report-r1') as HTMLElement;
    expect(within(row).getByText('Kept')).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /^Withdraw/ })).not.toBeInTheDocument();
    // The button that opened the question is gone: the row gets the focus
    await waitFor(() => expect(row).toHaveFocus());
    expect(list).toHaveBeenCalledExactlyOnceWith(20, 0);
    expect(document.getElementById('report-r2')).not.toBeNull();
  });

  it('reads the part of a long list that holds the refused report', async () => {
    refuse(422, 'This report is closed.');
    const last = report({ cuid: 'r30' });
    const list = vi
      .spyOn(knowiiApiClient.users.reports, 'list')
      .mockResolvedValue(page([{ ...last, result: 'kept', result_label: 'Kept' }], null));
    const others = Array.from({ length: 30 }, (_, index) => report({ cuid: `r${index}`, result: 'removed', result_label: 'Removed' }));
    const user = renderPage({ reports: [...others, last] });

    await withdrawFirst(user);

    await waitFor(() => expect(document.getElementById('report-r30')).toHaveTextContent('Kept'));
    expect(list).toHaveBeenCalledExactlyOnceWith(20, 20);
    expect(within(screen.getByRole('list', { name: 'Reports you sent' })).getAllByRole('listitem')).toHaveLength(31);
  });

  it('takes away a report that is no longer in the list of the server', async () => {
    refuse(404, 'Report not found.');
    vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue(page([report({ cuid: 'r2' })], null));
    const user = renderPage({ reports: [report(), report({ cuid: 'r2' })] });

    await withdrawFirst(user);

    expect(await screen.findByText('Report not found.')).toBeInTheDocument();
    expect(document.getElementById('report-r1')).toBeNull();
    await waitFor(() => expect(document.getElementById('report-r2')).toHaveFocus());
  });

  it.each([
    ['the list does not load', 404, null],
    ['the list still holds the report', 404, [report()]],
    ['the part that was read does not hold the report', 422, [report({ cuid: 'r9' })]],
    ['the report is still open', 403, [report()]],
  ])('keeps the row and the question, with the reason, when %s (%i)', async (_case, status, items) => {
    refuse(status, 'Not now.');
    vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue(
      items === null ? { ok: false, status: 500, message: 'No list', errors: {} } : page(items, null),
    );
    const user = renderPage({ reports: [report(), report({ cuid: 'r2' })] });

    await withdrawFirst(user);

    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not now.');
    expect(document.getElementById('report-r1')).toHaveTextContent('Open');
    // The button that asked is still there: it gets the focus back
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(screen.getAllByRole('button', { name: /^Withdraw/ })[0]).toHaveFocus());
  });

  it('shows the new state of the other rows that the answer holds', async () => {
    refuse(422, 'This report is closed.');
    vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue(
      page([report({ result: 'kept', result_label: 'Kept' }), report({ cuid: 'r2', result: 'removed', result_label: 'Removed' })], null),
    );
    const user = renderPage({ reports: [report(), report({ cuid: 'r2' })] });

    await withdrawFirst(user);

    await waitFor(() => expect(document.getElementById('report-r2')).toHaveTextContent('Removed'));
  });

  it('keeps the row and reads nothing when the server fails', async () => {
    refuse(500, 'Your report was not withdrawn. Try again.');
    const list = vi.spyOn(knowiiApiClient.users.reports, 'list');
    const user = renderPage({ reports: [report()] });

    await withdrawFirst(user);

    expect(await screen.findByText('Your report was not withdrawn. Try again.')).toBeInTheDocument();
    expect(list).not.toHaveBeenCalled();
    expect(document.getElementById('report-r1')).toHaveTextContent('Open');
  });

  it('keeps the row when the server refuses the withdraw and the list does not load', async () => {
    vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue({ ok: false, status: 500, message: 'No list', errors: {} });
    vi.spyOn(knowiiApiClient.communities.reports, 'withdraw').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'This report is closed.',
      errors: {},
    });
    const user = renderPage({ reports: [report()] });

    await user.click(screen.getByRole('button', { name: /^Withdraw/ }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Withdraw' }));

    expect(await screen.findByText('This report is closed.')).toBeInTheDocument();
    expect(document.getElementById('report-r1')).not.toBeNull();
  });

  it('loads more, and the focus goes to the first new row', async () => {
    const list = vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue(page([report(), report({ cuid: 'r9' })], null));
    const user = renderPage({ reports: [report()], nextOffset: 20 });

    await user.click(screen.getByRole('button', { name: 'Load more' }));

    await waitFor(() => expect(document.getElementById('report-r9')).toHaveFocus());
    expect(list).toHaveBeenCalledExactlyOnceWith(20, 20);
    expect(screen.getAllByRole('heading', { level: 2 })).toHaveLength(2);
    expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument();
  });

  it('loads the next rows one place earlier after a withdraw, so that no report is missed', async () => {
    vi.spyOn(knowiiApiClient.communities.reports, 'withdraw').mockResolvedValue({ ok: true, message: '', data: undefined });
    const list = vi.spyOn(knowiiApiClient.users.reports, 'list').mockResolvedValue(page([report({ cuid: 'r9' })], null));
    const user = renderPage({ reports: [report(), report({ cuid: 'r2', result: 'kept', result_label: 'Kept' })], nextOffset: 20 });

    await user.click(screen.getByRole('button', { name: /^Withdraw/ }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Withdraw' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await user.click(screen.getByRole('button', { name: 'Load more' }));

    await waitFor(() => expect(document.getElementById('report-r9')).toHaveFocus());
    expect(list).toHaveBeenCalledExactlyOnceWith(20, 19);
  });

  it('says when there is nothing', () => {
    renderPage();
    expect(screen.getByText('You have not reported anything.')).toBeInTheDocument();
  });
});

describe('"Decisions about your content" (#1394, design 6.3 and 11.3)', () => {
  it('shows the statement of the server, the note, and the copy as plain text', async () => {
    renderPage({ view: 'decisions', decisions: [decision()] });

    const row = within(screen.getByRole('list', { name: 'Decisions about your content' })).getByRole('listitem');
    for (const words of Object.values(decision().statement).filter((words) => words !== null)) {
      expect(row).toHaveTextContent(words);
    }
    expect(row).toHaveTextContent('Note of the team: Rule 3: no selling.');
    expect(within(row).getByRole('heading', { name: 'What was removed' })).toBeInTheDocument();
    expect(within(row).getByText('Buy **now**')).toBeInTheDocument();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('gives the note of the team a direction of its own (#1480)', () => {
    renderPage({ view: 'decisions', decisions: [decision()] });

    expect(screen.getByText('Rule 3: no selling.')).toHaveAttribute('dir', 'auto');
  });

  it('never says "removed" over a content that the team kept, and says which content the decision was about (#1480)', () => {
    const about = 'The decision is about your post. You find its copy in "Your reports".';
    renderPage({
      view: 'decisions',
      decisions: [decision({ content_action: 'kept', member_removed: true, statement: { ...decision().statement, about } })],
    });

    expect(screen.getByText(about)).toBeInTheDocument();

    expect(screen.getByRole('heading', { name: 'What the decision was about' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'What was removed' })).not.toBeInTheDocument();
  });

  it('gives the focus to the decision of the link "See why"', () => {
    window.location.hash = '#decision-d2';
    renderPage({ view: 'decisions', decisions: [decision(), decision({ cuid: 'd2' })] });

    expect(document.getElementById('decision-d2')).toHaveFocus();
  });

  it('shows the focused decision again once the router restored the scroll position (Back and Forward)', async () => {
    window.location.hash = '#decision-d2';
    renderPage({ view: 'decisions', decisions: [decision(), decision({ cuid: 'd2' })] });
    const scroll = vi.mocked((document.getElementById('decision-d2') as HTMLElement).scrollIntoView);
    scroll.mockClear();
    const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));

    // The router restores the position in the next frame after its event: the decision comes after it, in the same frame
    const order: string[] = [];
    vi.mocked(window.scrollTo).mockImplementationOnce(() => void order.push('stopped'));
    scroll.mockImplementationOnce(() => void order.push('decision'));
    requestAnimationFrame(() => order.push('restored'));
    inertia.navigated.forEach((listener) => listener());
    await frame();
    expect(order).toEqual(['restored', 'stopped', 'decision']);
    expect(scroll).toHaveBeenCalledExactlyOnceWith({ block: 'nearest', behavior: 'instant' });

    // Once only: a later event does not move the page
    inertia.navigated.forEach((listener) => listener());
    await frame();
    expect(scroll).toHaveBeenCalledOnce();
  });

  it.each([
    ['sent', '?report=r2', '', 'report-r2'],
    ['decisions', '?decision=d2&view=decisions', '', 'decision-d2'],
    ['sent', '?report=r1', '#report-r2', 'report-r2'],
  ] as const)(
    'gives the focus on "%s" to the row of the address %s%s, also when the sign-in lost the hash (#1480)',
    (view, query, hash, id) => {
      window.history.replaceState(null, '', `/user/reports${query}${hash}`);
      renderPage({ view, reports: [report(), report({ cuid: 'r2' })], decisions: [decision(), decision({ cuid: 'd2' })] });

      expect(document.getElementById(id)).toHaveFocus();
    },
  );

  it('moves no focus for a row that is not in the list, or for the other list (#1480)', () => {
    window.history.replaceState(null, '', '/user/reports?report=gone&decision=r1');
    renderPage({ reports: [report()] });

    expect(document.body).toHaveFocus();
  });

  it('leaves room around a decision that comes into view', () => {
    renderPage({ view: 'decisions', decisions: [decision()] });

    expect(document.getElementById('decision-d1')).toHaveClass('scroll-mt-24', 'scroll-mb-4');
  });

  it('stops listening to the router when the reader leaves the page, also before the next frame', () => {
    window.location.hash = '#decision-d1';
    const decisions = [decision()];
    const { unmount } = renderDecisions(decisions);
    expect(inertia.navigated.size).toBe(1);
    unmount();
    expect(inertia.navigated.size).toBe(0);

    const cancel = vi.spyOn(window, 'cancelAnimationFrame');
    const request = vi.spyOn(window, 'requestAnimationFrame').mockReturnValue(4321);
    const again = renderDecisions(decisions);
    inertia.navigated.forEach((listener) => listener());
    expect(request).toHaveBeenCalled();
    again.unmount();
    expect(cancel).toHaveBeenCalledWith(4321);
  });

  it('does not move the page when the focus went to another place', async () => {
    window.location.hash = '#decision-d2';
    renderPage({ view: 'decisions', decisions: [decision(), decision({ cuid: 'd2' })] });
    const scroll = vi.mocked((document.getElementById('decision-d2') as HTMLElement).scrollIntoView);
    scroll.mockClear();

    screen.getByRole('link', { name: 'Reports you sent' }).focus();
    inertia.navigated.forEach((listener) => listener());
    await new Promise((resolve) => requestAnimationFrame(resolve));

    expect(scroll).not.toHaveBeenCalled();
  });

  it('says when there is nothing', () => {
    renderPage({ view: 'decisions' });
    expect(screen.getByText('No decision about your content.')).toBeInTheDocument();
  });
});
