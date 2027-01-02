import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Notification } from '@knowii/common';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { makeNotification, page, spyOnNotificationApi } from '@/test-utils/notifications';
import { NotificationBell } from './NotificationBell';
import { NOTIFICATION_DEBOUNCE_MS, NotificationsProvider } from './NotificationsProvider';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: { communityCount: 1 }, url: '/' }),
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params: Record<string, string>) => `/${name}?${new URLSearchParams(params).toString()}`,
}));

/**
 * A line about a report or a decision on it (#1480): level 0, no author, no space, the words of the server
 */
function decisionLine(cuid: string, changes: Partial<Notification>): Notification {
  return makeNotification(cuid, {
    kind: 'moderation_decision',
    level: 0,
    reason: 'decision_about_you',
    message: 'Your post in Knowii was removed',
    actor: null,
    actors: [],
    title: null,
    excerpt: '',
    space: null,
    target: { ...makeNotification('target').target, post_slug: null, post_cuid: null, comment_cuid: null, decision_cuid: `d-${cuid}` },
    ...changes,
  });
}

const result = (cuid: string) =>
  decisionLine(cuid, {
    kind: 'report_result',
    reason: 'sent_report',
    message: 'Your report on a post in Knowii was handled: kept',
    target: { ...decisionLine(cuid, {}).target, decision_cuid: null, report_cuid: `r-${cuid}` },
  });

/**
 * A line about a new report, for a person who may decide on it: level 1
 */
const newReport = (cuid: string) =>
  decisionLine(cuid, {
    kind: 'report_new',
    level: 1,
    reason: 'moderates_community',
    message: 'Report: Spam in Open discussion',
    target: { ...decisionLine(cuid, {}).target, decision_cuid: null, moderation_case_cuid: `m-${cuid}` },
  });

function renderBell() {
  return render(
    <NotificationsProvider userCuid="u1">
      <NotificationBell />
    </NotificationsProvider>,
  );
}

const panel = () => screen.getByRole('region', { name: 'Notifications' });
const lineOf = (text: string) => within(panel()).getByText(text).closest('li') as HTMLElement;

describe('the lines about a decision on a report (#1480)', () => {
  beforeEach(() => {
    spyOnNotificationApi().list.mockResolvedValue(page([decisionLine('a', {}), result('b')]));
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  async function openPanel() {
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));
    await within(panel()).findByText('Your post in Knowii was removed');
    return user;
  }

  it('shows the words of the server, each a link to its row on "Your reports", with a flag and no name', async () => {
    await openPanel();

    expect(within(panel()).getByRole('link', { name: /Your post in Knowii was removed/ })).toHaveAttribute(
      'href',
      '/user-reports.index?decision=d-a&view=decisions#decision-d-a',
    );
    expect(within(panel()).getByRole('link', { name: /Your report on a post in Knowii was handled: kept/ })).toHaveAttribute(
      'href',
      '/user-reports.index?report=r-b#report-r-b',
    );
    for (const text of ['Your post in Knowii was removed', 'Your report on a post in Knowii was handled: kept']) {
      expect(lineOf(text).querySelector('[data-line-icon="report"]')).toHaveAttribute('aria-hidden', 'true');
      expect(lineOf(text)).not.toHaveTextContent('Deleted member');
      expect(within(lineOf(text)).getByRole('button', { name: `Done: ${text}` })).toBeInTheDocument();
    }
  });

  it('gives the reason, and offers no mute and no setting: no choice turns them off', async () => {
    const user = await openPanel();
    const text = 'Your post in Knowii was removed';
    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));

    expect(screen.queryByRole('menuitem', { name: /Mute/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(lineOf(text)).toHaveTextContent('The team of Knowii decided about your content or your membership.');
    expect(within(lineOf(text)).queryByRole('link', { name: /settings/ })).not.toBeInTheDocument();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });
});

describe('the line about a new report, for the people who decide (#1480)', () => {
  const text = 'Report: Spam in Open discussion';
  beforeEach(() => {
    spyOnNotificationApi().list.mockResolvedValue(page([newReport('a')]));
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('opens the case, shows a flag and no name, says why, and offers no mute and no setting', async () => {
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));
    await within(panel()).findByText(text);

    expect(within(panel()).getByRole('link', { name: new RegExp(text) })).toHaveAttribute(
      'href',
      '/moderation-cases.show?communitySlug=knowii&moderationCase=m-a',
    );
    expect(lineOf(text).querySelector('[data-line-icon="report"]')).toHaveAttribute('aria-hidden', 'true');
    expect(lineOf(text)).not.toHaveTextContent('Deleted member');
    expect(within(lineOf(text)).getByRole('button', { name: `Done: ${text}` })).toBeInTheDocument();

    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));
    expect(screen.queryByRole('menuitem', { name: /Mute/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(lineOf(text)).toHaveTextContent('You moderate Knowii.');
    expect(within(lineOf(text)).queryByRole('link', { name: /settings/ })).not.toBeInTheDocument();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });
});

describe('the arrival of a line about a decision on a report (#1480)', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('is said in the live region, and shows no pop-up', async () => {
    const api = spyOnNotificationApi();
    renderBell();
    api.list.mockResolvedValue(page([decisionLine('new', {})]));
    emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'new', community_cuid: 'c1' });
    await act(async () => {
      await vi.advanceTimersByTimeAsync(NOTIFICATION_DEBOUNCE_MS + 1000);
    });

    expect(screen.getByText('Your post in Knowii was removed').closest('[aria-live="polite"]')).not.toBeNull();
    expect(screen.queryByTestId('notification-popup')).not.toBeInTheDocument();
  });
});

describe('the line about a full storage, for the people who manage the community (#1909)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('shows the words of the server with a link to the page "Storage", names nobody, and has no setting', async () => {
    const text = 'Knowii has almost no room for new files';
    spyOnNotificationApi().list.mockResolvedValue(
      page([
        decisionLine('a', {
          kind: 'storage',
          reason: 'manages_community',
          message: text,
          target: { ...decisionLine('a', {}).target, decision_cuid: null, storage_alert_cuid: 's1' },
        }),
      ]),
    );
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));

    expect(await within(panel()).findByRole('link', { name: new RegExp(text) })).toHaveAttribute(
      'href',
      '/communities.storage?communitySlug=knowii',
    );
    expect(lineOf(text).querySelector('[data-line-icon="storage"]')).toHaveAttribute('aria-hidden', 'true');
    expect(lineOf(text)).not.toHaveTextContent('Deleted member');
    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));
    expect(screen.queryByRole('menuitem', { name: /Mute/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(lineOf(text)).toHaveTextContent('You are the owner or an admin of Knowii.');
    expect(within(lineOf(text)).queryByRole('link', { name: /settings/ })).not.toBeInTheDocument();
  });
});

describe('the line about a full community, for the people who manage it (#1910)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('shows the line about a kept place with the picture of who keeps it, or with a mark when it names nobody (#2064)', async () => {
    const target = { ...decisionLine('a', {}).target, decision_cuid: null, program_slug: 'basics', cohort_slug: 'january' };
    const line = { kind: 'cohort_place', level: 1, reason: 'has_place', target } as const;
    const ben = { cuid: 'u1', name: 'Ben', username: 'ben', avatar_url: null };
    spyOnNotificationApi().list.mockResolvedValue(
      page([
        decisionLine('a', { ...line, message: 'A host keeps a place for you in January' }),
        decisionLine('b', { ...line, message: 'Ben keeps a place for you in February', actor: ben, actors: [ben] }),
      ]),
    );
    renderBell();
    await userEvent.click(screen.getByRole('button', { name: /^Notifications/ }));

    expect(await within(panel()).findByRole('link', { name: /A host keeps a place for you in January/ })).toHaveAttribute(
      'href',
      '/programs.cohort?communitySlug=knowii&programSlug=basics&cohortSlug=january',
    );
    expect(lineOf('A host keeps a place for you in January').querySelector('[data-line-icon="members"]')).not.toBeNull();
    expect(lineOf('Ben keeps a place for you in February').querySelector('[data-line-icon]')).toBeNull();
  });

  it('shows the words of the server with a link to the page "Plan", names nobody, and leads to the setting of its email', async () => {
    const text = 'Knowii has 400 of 500 members. Nothing changes until the last place is taken.';
    spyOnNotificationApi().list.mockResolvedValue(
      page([
        decisionLine('a', {
          kind: 'member_places',
          level: 1,
          reason: 'manages_community',
          message: text,
          target: { ...decisionLine('a', {}).target, decision_cuid: null, member_alert_cuid: 'p1' },
        }),
      ]),
    );
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));

    expect(await within(panel()).findByRole('link', { name: new RegExp(text) })).toHaveAttribute(
      'href',
      '/communities.plan?communitySlug=knowii',
    );
    expect(lineOf(text).querySelector('[data-line-icon="members"]')).toHaveAttribute('aria-hidden', 'true');
    expect(lineOf(text).querySelector('[data-line-icon="members"] svg')).not.toBeNull();
    expect(lineOf(text)).not.toHaveTextContent('Deleted member');
    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(lineOf(text)).toHaveTextContent('You are the owner or an admin of Knowii.');
    expect(within(lineOf(text)).getByRole('link', { name: 'Notification settings for Knowii' })).toBeInTheDocument();
  });
});

describe('the lines about the owner of a community (#1910)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it.each([
    ['ownership_unanswered', 'Your question to Ursula about a new owner of Knowii ended without an answer. You can ask again.', /#owner$/],
    ['ownership_received', 'You are the owner of Knowii now. Olivia gave it to you.', /settings[^#]*$/],
  ] as const)('shows the words of the server for %s, names nobody, and has no setting', async (kind, text, address) => {
    spyOnNotificationApi().list.mockResolvedValue(
      page([
        decisionLine('a', {
          kind,
          level: 1,
          reason: 'manages_community',
          message: text,
          target: { ...decisionLine('a', {}).target, decision_cuid: null, ownership_offer_cuid: 'q1' },
        }),
      ]),
    );
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));

    expect(await within(panel()).findByRole('link', { name: new RegExp(text) })).toHaveAttribute('href', expect.stringMatching(address));
    expect(lineOf(text).querySelector('[data-line-icon="access"]')).toHaveAttribute('aria-hidden', 'true');
    expect(lineOf(text)).not.toHaveTextContent('Deleted member');
    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(within(lineOf(text)).queryByRole('link', { name: /settings/ })).not.toBeInTheDocument();
  });
});

describe('the line about the film of an event, for the people who run it (#1940)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('opens the page of the event, names nobody, and shows no text of the event', async () => {
    const text = 'The film of Harbour walk is ready';
    spyOnNotificationApi().list.mockResolvedValue(
      page([
        makeNotification('a', {
          kind: 'event_recording',
          reason: 'runs_event',
          message: text,
          actor: null,
          actors: [],
          title: 'Harbour walk',
          excerpt: 'We walk along the harbour.',
          target: { ...decisionLine('a', {}).target, decision_cuid: null, event_cuid: 'e1', event_slug: 'harbour-walk' },
        }),
      ]),
    );
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));

    expect((await within(panel()).findByRole('link', { name: new RegExp(text) })).getAttribute('href')).toContain('eventSlug=harbour-walk');
    expect(lineOf(text).querySelector('[data-line-icon="event"] svg')).not.toBeNull();
    expect(lineOf(text)).not.toHaveTextContent('We walk along the harbour.');
    expect(lineOf(text)).not.toHaveTextContent('Deleted member');
  });
});

describe('the line about a replay that the person went out of (#1941)', () => {
  it('opens "Recordings" in the profile, also after they left the community, and names no setting', async () => {
    const text = 'The replay of Harbour walk that you were in is deleted';
    const line = {
      kind: 'replay_gone',
      reason: 'went_out',
      message: text,
      space: null,
      actor: null,
      actors: [],
      title: 'Harbour walk',
      excerpt: 'We walk.',
    } satisfies Parameters<typeof makeNotification>[1];
    spyOnNotificationApi().list.mockResolvedValue(page([makeNotification('a', line)]));
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));
    expect((await within(panel()).findByRole('link', { name: new RegExp(text) })).getAttribute('href')).toMatch(
      /profile\.show.*#recordings$/,
    );
    expect(lineOf(text)).not.toHaveTextContent('We walk.');
    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(lineOf(text)).toHaveTextContent('You were in this replay.');
    expect(within(lineOf(text)).queryByRole('link', { name: /settings/ })).not.toBeInTheDocument();
    vi.restoreAllMocks();
  });
});

describe('the line about a replay that the team took the person out of (#1941)', () => {
  it.each([
    ['the event', { cuid: 's1', name: 'Workshops', slug: 'workshops', type: 'events' }, /events\.show.*eventSlug=harbour-walk/],
    ['"Recordings" in the profile, without access to the event', null, /profile\.show.*#recordings$/],
  ])('opens %s', async (_where, space, address) => {
    const text = 'The people who run this event or this site took you out of the replay of Harbour walk';
    const line = {
      kind: 'replay_out',
      reason: 'went_out',
      message: text,
      space,
      actor: null,
      actors: [],
      title: 'Harbour walk',
      excerpt: '',
      target: { ...decisionLine('a', {}).target, decision_cuid: null, event_cuid: 'e1', event_slug: 'harbour-walk' },
    } as Parameters<typeof makeNotification>[1];
    spyOnNotificationApi().list.mockResolvedValue(page([makeNotification('a', line)]));
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));
    expect((await within(panel()).findByRole('link', { name: new RegExp(text) })).getAttribute('href')).toMatch(address);
    expect(lineOf(text)).not.toHaveTextContent('Deleted member');
    await user.click(within(lineOf(text)).getByRole('button', { name: `More for: ${text}` }));
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(within(lineOf(text)).queryByRole('link', { name: /settings/ })).not.toBeInTheDocument();
    vi.restoreAllMocks();
  });
});

describe('the line about the end of an access (#1452)', () => {
  beforeEach(() => {
    spyOnNotificationApi().list.mockResolvedValue(
      page([
        makeNotification('a', {
          kind: 'access_ends_soon',
          reason: 'has_access',
          space: null,
          actor: null,
          actors: [],
          title: null,
          excerpt: '',
          access: { group: { cuid: 'g1', name: 'Club' }, ends_at: '2027-01-28T10:00:00+00:00' },
          target: { ...newReport('a').target, moderation_case_cuid: null, access_group_cuid: 'g1' },
        }),
      ]),
    );
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('opens "Your access", shows a key and no name, and says why', async () => {
    const user = userEvent.setup();
    renderBell();
    await user.click(screen.getByRole('button', { name: /^Notifications/ }));
    const line = (await within(panel()).findByText(/^Your access to Club ends on/)).closest('li') as HTMLElement;

    expect(within(line).getByRole('link', { name: /^(New )?Your access to Club ends on/ })).toHaveAttribute(
      'href',
      '/communities.about?communitySlug=knowii#your-access-title',
    );
    expect(line.querySelector('[data-line-icon="access"]')).toHaveAttribute('aria-hidden', 'true');
    expect(line).not.toHaveTextContent('Deleted member');
    await user.click(within(line).getByRole('button', { name: /^More for: Your access to Club/ }));
    expect(screen.queryByRole('menuitem', { name: /Mute/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('menuitem', { name: 'Why did I get this?' }));
    expect(line).toHaveTextContent('The team of Knowii gave you an access with an end.');
  });
});
