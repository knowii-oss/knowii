import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { NotificationEmailGroup } from '@knowii/common';
import { emailGroupNames, MAIL_STOP_WORDS } from '@/Components/Mail/mail-stop-words';
import { PAGE_NAMES } from '@/page-names';
import MailStop from './Stop';

const shared = vi.hoisted(() => ({ visit: vi.fn(), title: '' }));

vi.mock('@inertiajs/react', () => ({
  router: { visit: shared.visit },
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, browserPageTitle }: { children: React.ReactNode; browserPageTitle: string }) => {
    shared.title = browserPageTitle;
    return (
      <div lang="en">
        <main>{children}</main>
      </div>
    );
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

const urls = {
  stopUrl: 'https://knowii.test/mail/stop?group=events&user=u1&signature=s1',
  doneUrl: 'https://knowii.test/mail/stop?at=1&group=events&result=stopped&user=u1&signature=s2',
  undoUrl: 'https://knowii.test/mail/stop/undo?at=1&group=events&user=u1&signature=s3',
  undoneUrl: 'https://knowii.test/mail/stop?at=2&group=events&result=undone&user=u1&signature=s4',
};

// The answer of the server to an action: the address of the next state
const answer = (next: unknown, status = 200) => new Response(JSON.stringify({ next }), { status });

const renderPage = (
  state: 'confirm' | 'done' | 'undone' | 'invalid',
  groups: NotificationEmailGroup[] = ['events'],
  reader: { ownAccount: boolean; communityCuid: string | null } = { ownAccount: false, communityCuid: null },
) =>
  render(
    <MailStop
      state={state}
      groups={groups}
      stopUrl={state === 'confirm' ? urls.stopUrl : null}
      undoUrl={state === 'done' ? urls.undoUrl : null}
      {...reader}
    />,
  );

describe('the stop page of a notification email (#1478)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    shared.visit.mockClear();
  });

  it('the words of each group, and "the weekly summary" in its own sentences', () => {
    expect(MAIL_STOP_WORDS.confirmTitle(['replies_and_mentions'])).toBe('Stop emails about replies and mentions?');
    expect(MAIL_STOP_WORDS.confirmButton(['direct_messages'])).toBe('Stop emails about direct messages');
    expect(MAIL_STOP_WORDS.doneTitle(['important_news'])).toBe('You will not get emails about important news any more.');
    expect(MAIL_STOP_WORDS.confirmTitle(['weekly_summary'])).toBe('Stop the weekly summary?');
    expect(MAIL_STOP_WORDS.confirmButton(['weekly_summary'])).toBe('Stop the weekly summary');
    expect(MAIL_STOP_WORDS.doneTitle(['weekly_summary'])).toBe('You will not get the weekly summary any more.');
    expect(MAIL_STOP_WORDS.undoneTitle(['events'])).toBe('The stop of emails about events is undone.');
    expect(MAIL_STOP_WORDS.undoneTitle(['weekly_summary'])).toBe('The stop of the weekly summary is undone.');
    expect(emailGroupNames(['events'])).toBe('events');
    expect(emailGroupNames(['member_places'])).toBe('places for members');
    expect(emailGroupNames(['cohorts'])).toBe('cohorts');
  });

  it('confirm: one heading, the title of the browser, the text and one button; nothing is sent before the press', () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch');
    renderPage('confirm');

    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Stop emails about events?');
    expect(shared.title).toBe('Stop emails about events?');
    expect(screen.getByText(MAIL_STOP_WORDS.confirmText)).toBeInTheDocument();
    expect(screen.getAllByRole('button')).toHaveLength(1);
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('the button sends the POST of the page to the signed address, then opens the address of the answer', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(answer(urls.doneUrl));
    const user = userEvent.setup();
    renderPage('confirm');

    await user.click(screen.getByRole('button', { name: 'Stop emails about events' }));

    expect(fetchSpy).toHaveBeenCalledTimes(1);
    const [url, init] = fetchSpy.mock.calls[0] ?? [];
    expect(url).toBe(urls.stopUrl);
    expect(init?.method).toBe('POST');
    expect(String(init?.body)).toBe('source=page');
    expect(shared.visit).toHaveBeenCalledWith(urls.doneUrl);
  });

  it.each([
    ['a refusal', () => Promise.resolve(answer(urls.doneUrl, 429))],
    ['an answer without an address', () => Promise.resolve(answer(undefined))],
    ['an answer that is not readable', () => Promise.resolve(new Response('', { status: 200 }))],
    ['no connection', () => Promise.reject(new TypeError('Failed to fetch'))],
  ])('a failed POST, %s: an alert, and the focus stays on the button', async (_name, response) => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(response);
    const user = userEvent.setup();
    renderPage('confirm');

    const button = screen.getByRole('button', { name: 'Stop emails about events' });
    await user.click(button);

    expect(await screen.findByRole('alert')).toHaveTextContent(MAIL_STOP_WORDS.failed);
    expect(button).toHaveFocus();
    expect(shared.visit).not.toHaveBeenCalled();
  });

  it('the alert goes at the next try (#1393)', async () => {
    vi.spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(answer(urls.doneUrl, 429))
      .mockReturnValue(new Promise(() => undefined));
    const user = userEvent.setup();
    renderPage('confirm');

    const button = screen.getByRole('button', { name: 'Stop emails about events' });
    await user.click(button);
    expect(await screen.findByRole('alert')).toBeInTheDocument();
    await user.click(button);

    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('done: what stopped and what still arrives, in text, with "Undo" and "Notification settings"', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(answer(urls.undoneUrl));
    const user = userEvent.setup();
    renderPage('done');

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('You will not get emails about events any more.');
    expect(screen.getByText('This counts for every community that you are in.')).toBeInTheDocument();
    expect(screen.getByText(MAIL_STOP_WORDS.doneStillArrives)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: PAGE_NAMES.notificationSettings })).toHaveAttribute('href', '/profile.notifications');

    await user.click(screen.getByRole('button', { name: MAIL_STOP_WORDS.undo }));
    expect(fetchSpy.mock.calls[0]?.[0]).toBe(urls.undoUrl);
    expect(shared.visit).toHaveBeenCalledWith(urls.undoneUrl);
  });

  it('the emails about places for members are for the people who manage a community: the page speaks of these communities only', () => {
    renderPage('done', ['member_places']);
    expect(screen.getByText('This counts for every community that you manage.')).toBeInTheDocument();
  });

  it('an email of the places and of another group: the page speaks of every community', () => {
    renderPage('done', ['member_places', 'events']);
    expect(screen.getByText('This counts for every community that you are in.')).toBeInTheDocument();
  });

  it('an email of two groups: the page names both, in every state (#1393)', () => {
    const { unmount } = renderPage('confirm', ['replies_and_mentions', 'direct_messages']);
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Stop emails about replies, mentions and direct messages?');
    expect(screen.getByRole('button', { name: 'Stop emails about replies, mentions and direct messages' })).toBeInTheDocument();
    unmount();

    renderPage('done', ['replies_and_mentions', 'direct_messages']);
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
      'You will not get emails about replies, mentions and direct messages any more.',
    );
    expect(MAIL_STOP_WORDS.undoneTitle(['replies_and_mentions', 'direct_messages'])).toBe(
      'The stop of emails about replies, mentions and direct messages is undone.',
    );
  });

  it('an undo after 24 hours: the alert names the settings, and the focus stays on the button (#1393)', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('', { status: 410 }));
    const user = userEvent.setup();
    renderPage('done');

    await user.click(screen.getByRole('button', { name: MAIL_STOP_WORDS.undo }));

    expect(await screen.findByRole('alert')).toHaveTextContent(
      '"Undo" worked for 24 hours. Open your notification settings to turn these emails on again.',
    );
    expect(screen.getByRole('button', { name: MAIL_STOP_WORDS.undo })).toHaveFocus();
    expect(shared.visit).not.toHaveBeenCalled();
  });

  it('the heading of the state after an action has the focus; a link that is opened takes no focus (#1393)', () => {
    for (const state of ['done', 'undone'] as const) {
      const { unmount } = renderPage(state);
      expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
      unmount();
    }
    for (const state of ['confirm', 'invalid'] as const) {
      const { unmount } = renderPage(state);
      expect(document.body).toHaveFocus();
      unmount();
    }
  });

  it('the reader of the account gets the four actions after a stop; every other reader gets the undo and "Notification settings" (#1393)', () => {
    const names = () => screen.queryAllByRole('button').map((button) => button.textContent);
    const { unmount } = renderPage('done', ['events'], { ownAccount: true, communityCuid: 'c1' });
    expect(names()).toEqual(['Undo', 'Pause all email for 2 weeks', 'Pause all email for 1 month', 'Stop all email from this community']);
    unmount();

    const visitor = renderPage('done');
    expect(names()).toEqual(['Undo']);
    expect(screen.getByRole('link', { name: PAGE_NAMES.notificationSettings })).toBeInTheDocument();
    visitor.unmount();

    // Only after a stop
    renderPage('undone', ['events'], { ownAccount: true, communityCuid: 'c1' });
    expect(names()).toEqual([]);
  });

  it('undone: the stop is undone, and the settings show the choices', () => {
    renderPage('undone');

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('The stop of emails about events is undone.');
    expect(screen.getByRole('link', { name: PAGE_NAMES.notificationSettings })).toBeInTheDocument();
    expect(
      screen.getByText(
        'If you stopped these emails another time too, or turned them off in your settings, they can still be off. Your notification settings show what is on.',
      ),
    ).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  it('not valid: the heading and the way to the settings, and no button', () => {
    renderPage('invalid', []);

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(MAIL_STOP_WORDS.invalidTitle);
    expect(screen.getByText(MAIL_STOP_WORDS.invalidText)).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  it('works with the keyboard: Tab reaches the button, Enter presses it', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(answer(urls.doneUrl));
    const user = userEvent.setup();
    renderPage('confirm');

    await user.tab();
    expect(screen.getByRole('button')).toHaveFocus();
    await user.keyboard('{Enter}');
    expect(fetchSpy).toHaveBeenCalledTimes(1);
  });

  it.each(['confirm', 'done', 'undone', 'invalid'] as const)('has no automated violation (axe): %s', async (state) => {
    const { container } = renderPage(state, state === 'invalid' ? [] : ['events']);

    const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false } } });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });
});
