import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Notification } from '@knowii/common';
import { makeNotification, page, spyOnNotificationApi } from '@/test-utils/notifications';
import { NotificationBell } from './NotificationBell';
import { NotificationsProvider } from './NotificationsProvider';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: { communityCount: 1 }, url: '/' }),
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params: Record<string, string>) => `/${name}/${Object.values(params).join('/')}`,
}));

/**
 * A line about an event that the member answered (#1482): no author, the event as target
 */
function eventLine(cuid: string, changes: Partial<Notification>): Notification {
  return makeNotification(cuid, {
    kind: 'event_changed',
    reason: 'answered_event',
    event_change: 'cancelled',
    actor: null,
    actors: [],
    title: 'Weekly review office hour',
    excerpt: 'Bring your questions',
    event_starts_at: new Date('2026-11-18T16:00:00Z'),
    space: { cuid: 's3', slug: 'office-hours', name: 'Office hours' },
    target: {
      post_slug: null,
      post_cuid: null,
      comment_cuid: null,
      chat_message_cuid: null,
      thread_cuid: null,
      resource_cuid: null,
      resource_slug: null,
      page_slug: null,
      event_cuid: `event-${cuid}`,
      event_slug: 'weekly-review',
    },
    ...changes,
  });
}

function renderBell() {
  return render(
    <NotificationsProvider userCuid="u1">
      <NotificationBell />
    </NotificationsProvider>,
  );
}

async function openPanel(user = userEvent.setup()) {
  await user.click(screen.getByRole('button', { name: /^Notifications/ }));
  return user;
}

const panel = () => screen.getByRole('region', { name: 'Notifications' });
const followingSection = () => within(panel()).getByRole('region', { name: 'Following' });
const lineOf = (text: string | RegExp) => within(panel()).getByText(text).closest('li') as HTMLElement;

describe('the lines of an event that the member answered (#1482)', () => {
  let api: ReturnType<typeof spyOnNotificationApi>;

  beforeEach(() => {
    api = spyOnNotificationApi();
    api.list.mockResolvedValue(
      page([
        eventLine('cancelled', {}),
        eventLine('reminder', { kind: 'event_reminder_1h', reason: 'said_yes', event_change: null, title: 'Monthly planning' }),
        eventLine('replay', { kind: 'event_replay', reason: 'asked_replay', event_change: null, title: 'Book club' }),
      ]),
    );
    api.following.mockResolvedValue(
      page([eventLine('yes', { kind: 'event_replay_yes', level: 2, reason: 'said_yes', event_change: null, title: 'Garden walk' })]),
    );
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('shows the lines in "Needs you" and the replay of a Yes in "Following", each a link to the event page', async () => {
    renderBell();
    await openPanel();

    const cancelled = await within(panel()).findByRole('link', { name: /Cancelled: Weekly review office hour/ });
    expect(cancelled).toHaveAttribute('href', '/events.show/knowii/office-hours/weekly-review');
    expect(within(panel()).getByRole('link', { name: /: Monthly planning$/ })).toBeInTheDocument();
    expect(within(panel()).getByRole('link', { name: /The replay of Book club is ready/ })).toBeInTheDocument();
    expect(await within(followingSection()).findByRole('link', { name: /The replay of Garden walk is ready/ })).toBeInTheDocument();
    // "Done" names the line
    expect(
      within(lineOf(/Cancelled: Weekly review office hour/)).getByRole('button', { name: /^Done: .*Cancelled: Weekly review office hour/ }),
    ).toBeInTheDocument();
  });

  it('names nobody: a calendar mark in place of the picture of an author, never "Deleted member"', async () => {
    renderBell();
    await openPanel();
    await within(panel()).findByText(/Cancelled: Weekly review office hour/);

    for (const text of [/Cancelled: Weekly review office hour/, /Monthly planning/, /Book club/]) {
      const line = lineOf(text);
      expect(line.querySelector('[data-line-icon="event"]')).not.toBeNull();
      expect(line.querySelector('[data-line-icon="event"]')).toHaveAttribute('aria-hidden', 'true');
      expect(line).not.toHaveTextContent('DM');
      expect(line).not.toHaveTextContent('Deleted member');
    }
  });

  it('"Why did I get this?" gives the answer of the member as the reason', async () => {
    renderBell();
    const user = await openPanel();
    await within(panel()).findByText(/Cancelled: Weekly review office hour/);

    for (const [text, reason] of [
      [/Cancelled: Weekly review office hour/, 'You said Yes or Replay only to this event.'],
      [/Monthly planning/, 'You said Yes to this event.'],
      [/Book club/, 'You said Replay only to this event, so you are told when its replay is ready.'],
    ] as const) {
      await user.click(within(lineOf(text)).getByRole('button', { name: /^More for:/ }));
      await user.click(await screen.findByRole('menuitem', { name: 'Why did I get this?' }));
      expect(within(lineOf(text)).getByText(reason)).toBeInTheDocument();
      expect(within(lineOf(text)).getByRole('link', { name: 'Notification settings for Office hours' })).toBeInTheDocument();
    }
  });

  it('has no automated violation (axe), with a reason open', async () => {
    renderBell();
    const user = await openPanel();
    await within(panel()).findByText(/Cancelled: Weekly review office hour/);
    await within(followingSection()).findByText(/Garden walk/);
    await user.click(within(lineOf(/Book club/)).getByRole('button', { name: /^More for:/ }));
    await user.click(await screen.findByRole('menuitem', { name: 'Why did I get this?' }));

    // jsdom has no layout: the contrast is checked in the browser (both themes)
    const results = await axe.run(panel(), { rules: { 'color-contrast': { enabled: false } } });

    expect(results.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.html).join(' | ')}`)).toEqual([]);
  });
});
