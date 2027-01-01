import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Comment, Community, EventPermissions, Pagination, SpaceEvent } from '@knowii/common';
import { AppDataProvider, keepFilmPlace, knowiiApiClient } from '@knowii/common';
import { dropAndReconnect, emitSocketEvent } from '@/test-utils/fake-echo';
import { badgeWith } from '@/test-utils/badges';
import {
  EVENT_END,
  EVENT_START,
  EVENT_TEST_NOW,
  eventFixture,
  eventsCommunity,
  eventsRoute,
  eventsSpace,
  replayFixture,
} from '@/test-utils/events';
import { stubFilm } from '@/test-utils/film';
import { reloadWorked } from '@/Components/Spaces/refused-reload';
import { Toaster } from '@/Components/ui';
import { FalseRoomApi } from '@/test-utils/false-room-api';
import EventPage from './Show';

// The comments of the page fit in one page (ADR 0073)
const ONE_PAGE = (comments: Comment[]): Pagination => ({
  limit: 100,
  offset: 0,
  previousOffset: null,
  nextOffset: null,
  currentPage: 1,
  pageCount: 1,
  totalCount: comments.reduce((count, comment) => count + 1 + (comment.replies?.length ?? 0), 0),
});

// An address with a script scheme, in two parts: it must never become a link
const NOT_AN_ADDRESS = ['java', 'script:alert(1)'].join('');

const shared = vi.hoisted(() => ({
  user: null as { cuid: string; time_zone: string | null } | null,
  reload: vi.fn(),
  visit: vi.fn(),
  // The report dialog of the community page (#1394): who can report is a rule of its provider, tested in ReportDialog.spec.tsx
  canReport: vi.fn(() => false),
  report: vi.fn(),
  tab: '',
}));

vi.mock('@inertiajs/react', () => ({
  Link: ({
    children,
    href,
    preserveState: _preserveState,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    preserveState?: boolean;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: shared.reload, visit: shared.visit, clearHistory: vi.fn() },
  usePage: () => ({ props: { auth: { user: shared.user } }, url: '/' }),
}));
// The layout gives the two things that the page reads from it: whether the reader is a visitor, and the zone of the account
vi.mock('@/Layouts/AppLayout', async () => {
  const { VisitorProvider } = await import('@/Components/Reader/Reader');
  const { AccountTimeZoneProvider } = await import('@/Components/ui');
  return {
    default: ({ children, browserPageTitle }: { children: React.ReactNode; browserPageTitle: string }) => {
      shared.tab = browserPageTitle;
      return (
        <VisitorProvider value={shared.user === null}>
          <AccountTimeZoneProvider value={shared.user?.time_zone ?? null}>
            <main>{children}</main>
          </AccountTimeZoneProvider>
        </VisitorProvider>
      );
    },
  };
});
vi.mock('@/Components/Spaces/CommunityShell', async () => {
  const { ReportContext } = await import('@/Components/Reports/report-context');
  const { ModerationRulesProvider } = await import('@/Components/Moderation/ModerationRules');
  return {
    // As the shell: the reports and the rules of a removal, for its content only
    CommunityShell: ({ community, children }: { community: Community; children: React.ReactNode }) => (
      <ModerationRulesProvider community={community}>
        <ReportContext.Provider value={{ canReport: shared.canReport, report: shared.report }}>
          <div>{children}</div>
        </ReportContext.Provider>
      </ModerationRulesProvider>
    ),
  };
});

beforeAll(async () => {
  // The file of the messages is there: a test with a clock of its own does not load it
  await import('@/Components/Rooms/SessionLog');
  Object.defineProperty(globalThis, 'route', { value: eventsRoute, writable: true });
  // jsdom has no scrollIntoView: the first field with an error scrolls into view
  Element.prototype.scrollIntoView = vi.fn();
});

const NONE: EventPermissions = {
  canUpdate: false,
  canCancel: false,
  canDelete: false,
  canDuplicate: false,
  canViewAnswers: false,
  canComment: false,
  canModerate: false,
  mustCancelBeforeDelete: false,
};
// The host, the owner and the admins: they also read the answers (#1515)
const ALL: EventPermissions = {
  canUpdate: true,
  canCancel: true,
  canDelete: true,
  canDuplicate: true,
  canViewAnswers: true,
  canComment: true,
  canModerate: true,
  mustCancelBeforeDelete: false,
};
// A moderator with the right to delete content: cancels and deletes the events of others, does not edit them, and does
// not read the answers
const MODERATOR: EventPermissions = {
  canUpdate: false,
  canCancel: true,
  canDelete: true,
  canDuplicate: false,
  canViewAnswers: false,
  canComment: true,
  canModerate: true,
  mustCancelBeforeDelete: false,
};

// What a load asks of the router (#1515): the event alone, or every prop. Each load also gives its callbacks (the cancel
// function, the end), so the options are never the bare object
const EVENT_ALONE = expect.objectContaining({ only: ['event'] });
const WHOLE_PAGE = expect.not.objectContaining({ only: expect.anything() });

type Reader = 'member' | 'outsider' | 'visitor';

interface Options {
  reader?: Reader;
  zone?: string | null;
  permissions?: EventPermissions;
  comments?: Comment[];
  deleteReaderName?: string | null;
  isMuted?: boolean;
}

function page(
  event: SpaceEvent,
  permissions: EventPermissions = NONE,
  { reader = 'member', comments = [], deleteReaderName = null, isMuted = false }: Options = {},
) {
  const community = { ...eventsCommunity, is_member: reader === 'member' } as Community;
  return (
    <AppDataProvider>
      <EventPage
        community={community}
        space={eventsSpace}
        // The level of the reader for a space comes with the navigation alone
        spaceGroups={isMuted ? [{ cuid: 'g1', name: 'Group', spaces: [{ ...eventsSpace, notification_level: 'none' }] } as never] : []}
        event={event}
        comments={comments}
        commentsPagination={ONE_PAGE(comments)}
        permissions={permissions}
        deleteReaderName={deleteReaderName}
        program={null}
        inProgram={null}
      />
      <Toaster />
    </AppDataProvider>
  );
}

function renderPage(event: SpaceEvent, options: Options = {}) {
  const { reader = 'member', zone = 'America/New_York', permissions = NONE } = options;
  shared.user = reader === 'visitor' ? null : { cuid: 'me', time_zone: zone };
  return render(page(event, permissions, options));
}

const withBody = (changes: Record<string, unknown> = {}) =>
  eventFixture('e1', 'Weekly review', { body: 'Bring **questions**', body_html: '<p>Bring <strong>questions</strong></p>', ...changes });
// The reader hosts the event
const MY_HOST = { cuid: 'me', name: 'Mo Host', username: 'mo', avatar_url: null };
const openMenu = async () => userEvent.click(screen.getByRole('button', { name: 'Event actions' }));
const menuEntries = () => screen.queryAllByRole('menuitem').map((entry) => entry.textContent);

describe('the page of an event (#1514, design 6.2)', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(EVENT_TEST_NOW);
    shared.reload.mockClear();
    shared.visit.mockClear();
    shared.canReport.mockReset().mockReturnValue(false);
    shared.report.mockReset();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('has its start in the tab, in the zone of the reader: two meetings with one name have two titles (#1580)', () => {
    const tab = (starts: string, zone: string) => {
      renderPage(withBody({ starts_at: starts }), { zone }).unmount();
      return shared.tab;
    };

    expect(tab('2026-11-18T01:00:00.000000Z', 'Europe/Brussels')).toMatch(/^Weekly review, Wed 18 Nov, 02:00 - .+ - .+$/);
    expect(tab('2026-11-25T01:00:00.000000Z', 'Europe/Brussels')).toMatch(/^Weekly review, Wed 25 Nov, 02:00 - /);
    expect(tab('2026-11-18T01:00:00.000000Z', 'America/New_York')).toMatch(/^Weekly review, Tue 17 Nov, 20:00 - /);
  });

  describe('the live room of the event (#1933)', () => {
    const inRoom = (changes: Record<string, unknown> = {}) => withBody({ has_room: true, meeting_url: null, place: 'Library', ...changes });
    const comesAfter = (one: HTMLElement, other: HTMLElement) =>
      (one.compareDocumentPosition(other) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;

    it('stands where the meeting is, and from one hour before the start before the host and the text, with the same session', async () => {
      vi.useFakeTimers({ now: new Date(EVENT_START).getTime() - 61 * 60_000, shouldAdvanceTime: true });
      new FalseRoomApi().install();
      renderPage(inRoom());
      const block = await screen.findByRole('region', { name: 'Live room' });
      expect(comesAfter(screen.getByRole('heading', { level: 2, name: 'Host' }), block)).toBe(true);
      // The place alone is left of the meeting, and the room is named once
      expect(screen.getByText('Library')).toBeVisible();
      expect(screen.getAllByText(/This event is here, in a live room\./)).toHaveLength(1);
      await waitFor(() => expect(knowiiApiClient.communities.events.room.get).toHaveBeenCalledOnce());

      await act(async () => void (await vi.advanceTimersByTimeAsync(2 * 60_000)));
      expect(comesAfter(block, screen.getByRole('heading', { level: 2, name: 'Host' }))).toBe(true);
      expect(screen.getByRole('region', { name: 'Live room' })).toBe(block);
    });

    it('says "Happening now" as the room says it, and never beside "This session is over" (#1935)', async () => {
      const passes = (minutes: number) => act(async () => void (await vi.advanceTimersByTimeAsync(minutes * 60_000)));
      const states = () => document.querySelector('[data-slot="event-state"]')?.textContent ?? '';
      vi.useFakeTimers({ now: new Date(EVENT_START).getTime() + 10 * 60_000, shouldAdvanceTime: true });
      const api = new FalseRoomApi().install();
      api.openRoom();
      renderPage(inRoom({ is_past: true }));
      await screen.findByRole('region', { name: 'The room is open' });
      // Also when it runs late: the page does not say that the event is over
      expect(states()).toBe('Happening now');
      api.closeRoom();
      await passes(1.1);
      expect(screen.getByRole('region', { name: 'Live room' })).toHaveTextContent('This session is over.');
      expect(states()).toBe('This event is over');
      // The chat of the page has the messages of this session now
      expect(shared.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['event'] }));
    });

    it('leads from the session that is over to its chat, at the end of the page (#1935)', async () => {
      vi.spyOn(knowiiApiClient.communities.events.chat, 'list').mockResolvedValue({
        ok: true,
        message: '',
        data: { messages: [], hasMore: false, hasNewer: false },
      });
      vi.useFakeTimers({ now: new Date(EVENT_START).getTime() + 10 * 60_000, shouldAdvanceTime: true });
      const api = new FalseRoomApi().install();
      api.openRoom();
      api.closeRoom();
      renderPage(inRoom({ chat_count: 3 }));
      fireEvent.click(await screen.findByRole('button', { name: 'Read the chat (3)' }));
      const section = screen.getByRole('button', { name: 'Chat of the sessions (3)' });
      expect(section).toHaveAttribute('aria-expanded', 'true');
      expect(section).toHaveFocus();
      expect(comesAfter(screen.getByRole('heading', { name: /^Comments/ }), section)).toBe(true);
      expect(await screen.findByText('No messages yet')).toBeVisible();
    });

    it.each(['outsider', 'visitor'] as const)(
      'says nothing of the room to a person who is no member (%s), and asks for nothing',
      (reader) => {
        new FalseRoomApi().install();
        renderPage(inRoom({ has_room: null, can_view_location: false, place: null }), { reader });
        expect(screen.queryByRole('region', { name: 'Live room' })).toBeNull();
        expect(knowiiApiClient.communities.events.room.get).not.toHaveBeenCalled();
      },
    );
  });

  describe('the content, in its order (rule 19)', () => {
    it('shows the title as the only h1, then the cover, the date, the host, the meeting and the description', () => {
      const cover = {
        cuid: 'up1',
        url: '/uploads/cover.webp',
        mime_type: 'image/webp',
        width: 1600,
        height: 900,
        size_bytes: 1000,
        alt: 'x',
      };
      renderPage(withBody({ cover, cover_alt: 'The team at a table' }));

      expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
      const title = screen.getByRole('heading', { level: 1, name: 'Weekly review' });
      const image = screen.getByRole('img', { name: 'The team at a table' });
      const time = screen.getByText('Wednesday 18 November, 11:00 to 12:00 Eastern Standard Time');
      const host = screen.getByRole('heading', { level: 2, name: 'Host' });
      const meeting = screen.getByRole('heading', { level: 2, name: 'Meeting' });
      const description = screen.getByText('questions');
      const order = [title, image, time, host, meeting, description];
      for (let index = 1; index < order.length; index++) {
        const before = order[index - 1] as HTMLElement;
        const after = order[index] as HTMLElement;
        expect(before.compareDocumentPosition(after) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      }
      expect(image).toHaveAttribute('src', '/uploads/cover.webp');
      // The description is the HTML that the server rendered
      expect(description.tagName).toBe('STRONG');
    });

    it('shows no cover box without a cover, a decorative cover without a description, and no description block without a text', () => {
      const cover = {
        cuid: 'up1',
        url: '/uploads/cover.webp',
        mime_type: 'image/webp',
        width: 1600,
        height: 900,
        size_bytes: 1000,
        alt: 'x',
      };
      const { unmount } = renderPage(eventFixture('e1', 'Weekly review'));
      expect(document.querySelector('img')).toBeNull();
      expect(screen.queryByRole('heading', { name: 'Description' })).toBeNull();
      unmount();

      renderPage(eventFixture('e1', 'Weekly review', { cover, cover_alt: null }));
      expect(document.querySelector('img[src="/uploads/cover.webp"]')).toHaveAttribute('alt', '');
    });
  });

  describe('the comments (#1516, design 6.2 point 2)', () => {
    const at = new Date(EVENT_TEST_NOW);
    const thread: Comment[] = [
      {
        cuid: 'k1',
        body: 'See you there',
        body_html: '<p>See you there</p>',
        edited_at: null,
        deleted_at: null,
        author: { cuid: 'ada', name: 'Ada', username: 'ada' },
        parent_cuid: null,
        replies: [],
        created_at: at,
        updated_at: at,
      },
    ];

    it('come last, after the article, with the form for a member who can comment', async () => {
      const { container } = renderPage(withBody(), { comments: thread, permissions: { ...NONE, canComment: true } });

      const article = container.querySelector('article') as HTMLElement;
      const heading = screen.getByRole('heading', { name: '1 comment' });
      expect(article.contains(heading)).toBe(false);
      expect(article.compareDocumentPosition(heading) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(screen.getByText('See you there')).toBeInTheDocument();
      expect(screen.getByRole('textbox', { name: 'Write a comment' })).toHaveAccessibleDescription('Every member of Tests can read this.');
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
      expect(results.violations).toEqual([]);
    });

    it('follow the description and the section after the event, in the order of the design (6.2 point 2)', async () => {
      vi.setSystemTime(new Date('2026-11-19T09:00:00Z'));
      const { container } = renderPage(
        withBody({
          is_past: true,
          notes: 'The slides',
          notes_html: '<p>The slides of the session</p>',
          replay: replayFixture({ state: 'planned' }),
        }),
        { comments: thread, permissions: { ...NONE, canComment: true } },
      );

      const description = screen.getByText('questions');
      const after = screen.getByRole('heading', { level: 2, name: 'After the event' });
      const notes = screen.getByText('The slides of the session');
      const comments = screen.getByRole('heading', { name: '1 comment' });
      const order = [description, after, notes, comments];
      for (let index = 1; index < order.length; index++) {
        expect(
          (order[index - 1] as HTMLElement).compareDocumentPosition(order[index] as HTMLElement) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
      }
      expect((container.querySelector('article') as HTMLElement).contains(after)).toBe(true);
      expect(screen.getByText('The host plans a replay. It shows here when the host adds it.')).toBeInTheDocument();
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
      expect(results.violations).toEqual([]);
    });

    it('"Take back" in the block of the replay asks for the page again, and a status of the page says what happened (#1936)', async () => {
      vi.setSystemTime(new Date('2026-11-19T09:00:00Z'));
      const team = { state: 'ready', url: 'https://example.com/replay', video: null, film: null, version: 'v1', members_told: true };
      const replay = replayFixture({ state: 'published', source: 'link', url: team.url, team });
      vi.spyOn(knowiiApiClient.communities.events.replay, 'save').mockResolvedValue({ ok: true, message: '', data: replay });
      renderPage(withBody({ is_past: true, replay }), { permissions: ALL });

      await userEvent.click(screen.getByRole('button', { name: 'Take back' }));

      const words = 'Members do not see the replay any more. Its link stays here.';
      await waitFor(() => expect(screen.getAllByRole('status').some((status) => status.textContent?.includes(words))).toBe(true));
      expect(shared.reload).toHaveBeenCalled();
    });

    describe('a published replay of an event that is over stands first (#1937)', () => {
      const FILM = { url: '/film?film=f1', duration_ms: 3_720_000 };
      const TEAM_FILM = { ...FILM, download_url: '/film?film=f1&download=1', size_bytes: 432_013_312 };
      const teamOf = (version: string) => ({ state: 'ready', url: null, video: null, film: TEAM_FILM, version, members_told: true });
      const published = replayFixture({ state: 'published', source: 'recording', film: FILM });
      const publishedTeam = replayFixture({ state: 'published', source: 'recording', film: FILM, team: teamOf('v-published') });
      const hiddenTeam = replayFixture({ state: 'planned', team: teamOf('v-hidden') });
      const past = (replay: unknown, changes: Record<string, unknown> = {}) => withBody({ is_past: true, replay, ...changes });
      const inOrder = (...elements: HTMLElement[]) =>
        elements.every(
          (element, index) =>
            index === 0 || ((elements[index - 1] as HTMLElement).compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
        );
      const when = () => screen.getByText('Wednesday 18 November, 11:00 to 12:00 Eastern Standard Time');
      const after = () => screen.getByRole('heading', { level: 2, name: 'After the event' });
      const host = () => screen.getByRole('heading', { level: 2, name: 'Host' });
      const words = () => screen.getByText('questions');

      beforeEach(() => {
        vi.setSystemTime(new Date('2026-11-19T09:00:00Z'));
        stubFilm(3720);
      });

      it.each([
        ['a film', published],
        ['a link', replayFixture({ state: 'published', source: 'link', url: 'https://example.com/replay' })],
      ])('%s: after the title and the date, before the host and the description', async (_what, replay) => {
        const { container } = renderPage(past(replay, { notes: 'The slides', notes_html: '<p>The slides of the session</p>' }));

        expect(
          inOrder(
            screen.getByRole('heading', { level: 1 }),
            when(),
            after(),
            screen.getByText('The slides of the session'),
            host(),
            words(),
          ),
        ).toBe(true);
        expect(screen.getAllByRole('heading', { level: 2, name: 'After the event' })).toHaveLength(1);
        const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
        expect(results.violations).toEqual([]);
      });

      it.each([
        ['a planned replay', replayFixture({ state: 'planned' }), NONE],
        ['a replay that only the team sees', hiddenTeam, ALL],
        ['no replay, with notes', replayFixture(), NONE],
      ])('%s: after the description', (_what, replay, permissions) => {
        renderPage(past(replay, { notes: 'The slides', notes_html: '<p>The slides</p>' }), { permissions });

        expect(inOrder(when(), host(), words(), after())).toBe(true);
      });

      it('gives the member the film, its place on this device, and no size or file', () => {
        keepFilmPlace('me', 'f1', 1450, 3720);
        renderPage(past(published));

        expect(screen.getByRole('figure', { name: 'Film: Weekly review' }).querySelector('video')).toHaveAttribute('src', '/film?film=f1');
        expect(screen.getByRole('button', { name: 'Go on at 24:10' })).toBeInTheDocument();
        expect(screen.queryByText(/412 MB/)).toBeNull();
        expect(screen.queryByRole('link', { name: 'Download the film' })).toBeNull();
        window.localStorage.clear();
      });

      it('keeps the film and the focus when the section moves, after "Publish" and after "Take back"', async () => {
        const send = vi.spyOn(knowiiApiClient.communities.events.replay, 'save');
        const event = past(hiddenTeam);
        const view = renderPage(event, { permissions: ALL });
        const film = document.querySelector('video');
        const title = () => screen.getByRole('heading', { level: 3, name: /^Replay/ });

        send.mockResolvedValue({ ok: true, message: '', data: publishedTeam });
        await userEvent.click(screen.getByRole('button', { name: 'Publish the replay' }));
        await waitFor(() => expect(title()).toHaveFocus());
        view.rerender(page(past(publishedTeam), ALL));
        expect(inOrder(when(), after(), host())).toBe(true);
        expect(title()).toHaveFocus();
        expect(document.querySelector('video')).toBe(film);

        send.mockResolvedValue({ ok: true, message: '', data: hiddenTeam });
        await userEvent.click(screen.getByRole('button', { name: 'Take back' }));
        await waitFor(() => expect(title()).toHaveFocus());
        view.rerender(page(past(hiddenTeam), ALL));
        expect(inOrder(host(), words(), after())).toBe(true);
        expect(title()).toHaveFocus();
        expect(document.querySelector('video')).toBe(film);

        // Another person publishes and takes back: the control that has the focus keeps it, and stays in view
        const forward = screen.getByRole('button', { name: 'Forward 10 seconds' });
        for (const replay of [publishedTeam, hiddenTeam]) {
          act(() => forward.focus());
          forward.scrollIntoView = vi.fn();
          view.rerender(page(past(replay), ALL));
          expect(forward).toHaveFocus();
          // The section is at another place of the page
          expect(forward.scrollIntoView).toHaveBeenCalledOnce();
        }
      });

      describe('when it goes away while a member watches', () => {
        const planned = replayFixture({ state: 'planned' });
        const other = replayFixture({ state: 'published', source: 'recording', film: { ...FILM, url: '/film?film=f2' } });
        const title = (name: string) => screen.getByRole('heading', { name });
        const says = (words: string) => screen.queryAllByRole('status').some((status) => status.textContent?.includes(words));

        it.each([
          ['is taken back', past(planned), 'After the event', 'The replay is not here any more.'],
          ['is deleted, and the section with it', past(replayFixture()), 'Weekly review', 'The replay is not here any more.'],
          [
            'goes with a cancelled event',
            past(replayFixture(), { state: 'cancelled' }),
            'Weekly review',
            'The replay is not here any more.',
          ],
          ['is another one', past(other), 'After the event', 'This is another replay now.'],
        ])('the title takes the focus and a status says it: it %s', async (_what, next, heading, words) => {
          const view = renderPage(past(published));
          screen.getByRole('button', { name: 'Forward 10 seconds' }).focus();
          view.rerender(page(past(published), NONE));
          expect(says(words)).toBe(false);

          view.rerender(page(next, NONE));

          expect(title(heading)).toHaveFocus();
          await waitFor(() => expect(says(words)).toBe(true));
        });

        it('nothing moves and nothing is said for a person whose focus is not in the player', async () => {
          const view = renderPage(past(published));
          // The person was in the player, and went to a link of the page
          screen.getByRole('button', { name: 'Forward 10 seconds' }).focus();
          const link = screen.getAllByRole('link')[0] as HTMLElement;
          link.focus();
          view.rerender(page(past(planned), NONE));
          expect(link).toHaveFocus();
          view.rerender(page(past(published), NONE));
          await userEvent.click(words());
          view.rerender(page(past(planned), NONE));

          expect(document.body).toHaveFocus();
          expect(says('The replay is not here any more.')).toBe(false);
        });
      });

      it.each([
        ['hidden, for its team', hiddenTeam, ALL, true],
        ['published, for a moderator', published, MODERATOR, true],
        // A moderator does not learn of a replay that is not published
        ['not published, for a moderator', replayFixture({ state: 'planned' }), MODERATOR, false],
        [
          'without a film, for its team',
          replayFixture({ state: 'unavailable', team: { ...teamOf('v-none'), state: 'none', film: null } }),
          ALL,
          false,
        ],
        ['not there, for its team', replayFixture({ team: { ...teamOf('v-nothing'), state: null, film: null } }), ALL, false],
      ])('names the replay in the question before the delete, for a person who reads it: %s', async (_what, replay, permissions, says) => {
        renderPage(past(replay, { host: MY_HOST }), { permissions });
        await openMenu();
        await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));

        const question = (await screen.findByRole('dialog', { name: 'Delete this event?' })).textContent;
        expect(question?.includes('Its replay, its comments and the answers of members are deleted too.')).toBe(says);
      });

      it('gives the people who run a cancelled event its film', () => {
        renderPage(past(replayFixture({ team: teamOf('v1') }), { state: 'cancelled' }), { permissions: ALL });

        expect(screen.getByText(/^The event is cancelled, so members do not see its replay\./)).toBeInTheDocument();
        expect(screen.getByRole('figure', { name: 'Film: Weekly review' })).toBeInTheDocument();
      });
    });

    it('show a visitor the comments with the prompt to sign in, and no form', async () => {
      const { container } = renderPage(withBody(), { reader: 'visitor', comments: thread });

      expect(screen.getByText('See you there')).toBeInTheDocument();
      expect(screen.queryByRole('textbox', { name: 'Write a comment' })).toBeNull();
      expect(screen.getAllByRole('link', { name: /sign in/i }).length).toBeGreaterThan(0);
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
      expect(results.violations).toEqual([]);
    });

    it('are not on the page of a draft', () => {
      renderPage(withBody({ state: 'draft' }), { permissions: ALL });

      expect(screen.queryByRole('heading', { name: /comment/i })).toBeNull();
      expect(screen.queryByRole('textbox', { name: 'Write a comment' })).toBeNull();
    });
  });

  describe('"Add to calendar" (#1515, E2c rules 27 to 33)', () => {
    it('comes right after the time and before the host, as a link to the calendar file with its words as its name', async () => {
      const { container } = renderPage(withBody());

      const time = screen.getByText('Wednesday 18 November, 11:00 to 12:00 Eastern Standard Time');
      const link = screen.getByRole('link', { name: 'Add to calendar' });
      const host = screen.getByRole('heading', { level: 2, name: 'Host' });
      expect(time.compareDocumentPosition(link) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(link.compareDocumentPosition(host) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(link).toHaveAttribute('href', '/api/v1/communities/c1/spaces/s1/events/e1/calendar-file');
      expect(link).toHaveAttribute('download');
      expect((await axe.run(container)).violations).toEqual([]);
    });

    it('stays for a member on a cancelled event, and goes at the end (#1937)', () => {
      const { unmount } = renderPage(withBody({ state: 'cancelled', can_answer: false }));
      expect(screen.getByRole('link', { name: 'Add to calendar' })).toBeInTheDocument();
      unmount();

      renderPage(
        withBody({ is_past: true, can_answer: false, starts_at: '2026-11-03T16:00:00.000000Z', ends_at: '2026-11-03T17:00:00.000000Z' }),
      );
      expect(screen.queryByRole('link', { name: 'Add to calendar' })).toBeNull();
    });

    it('is not there for a visitor, for a person who is not a member, and for every reader of a draft', () => {
      for (const reader of ['visitor', 'outsider'] as const) {
        const { unmount } = renderPage(withBody({ can_view_location: false, meeting_url: null, can_answer: false }), { reader });
        expect(screen.queryByRole('link', { name: 'Add to calendar' })).toBeNull();
        expect(screen.queryByText('Add to calendar')).toBeNull();
        unmount();
      }

      renderPage(withBody({ state: 'draft', can_answer: false }), { permissions: ALL });
      expect(screen.queryByRole('link', { name: 'Add to calendar' })).toBeNull();
    });
  });

  it.each([
    ['a member', 'member', 1],
    // Nobody tells a visitor anything about a replay
    ['a visitor', 'visitor', 0],
  ] as const)('asks once for the event at its planned end: only our server knows if a replay comes (#1939): %s', (_who, reader, times) => {
    vi.useFakeTimers({ now: new Date(EVENT_END).getTime() - 90_000 });
    renderPage(withBody(), { reader });
    act(() => vi.advanceTimersByTime(60_000));
    expect(shared.reload).not.toHaveBeenCalled();
    act(() => vi.advanceTimersByTime(10 * 60_000));
    expect(shared.reload).toHaveBeenCalledTimes(times);
  });

  describe('the times (rules 10, 11 and 12)', () => {
    it('is a time element with the UTC start, in the zone of the account, with the time of the host when it reads differently', () => {
      renderPage(withBody());

      const time = screen.getByText('Wednesday 18 November, 11:00 to 12:00 Eastern Standard Time');
      expect(time.tagName).toBe('TIME');
      expect(time).toHaveAttribute('datetime', '2026-11-18T16:00:00.000Z');
      expect(time).not.toHaveAttribute('title');
      // The time of the host is a time element too, with the same UTC start (rule 11)
      const hostTime = screen.getByText('Wednesday 18 November, 17:00 Central European Standard Time');
      expect(hostTime.tagName).toBe('TIME');
      expect(hostTime).toHaveAttribute('datetime', '2026-11-18T16:00:00.000Z');
      expect(hostTime).not.toHaveAttribute('title');
      expect(hostTime.parentElement).toHaveTextContent("The host's time: Wednesday 18 November, 17:00 Central European Standard Time");
      expect(document.querySelectorAll('time')).toHaveLength(2);
    });

    it('shows no time of the host when the reader reads the same clock', () => {
      renderPage(withBody(), { zone: 'Europe/Paris' });

      expect(screen.getByText('Wednesday 18 November, 17:00 to 18:00 Central European Standard Time')).toBeInTheDocument();
      expect(screen.queryByText(/The host's time/)).toBeNull();
    });

    it('writes the day of the reader: Thursday in Singapore', () => {
      renderPage(withBody(), { zone: 'Asia/Singapore' });

      expect(screen.getByText('Thursday 19 November, 00:00 to 01:00 Singapore Standard Time')).toBeInTheDocument();
      expect(screen.getByText("The host's time:")).toHaveTextContent(
        "The host's time: Wednesday 18 November, 17:00 Central European Standard Time",
      );
    });

    it('uses the zone of the browser for a visitor', () => {
      renderPage(withBody(), { reader: 'visitor' });
      const browser = Intl.DateTimeFormat().resolvedOptions().timeZone;
      const zoneName = new Intl.DateTimeFormat('en-GB', { timeZone: browser, timeZoneName: 'long' })
        .formatToParts(new Date('2026-11-18T16:00:00Z'))
        .find((part) => part.type === 'timeZoneName')?.value;

      expect(document.querySelector('time')?.textContent).toContain(zoneName);
    });
  });

  describe('the state line (rule 20)', () => {
    const stateOf = () => document.querySelector('[data-slot="event-state"]')?.textContent ?? '';

    it('says who sees a draft', () => {
      renderPage(withBody({ state: 'draft' }), { permissions: ALL });

      expect(screen.getByText('Draft. Only the host, the owner and the admins see it.')).toBeInTheDocument();
    });

    it('shows the banner "Cancelled" for a cancelled event', () => {
      renderPage(withBody({ state: 'cancelled' }));

      expect(stateOf()).toBe('Cancelled');
    });

    it('says "Happening now" between the start and the end of a published event', () => {
      const started = new Date(EVENT_TEST_NOW.getTime() - 600_000).toISOString();
      const ends = new Date(EVENT_TEST_NOW.getTime() + 600_000).toISOString();
      renderPage(withBody({ starts_at: started, ends_at: ends }));

      expect(stateOf()).toBe('Happening now');
      expect(badgeWith('Happening now')).toHaveClass('border-success');
    });

    it('says "This event is over" for a past event, also under the banner of a cancelled one', () => {
      const { unmount } = renderPage(
        withBody({ is_past: true, starts_at: '2026-11-01T16:00:00.000000Z', ends_at: '2026-11-01T17:00:00.000000Z' }),
      );
      expect(stateOf()).toBe('This event is over');
      unmount();

      renderPage(
        withBody({ is_past: true, state: 'cancelled', starts_at: '2026-11-01T16:00:00.000000Z', ends_at: '2026-11-01T17:00:00.000000Z' }),
      );
      expect(stateOf()).toBe('CancelledThis event is over');
    });

    it('shows no state for a published event that is still to come', () => {
      renderPage(withBody());

      expect(document.querySelector('[data-slot="event-state"]')).toBeNull();
    });
  });

  describe('the host (rule 19)', () => {
    it('links the name to the member page for a member, with the username', () => {
      renderPage(withBody());

      expect(screen.getByRole('link', { name: 'Ada Lovelace' })).toHaveAttribute('href', '/community/tests/member/ada');
      expect(screen.getByText('ada')).toBeInTheDocument();
    });

    it.each(['visitor', 'outsider', 'member'] as const)('writes the name as text for a %s who cannot open the member page', (reader) => {
      // The server says it: a visitor, a person who is not a member, or a host who left the community (#1586)
      const host = {
        cuid: 'u1',
        name: 'Ada Lovelace',
        username: 'ada',
        avatar_url: null,
        ...(reader === 'member' ? { can_open: false } : {}),
      };
      renderPage(withBody({ host, can_view_location: false, meeting_url: null }), { reader });

      expect(screen.getByText('Ada Lovelace')).toBeInTheDocument();
      expect(screen.queryByRole('link', { name: 'Ada Lovelace' })).toBeNull();
    });

    it('says "Deleted member" when the account of the host is gone', () => {
      renderPage(withBody({ host: null }));

      expect(screen.getByText('Deleted member')).toBeInTheDocument();
    });

    it('names the member who created the event under the host when the server gives it (the owner and the admins)', () => {
      renderPage(withBody({ created_by: { cuid: 'u9', name: 'Grace Hopper', username: 'grace', avatar_url: null, can_open: true } }));

      const line = document.querySelector('[data-slot="event-created-by"]');
      expect(line).toHaveTextContent('Created by');
      expect(screen.getByRole('link', { name: 'Grace Hopper' })).toHaveAttribute('href', '/community/tests/member/grace');
      expect(within(screen.getByRole('region', { name: 'Host' })).getByText('Grace Hopper')).toBeInTheDocument();
    });

    it('writes the name of a creator who left the community as text (#1586)', () => {
      renderPage(withBody({ created_by: { cuid: 'u9', name: 'Grace Hopper', username: 'grace', avatar_url: null, can_open: false } }));

      expect(screen.getByText('Grace Hopper')).toBeInTheDocument();
      expect(screen.queryByRole('link', { name: 'Grace Hopper' })).toBeNull();
    });

    it('names no creator when the server gives none', () => {
      renderPage(withBody({ created_by: null }));

      expect(screen.queryByText('Created by')).toBeNull();
    });
  });

  describe('the meeting block (rule 21)', () => {
    const block = () => screen.getByRole('region', { name: 'Meeting' });

    it('gives a member the link "Join the meeting", which opens in a new tab and says so', () => {
      renderPage(withBody({ place: 'Room 2, Main street 1' }));

      const link = within(block()).getByRole('link', { name: 'Join the meeting (Opens in a new tab)' });
      expect(link).toHaveAttribute('href', 'https://meet.example.com/abc');
      expect(link).toHaveAttribute('target', '_blank');
      expect(link).toHaveAttribute('rel', 'noopener noreferrer');
      expect(within(block()).getByText('Room 2, Main street 1')).toBeInTheDocument();
    });

    it.each([
      ['cancelled', { state: 'cancelled' }],
      ['past', { is_past: true }],
      ['past, on a page that is open since before its end', { starts_at: '2026-11-11T07:00:00Z', ends_at: '2026-11-11T08:00:00Z' }],
    ])('keeps the link for a %s event, in the quiet look, because a session can run late', (_name, changes) => {
      const { unmount } = renderPage(withBody());
      expect(within(block()).getByRole('link', { name: /Join the meeting/ })).toHaveClass('bg-secondary');
      unmount();
      renderPage(withBody(changes));

      expect(within(block()).getByRole('link', { name: /Join the meeting/ })).not.toHaveClass('bg-secondary');
    });

    it('keeps the link until 2 hours after the end, then the place alone, and no block without a place (#1937)', () => {
      const ends = { starts_at: '2026-11-11T06:00:00Z', ends_at: '2026-11-11T07:00:00Z', is_past: true };
      const link = () => screen.queryByRole('link', { name: /Join the meeting/ });
      vi.setSystemTime(new Date('2026-11-11T08:59:59Z'));
      const { unmount } = renderPage(withBody({ ...ends, place: 'Room 2' }));
      expect(link()).toBeInTheDocument();
      unmount();

      vi.setSystemTime(new Date('2026-11-11T09:00:00Z'));
      const { unmount: away } = renderPage(withBody({ ...ends, place: 'Room 2' }));
      expect(link()).toBeNull();
      expect(within(block()).getByText('Room 2')).toBeInTheDocument();
      expect(screen.queryByText('Meeting address to come')).toBeNull();
      away();
      const { unmount: again } = renderPage(withBody(ends));
      expect(screen.queryByRole('region', { name: 'Meeting' })).toBeNull();
      again();
      // Who the address was for stays readable
      renderPage(withBody({ ...ends, can_view_location: false, meeting_url: null, can_answer: false }));
      expect(block()).toBeInTheDocument();
    });

    it('never makes a link of an address that is not http or https', () => {
      renderPage(withBody({ meeting_url: NOT_AN_ADDRESS, place: 'Room 2' }));

      expect(within(block()).queryByRole('link')).toBeNull();
      expect(within(block()).getByText('Room 2')).toBeInTheDocument();
    });

    it('says "Meeting address to come" when the address and the place are empty', () => {
      renderPage(withBody({ meeting_url: null, place: null }));

      expect(within(block()).getByText('Meeting address to come')).toBeInTheDocument();
      expect(within(block()).queryByRole('link')).toBeNull();
    });

    it('tells a visitor that the address is for members, with a link to sign in', () => {
      renderPage(withBody({ can_view_location: false, meeting_url: null, place: null }), { reader: 'visitor' });

      expect(within(block()).getByText('The meeting address is for members.')).toBeInTheDocument();
      expect(within(block()).getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
      expect(within(block()).queryByText('Meeting address to come')).toBeNull();
    });

    it('tells an outsider the sentence alone', () => {
      renderPage(withBody({ can_view_location: false, meeting_url: null, place: null }), { reader: 'outsider' });

      expect(within(block()).getByText('The meeting address is for members.')).toBeInTheDocument();
      expect(within(block()).queryByRole('link')).toBeNull();
    });

    // For the members who answer Yes: the server cut the address and the place (#1515)
    const going = (changes: Record<string, unknown> = {}) =>
      withBody({ can_view_location: false, meeting_url: null, place: null, location_visibility: 'going', ...changes });

    it('tells a member of a "going" event that the address is for the members who answer Yes (rule 26)', () => {
      renderPage(going());

      expect(within(block()).getByText('The meeting address is for the members who answer Yes.')).toBeInTheDocument();
      expect(within(block()).queryByRole('link')).toBeNull();
      expect(screen.queryByText(/for the host and the team/)).toBeNull();
    });

    it.each([
      ['a cancelled event', { state: 'cancelled', can_answer: false }],
      ['an event that ended', { is_past: true, can_answer: false }],
    ])('says "answered Yes" when the event takes no answers any more: %s (rule 26)', (_name, changes) => {
      renderPage(going({ ...changes, my_answer: 'no' }));

      expect(within(block()).getByText('The meeting address is for the members who answered Yes.')).toBeInTheDocument();
    });

    it('shows "Join the meeting" and the place after a Yes, when the page gets the event again, and the sentence after a "No" (rule 27)', async () => {
      const set = vi
        .spyOn(knowiiApiClient.communities.events.answer, 'set')
        .mockImplementation((_c, _s, _e, answer) => Promise.resolve({ ok: true, message: '', data: { answer, updated_at: new Date() } }));
      const { rerender } = renderPage(going({ places_left: 28 }));
      const page = (event: SpaceEvent) => (
        <AppDataProvider>
          <EventPage
            community={eventsCommunity}
            space={eventsSpace}
            spaceGroups={[]}
            event={event}
            comments={[]}
            commentsPagination={ONE_PAGE([])}
            permissions={NONE}
            deleteReaderName={null}
            program={null}
            inProgram={null}
          />
          <Toaster />
        </AppDataProvider>
      );

      await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));
      await waitFor(() => expect(shared.reload).toHaveBeenCalledWith(EVENT_ALONE));
      expect(set).toHaveBeenCalledWith('c1', 's1', 'e1', 'yes');
      // The block shows only what it received: nothing changes before the server gives the event again
      expect(within(block()).queryByRole('link')).toBeNull();

      // The answer of the load: the server now gives the address and the place to this member
      rerender(
        page(
          withBody({
            location_visibility: 'going',
            my_answer: 'yes',
            places_left: 27,
            can_view_location: true,
            meeting_url: 'https://meet.example.com/abc',
            place: 'Room 2',
          }),
        ),
      );
      expect(within(block()).getByRole('link', { name: /Join the meeting/ })).toHaveAttribute('href', 'https://meet.example.com/abc');
      expect(within(block()).getByText('Room 2')).toBeInTheDocument();
      expect(screen.getByText('27 places left')).toBeInTheDocument();

      // "No": the server cuts them again
      rerender(page(going({ my_answer: 'no', places_left: 28 })));
      expect(within(block()).queryByRole('link')).toBeNull();
      expect(within(block()).getByText('The meeting address is for the members who answer Yes.')).toBeInTheDocument();
    });

    it('changes nothing for a visitor and for a person who is not a member of a "going" event (rule 28)', () => {
      const forOthers = going({ can_answer: false });
      const { unmount } = renderPage(forOthers, { reader: 'visitor' });
      expect(within(block()).getByText('The meeting address is for members.')).toBeInTheDocument();
      expect(within(block()).getByRole('link', { name: 'Sign in' })).toBeInTheDocument();
      unmount();

      renderPage(forOthers, { reader: 'outsider' });
      expect(within(block()).getByText('The meeting address is for members.')).toBeInTheDocument();
      expect(within(block()).queryByRole('link')).toBeNull();
    });
  });

  describe('the answer of the reader (#1515, rules 1, 11, 13 and 61)', () => {
    const answerCalls = () => [
      vi.spyOn(knowiiApiClient.communities.events.answer, 'get'),
      vi.spyOn(knowiiApiClient.communities.events.answer, 'set'),
      vi.spyOn(knowiiApiClient.communities.events.answer, 'clear'),
      vi.spyOn(knowiiApiClient.communities.events.answers, 'list'),
    ];

    it('puts the answer group after the host and before the meeting block (rule 1)', () => {
      renderPage(withBody({ replay_expected: true, places_left: 28 }));

      const host = screen.getByRole('heading', { level: 2, name: 'Host' });
      const group = screen.getByRole('radiogroup', { name: 'Your answer' });
      const meeting = screen.getByRole('heading', { level: 2, name: 'Meeting' });
      expect(host.compareDocumentPosition(group) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(group.compareDocumentPosition(meeting) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(screen.getByText('28 places left')).toBeInTheDocument();
    });

    it('loads the event alone after a save, and no other prop (rule 11)', async () => {
      vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockResolvedValue({
        ok: true,
        message: '',
        data: { answer: 'no', updated_at: new Date() },
      });
      renderPage(withBody());

      await userEvent.click(screen.getByRole('radio', { name: 'No' }));

      await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Saved: No'));
      expect(shared.reload).toHaveBeenCalledTimes(1);
      expect(shared.reload).toHaveBeenCalledWith(EVENT_ALONE);
    });

    it.each([404, 403])(
      'loads the whole page again when a save answers %i: the server decides what the reader sees (rule 13)',
      async (status) => {
        vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockResolvedValue({ ok: false, status, message: 'Gone', errors: {} });
        renderPage(withBody());

        await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));

        await waitFor(() => expect(shared.reload).toHaveBeenCalledTimes(1));
        expect(shared.reload).toHaveBeenCalledWith(WHOLE_PAGE);
      },
    );

    it('gives a visitor "Sign in to answer" and sends no request to the routes of the answers (rules 19 and 61)', () => {
      const calls = answerCalls();

      renderPage(withBody({ can_view_location: false, meeting_url: null, can_answer: false, replay_expected: true }), {
        reader: 'visitor',
      });

      expect(screen.getByRole('heading', { level: 2, name: 'Your answer' })).toBeInTheDocument();
      expect(screen.getByRole('link', { name: 'Sign in to answer' })).toHaveAttribute('href', '/login');
      expect(screen.queryByRole('radio')).toBeNull();
      expect(screen.queryByRole('button', { name: 'Answers' })).toBeNull();
      for (const call of calls) {
        expect(call).not.toHaveBeenCalled();
      }
    });

    it('gives a person who is not a member no answer group and sends no request (rules 20 and 61)', () => {
      const calls = answerCalls();

      renderPage(withBody({ can_view_location: false, meeting_url: null, can_answer: false }), { reader: 'outsider' });

      expect(screen.queryByText('Your answer')).toBeNull();
      expect(screen.queryByRole('radio')).toBeNull();
      for (const call of calls) {
        expect(call).not.toHaveBeenCalled();
      }
    });

    it('sends no request when the page of a member shows: the answer comes with the event (rule 21)', () => {
      const calls = answerCalls();

      renderPage(withBody({ my_answer: 'yes' }), { permissions: ALL });

      expect(screen.getByRole('radio', { name: 'Yes' })).toBeChecked();
      for (const call of calls) {
        expect(call).not.toHaveBeenCalled();
      }
    });
  });

  describe('"Answers" (#1515, rules 34 and 35)', () => {
    const answers = (yes: number) => ({
      ok: true as const,
      message: '',
      data: {
        items: [{ cuid: 'u2', name: 'Bea Bell', username: 'bea', avatar_url: null }],
        pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: yes },
        counts: { yes, replay: 0, no: 0 },
      },
    });

    it.each([
      ['the host, the owner and the admins', ALL, true],
      ['a moderator who is not the host', MODERATOR, false],
      ['a member', NONE, false],
      // The host of a draft changes it, and a draft has no answers to read
      ['the host of a draft', { ...ALL, canViewAnswers: false }, false],
    ])('shows the button "Answers" next to "Edit" only with the right: %s', (_name, permissions, shown) => {
      renderPage(withBody(), { permissions });

      const button = screen.queryByRole('button', { name: 'Answers' });
      expect(button !== null).toBe(shown);
      if (button) {
        const edit = screen.getByRole('link', { name: 'Edit' });
        expect(edit.parentElement).toBe(button.parentElement);
      }
    });

    it('shows no button to a visitor and to a person who is not a member', () => {
      const { unmount } = renderPage(withBody({ can_view_location: false, meeting_url: null, can_answer: false }), { reader: 'visitor' });
      expect(screen.queryByRole('button', { name: 'Answers' })).toBeNull();
      unmount();

      renderPage(withBody({ can_view_location: false, meeting_url: null, can_answer: false }), { reader: 'outsider' });
      expect(screen.queryByRole('button', { name: 'Answers' })).toBeNull();
    });

    it.each(['{Enter}', ' '])('opens the dialog with the key "%s", and Escape gives the focus back to the button', async (key) => {
      const list = vi.spyOn(knowiiApiClient.communities.events.answers, 'list').mockResolvedValue(answers(1));
      renderPage(withBody(), { permissions: ALL });
      const button = screen.getByRole('button', { name: 'Answers' });
      expect(list).not.toHaveBeenCalled();

      button.focus();
      await userEvent.keyboard(key);

      const dialog = await screen.findByRole('dialog', { name: 'Answers' });
      expect(dialog).toHaveAccessibleDescription('The host, the owner and the admins see this list. Other members do not.');
      expect(await within(dialog).findByRole('link', { name: 'Bea Bell' })).toHaveAttribute('href', '/community/tests/member/bea');
      expect(list).toHaveBeenCalledWith('c1', 's1', 'e1', 'yes', 20, 0);

      await userEvent.keyboard('{Escape}');
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await waitFor(() => expect(button).toHaveFocus());
    });

    it('closes the dialog and loads the page again when the list is no longer for the reader (rule 42)', async () => {
      vi.spyOn(knowiiApiClient.communities.events.answers, 'list').mockResolvedValue({
        ok: false,
        status: 403,
        message: 'This action is unauthorized.',
        errors: {},
      });
      renderPage(withBody(), { permissions: ALL });

      await userEvent.click(screen.getByRole('button', { name: 'Answers' }));

      await waitFor(() => expect(shared.reload).toHaveBeenCalledTimes(1));
      expect(shared.reload).toHaveBeenCalledWith(WHOLE_PAGE);
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });
  });

  describe('the actions (rule 22)', () => {
    it.each(['member', 'outsider', 'visitor'] as const)('shows no action to a %s without a right', (reader) => {
      renderPage(withBody(reader === 'member' ? {} : { can_view_location: false, meeting_url: null }), { reader });

      expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Event actions' })).toBeNull();
    });

    it('gives the host of a published event "Edit" and the menu: cancel, back to draft, duplicate, delete', async () => {
      renderPage(withBody(), { permissions: ALL });

      expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute(
        'href',
        '/community/tests/space/office-hours/event/weekly-review/edit',
      );
      expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
      await openMenu();
      expect(menuEntries()).toEqual(['Cancel event', 'Back to draft', 'Duplicate', 'Delete']);
    });

    it('gives the host of a draft "Edit", "Publish", and the menu: duplicate, delete', async () => {
      renderPage(withBody({ state: 'draft' }), { permissions: ALL });

      expect(screen.getByRole('link', { name: 'Edit' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Publish' })).toBeInTheDocument();
      await openMenu();
      expect(menuEntries()).toEqual(['Duplicate', 'Delete']);
    });

    it('gives the host of a cancelled event the menu: publish again, duplicate, delete', async () => {
      renderPage(withBody({ state: 'cancelled' }), { permissions: ALL });

      await openMenu();
      expect(menuEntries()).toEqual(['Publish again', 'Duplicate', 'Delete']);
    });

    it('does not offer "Back to draft" once the event started', async () => {
      renderPage(
        withBody({
          starts_at: new Date(EVENT_TEST_NOW.getTime() - 600_000).toISOString(),
          ends_at: new Date(EVENT_TEST_NOW.getTime() + 600_000).toISOString(),
        }),
        {
          permissions: ALL,
        },
      );

      await openMenu();
      expect(menuEntries()).toEqual(['Cancel event', 'Duplicate', 'Delete']);
    });

    it('gives a moderator the menu with "Cancel event" and "Delete", and no "Edit": they cannot open the form', async () => {
      renderPage(withBody(), { permissions: MODERATOR });

      expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
      await openMenu();
      expect(menuEntries()).toEqual(['Cancel event', 'Delete']);
    });

    it('gives a host who may not create in the space no "Duplicate"', async () => {
      renderPage(withBody(), { permissions: { ...ALL, canDuplicate: false } });

      await openMenu();
      expect(menuEntries()).toEqual(['Cancel event', 'Back to draft', 'Delete']);
    });

    it('publishes a draft, says so and loads the page again', async () => {
      const setState = vi
        .spyOn(knowiiApiClient.communities.events, 'setState')
        .mockResolvedValue({ ok: true, message: '', data: withBody() });
      renderPage(withBody({ state: 'draft' }), { permissions: ALL });

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      expect(setState).toHaveBeenCalledWith('c1', 's1', 'e1', 'published');
      await waitFor(() => expect(shared.reload).toHaveBeenCalled());
      expect(await screen.findByText('Event published')).toBeInTheDocument();
    });

    it('gives the focus to the button of the menu when "Publish" goes away with the draft', async () => {
      vi.spyOn(knowiiApiClient.communities.events, 'setState').mockResolvedValue({ ok: true, message: '', data: withBody() });
      shared.user = { cuid: 'me', time_zone: 'America/New_York' };
      const tree = (event: SpaceEvent) => (
        <AppDataProvider>
          <EventPage
            community={eventsCommunity}
            space={eventsSpace}
            spaceGroups={[]}
            event={event}
            comments={[]}
            commentsPagination={ONE_PAGE([])}
            permissions={ALL}
            deleteReaderName={null}
            program={null}
            inProgram={null}
          />
        </AppDataProvider>
      );
      const { rerender } = render(tree(withBody({ state: 'draft' })));

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(shared.reload).toHaveBeenCalled());
      // The page loads again: the event is published, and the button "Publish" is gone
      rerender(tree(withBody()));

      expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
      await waitFor(() => expect(screen.getByRole('button', { name: 'Event actions' })).toHaveFocus());
    });

    it('asks before a cancel, with the words of the question, and cancels only after the yes', async () => {
      const setState = vi
        .spyOn(knowiiApiClient.communities.events, 'setState')
        .mockResolvedValue({ ok: true, message: '', data: withBody({ state: 'cancelled' }) });
      renderPage(withBody(), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Cancel event' }));
      const dialog = await screen.findByRole('dialog', { name: 'Cancel this event?' });
      expect(within(dialog).getByText('It stays visible with the label Cancelled.')).toBeInTheDocument();
      expect(setState).not.toHaveBeenCalled();

      await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel event' }));

      expect(setState).toHaveBeenCalledWith('c1', 's1', 'e1', 'cancelled');
      await waitFor(() => expect(shared.reload).toHaveBeenCalled());
      expect(await screen.findByText('Event cancelled')).toBeInTheDocument();
    });

    it('changes nothing when the reader keeps the event', async () => {
      const setState = vi.spyOn(knowiiApiClient.communities.events, 'setState');
      renderPage(withBody(), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Cancel event' }));
      const dialog = await screen.findByRole('dialog', { name: 'Cancel this event?' });
      await userEvent.click(within(dialog).getByRole('button', { name: 'Keep the event' }));

      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(setState).not.toHaveBeenCalled();
      expect(shared.reload).not.toHaveBeenCalled();
    });

    it('asks before a delete, then goes back to the space: the host gives no rule for their own event', async () => {
      const remove = vi.spyOn(knowiiApiClient.communities.events, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
      renderPage(withBody({ host: MY_HOST }), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this event?' });
      // #1516: the delete takes the comments and the answers with it
      expect(
        within(dialog).getByText('Its comments and the answers of members are deleted too. This cannot be undone.'),
      ).toBeInTheDocument();
      expect(within(dialog).queryByText(/Which rule does it break/)).toBeNull();
      expect(remove).not.toHaveBeenCalled();

      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

      expect(remove).toHaveBeenCalledWith('c1', 's1', 'e1', {});
      await waitFor(() => expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours'));
      // The text of a toast moves into its live region after a moment: the element that was found can be gone
      await screen.findByText('Event deleted');
    });

    it.each([
      ['the host', ALL, MY_HOST],
      // The delete of the event of another host names a rule, and takes one step (#1394)
      ['a moderator, for an event without a host,', MODERATOR, null],
    ])(
      'offers %s to cancel first an event that members still expect, and its "Cancel event" cancels it (#1516)',
      async (_name, permissions, host) => {
        const setState = vi
          .spyOn(knowiiApiClient.communities.events, 'setState')
          .mockResolvedValue({ ok: true, message: '', data: withBody({ state: 'cancelled' }) });
        const remove = vi.spyOn(knowiiApiClient.communities.events, 'delete');
        const { container } = renderPage(withBody({ host }), { permissions: { ...permissions, mustCancelBeforeDelete: true } });

        await openMenu();
        await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
        const dialog = await screen.findByRole('dialog', { name: 'Cancel this event first?' });
        expect(within(dialog).getByText('Members answered Yes or Replay only. Cancel it first, so members are told.')).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Keep the event' })).toHaveFocus();
        expect(within(dialog).queryByRole('button', { name: 'Delete' })).toBeNull();
        const results = await axe.run(container.ownerDocument.body, {
          rules: { 'color-contrast': { enabled: false }, region: { enabled: false } },
        });
        expect(results.violations).toEqual([]);

        await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel event' }));

        expect(setState).toHaveBeenCalledWith('c1', 's1', 'e1', 'cancelled');
        expect(remove).not.toHaveBeenCalled();
        await waitFor(() => expect(shared.reload).toHaveBeenCalled());
        expect(await screen.findByText('Event cancelled')).toBeInTheDocument();
      },
    );

    it('shows the words of the server when a delete is refused after the page loaded (#1516)', async () => {
      vi.spyOn(knowiiApiClient.communities.events, 'delete').mockResolvedValue({
        ok: false,
        status: 422,
        message: 'Cancel it first, so members are told.',
        errors: {},
      });
      renderPage(withBody({ host: MY_HOST }), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this event?' });
      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

      await waitFor(() =>
        expect(document.querySelector('[data-slot="event-actions-error"]')).toHaveTextContent('Cancel it first, so members are told.'),
      );
      expect(shared.visit).not.toHaveBeenCalled();
    });

    it('asks for the rule and a note to delete the event of another host, who reads both (#1394)', async () => {
      const remove = vi
        .spyOn(knowiiApiClient.communities.events, 'delete')
        .mockResolvedValueOnce({ ok: false, status: 400, message: 'Invalid', errors: { note: ['The note is too long.'] } })
        .mockResolvedValue({ ok: true, message: '', data: undefined });
      renderPage(withBody(), { permissions: MODERATOR, deleteReaderName: 'Ada Lovelace' });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this event?' });
      expect(within(dialog).getByText(/^Ada Lovelace will read the rule and your note/)).toBeInTheDocument();
      // "Cancel" could mean the cancel of the event: the button says what it does
      expect(within(dialog).queryByRole('button', { name: 'Cancel' })).toBeNull();
      // The dialog opens from a menu: it takes the focus
      await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Keep the event' })).toHaveFocus());
      const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
      expect(results.violations).toEqual([]);

      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
      expect(await within(dialog).findByText('Choose the rule that it breaks.')).toBeInTheDocument();
      expect(remove).not.toHaveBeenCalled();

      await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
      await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
      // A refusal of a field shows in the dialog, which stays open
      expect(await within(dialog).findByText('The note is too long.')).toBeInTheDocument();
      expect(document.querySelector('[data-slot="event-actions-error"]')).toBeEmptyDOMElement();

      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
      expect(remove).toHaveBeenLastCalledWith('c1', 's1', 'e1', { ground: 'policy_spam', note: null });
      await waitFor(() => expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours'));
    });

    it('asks for no rule to delete the event of a deleted account: nobody reads it (#1394)', async () => {
      renderPage(withBody({ host: null }), { permissions: MODERATOR });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this event?' });
      expect(within(dialog).queryByText(/Which rule does it break/)).toBeNull();
    });

    it('asks for the rule of the own event too when another person reads it (#1394)', async () => {
      const remove = vi.spyOn(knowiiApiClient.communities.events, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
      renderPage(withBody({ host: MY_HOST }), { permissions: ALL, deleteReaderName: 'Grace Hopper' });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this event?' });
      expect(within(dialog).getByText(/^Grace Hopper will read the rule and your note/)).toBeInTheDocument();
      await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
      await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

      expect(remove).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { ground: 'policy_spam', note: null });
      await waitFor(() => expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours'));
    });

    it('says that a rule is asked, and gets the page again, when the server asks for one after the page loaded', async () => {
      vi.spyOn(knowiiApiClient.communities.events, 'delete').mockResolvedValue({
        ok: false,
        status: 400,
        message: 'Choose the rule that it breaks.',
        errors: { ground: ['Choose the rule that it breaks.'] },
      });
      renderPage(withBody({ host: MY_HOST }), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this event?' });
      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(document.querySelector('[data-slot="event-actions-error"]')).toHaveTextContent('Choose the rule that it breaks.');
      expect(shared.reload).toHaveBeenCalledExactlyOnceWith(WHOLE_PAGE);
      expect(shared.visit).not.toHaveBeenCalled();
    });

    describe('"Report this event" (#1394, reports design 6.1)', () => {
      it('is the only entry of the menu for a member without a right, and names the event and its host', async () => {
        shared.canReport.mockReturnValue(true);
        renderPage(withBody());

        await openMenu();
        expect(menuEntries()).toEqual(['Report this event']);
        const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
        expect(results.violations).toEqual([]);
        await userEvent.click(screen.getByRole('menuitem', { name: 'Report this event' }));

        const target = { kind: 'event', cuid: 'e1', author: { name: 'Ada Lovelace', username: 'ada' } };
        expect(shared.canReport).toHaveBeenCalledWith(target);
        // The focus comes back to the button of the menu once the dialog is closed
        expect(shared.report).toHaveBeenCalledExactlyOnceWith(target, screen.getByRole('button', { name: 'Event actions' }));
        expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
      });

      it('comes last for the team, after the actions on the event', async () => {
        shared.canReport.mockReturnValue(true);
        renderPage(withBody(), { permissions: MODERATOR });

        await openMenu();
        expect(menuEntries()).toEqual(['Cancel event', 'Delete', 'Report this event']);
      });

      it('has no author for the event of a deleted account', async () => {
        shared.canReport.mockReturnValue(true);
        renderPage(withBody({ host: null }));

        expect(shared.canReport).toHaveBeenCalledWith({ kind: 'event', cuid: 'e1', author: null });
      });

      it('is not there for a reader who cannot report the event: its host, or a person who is not a member', async () => {
        renderPage(withBody({ host: MY_HOST }), { permissions: ALL });

        await openMenu();
        expect(menuEntries()).toEqual(['Cancel event', 'Back to draft', 'Duplicate', 'Delete']);
      });
    });

    it('publishes a cancelled event again and puts a published event back to draft, without a question', async () => {
      const setState = vi
        .spyOn(knowiiApiClient.communities.events, 'setState')
        .mockResolvedValue({ ok: true, message: '', data: withBody() });
      const { unmount } = renderPage(withBody({ state: 'cancelled' }), { permissions: ALL });
      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Publish again' }));
      expect(setState).toHaveBeenLastCalledWith('c1', 's1', 'e1', 'published');
      await waitFor(() => expect(shared.reload).toHaveBeenCalledTimes(1));
      unmount();

      renderPage(withBody(), { permissions: ALL });
      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Back to draft' }));
      expect(setState).toHaveBeenLastCalledWith('c1', 's1', 'e1', 'draft');
      await waitFor(() => expect(shared.reload).toHaveBeenCalledTimes(2));
      expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('duplicates the event and opens the form of the copy', async () => {
      const duplicate = vi.spyOn(knowiiApiClient.communities.events, 'duplicate').mockResolvedValue({
        ok: true,
        message: '',
        data: eventFixture('e2', 'Weekly review', { slug: 'weekly-review-2', state: 'draft' }),
      });
      renderPage(withBody(), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Duplicate' }));

      expect(duplicate).toHaveBeenCalledWith('c1', 's1', 'e1');
      await waitFor(() => expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review-2/edit'));
    });

    it('keeps the alert of a refusal in the page before the first refusal, empty and never with display none', () => {
      renderPage(withBody(), { permissions: ALL });

      // An empty region that is `display: none` is not in the accessibility tree: a screen reader can lose its first text
      const alert = document.querySelector('[data-slot="event-actions-error"]');
      expect(alert).toHaveAttribute('role', 'alert');
      expect(alert).toBeEmptyDOMElement();
      expect(alert).toHaveClass('empty:sr-only');
      expect(alert).not.toHaveClass('empty:hidden');
      expect(alert).not.toHaveClass('hidden');
    });

    it('shows the words of the server in an alert when a change is refused (422)', async () => {
      vi.spyOn(knowiiApiClient.communities.events, 'setState').mockResolvedValue({
        ok: false,
        status: 422,
        message: 'An event that started cannot go back to draft. Cancel it instead.',
        errors: {},
      });
      renderPage(withBody(), { permissions: ALL });

      await openMenu();
      await userEvent.click(screen.getByRole('menuitem', { name: 'Back to draft' }));

      const alert = await screen.findByText('An event that started cannot go back to draft. Cancel it instead.');
      expect(alert).toHaveAttribute('role', 'alert');
      expect(shared.reload).not.toHaveBeenCalled();
    });

    it.each([
      ['the owner', { planUrl: '/tests/plan' }, 1],
      ['the host', {}, 0],
    ])(
      'shows the words of the plan when a publication is refused, with the way to the plans for the owner only: %s',
      async (_who, more, links) => {
        const message = 'The words of the server about the live rooms.';
        const setState = vi
          .spyOn(knowiiApiClient.communities.events, 'setState')
          .mockResolvedValueOnce({
            ok: false,
            status: 403,
            message,
            errors: { has_room: [message] },
            isRule: true,
            isOfPlan: true,
            ...more,
          })
          .mockResolvedValueOnce({ ok: false, status: 422, message: 'Something else.', errors: {} });
        const { container } = renderPage(withBody({ state: 'draft', has_room: true }), { permissions: ALL });
        const alert = document.querySelector<HTMLElement>('[data-slot="event-actions-error"]') as HTMLElement;
        expect(alert).toBeEmptyDOMElement();

        await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
        expect(await screen.findAllByText(message)).toHaveLength(1);
        expect(alert).toHaveTextContent(message);
        expect(alert).toHaveAttribute('role', 'alert');
        const plans = within(alert).queryAllByRole('link', { name: 'See the plans' });
        expect(plans.map((link) => link.getAttribute('href'))).toEqual(links === 1 ? ['/tests/plan'] : []);
        expect(screen.getByRole('button', { name: 'Publish' })).toHaveFocus();
        expect(shared.reload).not.toHaveBeenCalled();
        expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

        // The next words take their place
        await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
        await waitFor(() => expect(alert.textContent).toBe('Something else.'));
        expect(setState).toHaveBeenCalledTimes(2);
      },
    );

    it('takes the words of the plan away with the next press (#1910)', async () => {
      const message = 'The words of the server about the live rooms.';
      let answer: (value: { ok: true; message: string; data: SpaceEvent }) => void = () => undefined;
      vi.spyOn(knowiiApiClient.communities.events, 'setState')
        .mockResolvedValueOnce({ ok: false, status: 403, message, errors: { has_room: [message] }, isRule: true, isOfPlan: true })
        .mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
      const event = withBody({ state: 'draft', has_room: true });
      renderPage(event, { permissions: ALL });
      const alert = document.querySelector<HTMLElement>('[data-slot="event-actions-error"]') as HTMLElement;
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(alert).toHaveTextContent(message));
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      expect(alert).toBeEmptyDOMElement();
      await act(async () => answer({ ok: true, message: '', data: { ...event, state: 'published' } }));
      expect(alert).toBeEmptyDOMElement();
    });

    it('keeps the focus on "Publish" while it works, and sends one request for two clicks', async () => {
      let answer: (value: { ok: true; message: string; data: SpaceEvent }) => void = () => undefined;
      const setState = vi.spyOn(knowiiApiClient.communities.events, 'setState').mockImplementation(
        () =>
          new Promise((resolve) => {
            answer = resolve;
          }),
      );
      renderPage(withBody({ state: 'draft' }), { permissions: ALL });
      const publish = screen.getByRole('button', { name: 'Publish' });

      await userEvent.click(publish);
      await userEvent.click(publish);

      expect(setState).toHaveBeenCalledTimes(1);
      expect(publish).toHaveFocus();
      expect(publish).toHaveAttribute('aria-busy', 'true');
      expect(publish).not.toBeDisabled();
      await act(async () => answer({ ok: true, message: '', data: withBody() }));
    });
  });

  describe('live updates (rule 23)', () => {
    const channel = 'community.c1.space.s1';
    const emit = (name: string, eventCuid: string) =>
      act(() => emitSocketEvent(channel, name, { space_cuid: 's1', event_cuid: eventCuid }));

    it('loads the page again when this event changes or goes away: the server decides what the reader sees', () => {
      renderPage(withBody());

      emit('space.event.updated', 'e1');
      expect(shared.reload).toHaveBeenCalledTimes(1);
      emit('space.event.deleted', 'e1');
      expect(shared.reload).toHaveBeenCalledTimes(2);
    });

    it('says once that the event is not here any more when its reload is refused, and leads to the home of the community', async () => {
      const path = window.location.pathname;
      window.history.replaceState(null, '', '/community/tests/space/office-hours/event/weekly-review');
      try {
        reloadWorked();
        renderPage(withBody());
        // The event goes: by the live update, then after a lost connection
        emit('space.event.deleted', 'e1');
        act(() => dropAndReconnect(channel));

        for (const [options] of shared.reload.mock.calls) {
          act(() => expect(options.onHttpException({ status: 404, data: null })).toBe(false));
        }

        expect(shared.reload.mock.calls.length).toBeGreaterThan(1);
        expect(shared.visit).toHaveBeenCalledExactlyOnceWith(
          eventsRoute('communities.show', { communitySlug: 'tests' }),
          expect.objectContaining({ replace: true }),
        );
        expect(await screen.findAllByText('This event is not here any more.')).toHaveLength(1);
      } finally {
        window.history.replaceState(null, '', path);
      }
    });

    it('says one time that the page could not refresh, and again after a reload that worked', async () => {
      reloadWorked();
      renderPage(withBody());
      emit('space.event.updated', 'e1');
      const [options] = shared.reload.mock.calls.at(-1) ?? [];
      const messages = () => screen.queryAllByText('This page could not refresh. It stays as it is.');
      const fails = () => act(() => expect(options.onHttpException({ status: 503, data: '' })).toBe(false));

      fails();
      fails();
      expect(messages()).toHaveLength(1);

      act(() => options.onSuccess());
      fails();
      expect(messages()).toHaveLength(2);
      expect(shared.visit).not.toHaveBeenCalled();
    });

    it('loads the page of a draft again when its host publishes it: an admin no longer reads "Draft"', () => {
      // The publication of a draft sends `space.event.created` on the space channel
      renderPage(withBody({ state: 'draft' }));
      expect(screen.getByText('Draft. Only the host, the owner and the admins see it.')).toBeInTheDocument();

      emit('space.event.created', 'e1');
      expect(shared.reload).toHaveBeenCalledTimes(1);
      // Not for another event that was published
      emit('space.event.created', 'e2');
      expect(shared.reload).toHaveBeenCalledTimes(1);
    });

    it('loads the page again when the connection comes back, once for a connection that drops many times', () => {
      const comments = vi.spyOn(knowiiApiClient.communities.comments, 'list').mockReturnValue(new Promise(() => undefined));
      renderPage(withBody());
      expect(shared.reload).not.toHaveBeenCalled();

      act(() => dropAndReconnect(channel));
      act(() => dropAndReconnect(channel));

      expect(shared.reload).toHaveBeenCalledExactlyOnceWith(WHOLE_PAGE);
      // The comments read theirs themselves
      expect(comments).toHaveBeenCalledOnce();
    });

    it('says under the answer what becomes of a planned replay for this reader: a muted space, and who publishes it', () => {
      const event = withBody({ my_answer: 'replay', replay: replayFixture({ state: 'planned' }) });
      const { unmount } = renderPage(event, { isMuted: true });
      expect(screen.getByText(/^The replay comes on this page/)).toHaveTextContent('You muted this space, so we do not tell you.');
      unmount();
      renderPage(event, { permissions: ALL });
      expect(screen.getByText(/^The replay comes on this page/)).toHaveTextContent(/publishes it\.$/);
    });

    it.each([
      ['the people who run the event, when a replay that is not published changed', ALL],
      ['a person who went out of a film, when it is gone', undefined],
    ])('loads the page again for %s', (_who, permissions) => {
      // The signal comes on the channel of the person: the members of the space hear nothing (ADR 0096)
      const change = (eventCuid: string) =>
        act(() => emitSocketEvent('user.me', 'event.replay.changed', { community_cuid: 'c1', event_cuid: eventCuid }));
      renderPage(withBody(), permissions === undefined ? {} : { permissions });

      change('e2');
      expect(shared.reload).not.toHaveBeenCalled();
      change('e1');
      expect(shared.reload).toHaveBeenCalledExactlyOnceWith(WHOLE_PAGE);
    });

    it('does nothing for another event', () => {
      renderPage(withBody());

      emit('space.event.updated', 'e2');
      emit('space.event.deleted', 'e2');

      expect(shared.reload).not.toHaveBeenCalled();
    });

    it('never listens for a visitor', () => {
      renderPage(withBody({ can_view_location: false, meeting_url: null }), { reader: 'visitor' });

      emit('space.event.updated', 'e1');
      emit('space.event.answers.changed', 'e1');
      act(() => dropAndReconnect(channel));

      expect(shared.reload).not.toHaveBeenCalled();
    });

    describe('the places changed (#1515, rules 55 and 56)', () => {
      // The signal names the event only: no member
      const places = (eventCuid: string) =>
        act(() => emitSocketEvent(channel, 'space.event.answers.changed', { space_cuid: 's1', event_cuid: eventCuid }));

      it('loads the event alone again for this event, and nothing for another event (rule 55)', () => {
        renderPage(withBody({ places_left: 28 }));

        places('e2');
        expect(shared.reload).not.toHaveBeenCalled();

        places('e1');
        expect(shared.reload).toHaveBeenCalledTimes(1);
        expect(shared.reload).toHaveBeenCalledWith(EVENT_ALONE);
      });

      it('keeps the dialog "Answers" open, the focus, the status and the alert of the answer group (rule 55)', async () => {
        vi.spyOn(knowiiApiClient.communities.events.answers, 'list').mockResolvedValue({
          ok: true,
          message: '',
          data: {
            items: [{ cuid: 'u2', name: 'Bea Bell', username: 'bea', avatar_url: null }],
            pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 },
            counts: { yes: 1, replay: 0, no: 0 },
          },
        });
        vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockResolvedValue({
          ok: false,
          status: 422,
          message: 'This event is full.',
          errors: {},
        });
        const { rerender } = renderPage(withBody({ places_left: 1 }), { permissions: ALL });
        const page = (event: SpaceEvent) => (
          <AppDataProvider>
            <EventPage
              community={eventsCommunity}
              space={eventsSpace}
              spaceGroups={[]}
              event={event}
              comments={[]}
              commentsPagination={ONE_PAGE([])}
              permissions={ALL}
              deleteReaderName={null}
              program={null}
              inProgram={null}
            />
            <Toaster />
          </AppDataProvider>
        );

        // A refused Yes: the alert of the group is there, and the focus is in the group
        await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));
        const alert = () => screen.getAllByRole('alert').find((element) => element.textContent === 'This event is full.');
        await waitFor(() => expect(alert()).toBeDefined());
        const focused = document.activeElement;
        shared.reload.mockClear();

        places('e1');
        // The server gives the event again: no place is left
        rerender(page(withBody({ places_left: 0 })));

        expect(shared.reload).toHaveBeenCalledTimes(1);
        expect(shared.reload).toHaveBeenCalledWith(EVENT_ALONE);
        expect(alert()).toBeDefined();
        expect(document.activeElement).toBe(focused);
        expect(screen.getByText('Full')).toBeInTheDocument();

        // The dialog stays open over the same signal
        await userEvent.click(screen.getByRole('button', { name: 'Answers' }));
        const dialog = await screen.findByRole('dialog', { name: 'Answers' });
        expect(await within(dialog).findByRole('link', { name: 'Bea Bell' })).toBeInTheDocument();
        const inDialog = document.activeElement;
        places('e1');
        rerender(page(withBody({ places_left: 0, updated_at: '2026-11-11T08:00:00.000000Z' })));
        expect(screen.getByRole('dialog', { name: 'Answers' })).toBeInTheDocument();
        expect(within(dialog).getByRole('link', { name: 'Bea Bell' })).toBeInTheDocument();
        expect(document.activeElement).toBe(inDialog);
      });

      it('keeps "Saved: Yes" in the status of the group when the signal comes after the save (rule 55)', async () => {
        vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockResolvedValue({
          ok: true,
          message: '',
          data: { answer: 'yes', updated_at: new Date() },
        });
        renderPage(withBody({ places_left: 28 }));

        await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));
        await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Saved: Yes'));
        places('e1');

        expect(screen.getByRole('status')).toHaveTextContent('Saved: Yes');
        expect(screen.getByRole('radio', { name: 'Yes' })).toHaveFocus();
      });

      it('saves nothing when the signal comes while the question "Give up your place?" is open: the event loads, the question stays', async () => {
        const set = vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockResolvedValue({
          ok: true,
          message: '',
          data: { answer: 'no', updated_at: new Date() },
        });
        const { rerender } = renderPage(withBody({ places_left: 0, my_answer: 'yes' }));

        // A member with a Yes on a full event leaves it: the page asks first
        await userEvent.click(screen.getByRole('radio', { name: 'No' }));
        const dialog = await screen.findByRole('dialog', { name: 'Give up your place?' });
        expect(set).not.toHaveBeenCalled();

        // Another member left: a place is free. The page gets the event, and sends no answer by itself
        places('e1');
        rerender(
          <AppDataProvider>
            <EventPage
              community={eventsCommunity}
              space={eventsSpace}
              spaceGroups={[]}
              event={withBody({ places_left: 1, my_answer: 'yes' })}
              comments={[]}
              commentsPagination={ONE_PAGE([])}
              permissions={NONE}
              deleteReaderName={null}
              program={null}
              inProgram={null}
            />
            <Toaster />
          </AppDataProvider>,
        );
        expect(shared.reload).toHaveBeenCalledTimes(1);
        expect(shared.reload).toHaveBeenCalledWith(EVENT_ALONE);
        expect(set).not.toHaveBeenCalled();
        expect(screen.getByRole('dialog', { name: 'Give up your place?' })).toBe(dialog);

        // The member confirms: one save, then one load of the event
        await userEvent.click(within(dialog).getByRole('button', { name: 'Give up my place' }));
        expect(set).toHaveBeenCalledTimes(1);
        expect(set).toHaveBeenCalledWith('c1', 's1', 'e1', 'no');
        await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Saved: No'));
        expect(shared.reload).toHaveBeenCalledTimes(2);
        expect(shared.reload).toHaveBeenLastCalledWith(EVENT_ALONE);
      });

      it('does one load, after the save, when the signal comes while the answer is saved (rule 56)', async () => {
        let answer: (result: { ok: true; message: string; data: { answer: 'yes'; updated_at: Date } }) => void = () => undefined;
        vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockImplementation(
          () =>
            new Promise((resolve) => {
              answer = resolve;
            }),
        );
        renderPage(withBody({ places_left: 28 }));

        await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));
        // The server sends the signal of this very answer before it answers the request
        places('e1');
        expect(shared.reload).not.toHaveBeenCalled();

        await act(async () => answer({ ok: true, message: '', data: { answer: 'yes', updated_at: new Date() } }));

        expect(shared.reload).toHaveBeenCalledTimes(1);
        expect(shared.reload).toHaveBeenCalledWith(EVENT_ALONE);

        // A signal after the save is a change of another member: the event loads again
        places('e1');
        expect(shared.reload).toHaveBeenCalledTimes(2);
      });
    });
  });

  describe('one load at a time (#1515): an older event never lands after a newer one', () => {
    const channel = 'community.c1.space.s1';
    const signal = (name: string) => act(() => emitSocketEvent(channel, name, { space_cuid: 's1', event_cuid: 'e1' }));
    const places = () => signal('space.event.answers.changed');

    interface LoadOptions {
      only?: string[];
      onCancelToken?: (token: { cancel: () => void }) => void;
      onSuccess?: () => void;
      onFinish?: () => void;
    }
    interface Load {
      options: LoadOptions;
      cancelled: boolean;
      ended: boolean;
    }
    // The loads that the page started, in their order
    const loads: Load[] = [];
    const load = (index: number) => loads[index] as Load;

    beforeEach(() => {
      loads.length = 0;
      // The router as Inertia 3.11 runs a load (`Request.send` and `Request.cancel` of @inertiajs/core): it gives the
      // cancel function before `reload` returns, and a cancelled load is aborted and ends (onFinish) without a success
      shared.reload.mockImplementation((options: LoadOptions = {}) => {
        const started: Load = { options, cancelled: false, ended: false };
        loads.push(started);
        options.onCancelToken?.({
          cancel: () => {
            if (started.ended) {
              return;
            }
            started.cancelled = true;
            started.ended = true;
            options.onFinish?.();
          },
        });
      });
    });
    afterEach(() => {
      shared.reload.mockReset();
    });

    const page = (event: SpaceEvent) => (
      <AppDataProvider>
        <EventPage
          community={eventsCommunity}
          space={eventsSpace}
          spaceGroups={[]}
          event={event}
          comments={[]}
          commentsPagination={ONE_PAGE([])}
          permissions={NONE}
          deleteReaderName={null}
          program={null}
          inProgram={null}
        />
        <Toaster />
      </AppDataProvider>
    );
    /**
     * The answer of the server to a load arrives: the page gets its event, but never from a load that was cancelled
     */
    const land = (started: Load, rerender: (tree: React.ReactElement) => void, event: SpaceEvent) => {
      if (started.cancelled || started.ended) {
        return false;
      }
      act(() => rerender(page(event)));
      started.ended = true;
      started.options.onSuccess?.();
      started.options.onFinish?.();
      return true;
    };
    const slowSave = () => {
      let answer: (result: { ok: true; message: string; data: { answer: 'yes'; updated_at: Date } }) => void = () => undefined;
      vi.spyOn(knowiiApiClient.communities.events.answer, 'set').mockImplementation(
        () =>
          new Promise((resolve) => {
            answer = resolve;
          }),
      );
      return async () => act(async () => answer({ ok: true, message: '', data: { answer: 'yes', updated_at: new Date() } }));
    };

    it('cancels load A when a save starts, starts load B after the save, and only B lands', async () => {
      const endSave = slowSave();
      const { rerender } = renderPage(withBody({ places_left: 28 }));

      // Load A: the places changed. The server reads the event before the answer of the reader exists
      places();
      expect(loads).toHaveLength(1);
      expect(load(0).options.only).toEqual(['event']);
      expect(load(0).cancelled).toBe(false);

      // The save starts: A is cancelled, and no load starts while the save runs
      await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));
      expect(load(0).cancelled).toBe(true);
      places();
      expect(loads).toHaveLength(1);

      // The save ends: load B starts
      await endSave();
      expect(loads).toHaveLength(2);
      expect(load(1).options.only).toEqual(['event']);
      expect(load(1).cancelled).toBe(false);

      // A holds the event of before the answer. It arrives last and never lands; B lands
      expect(land(load(1), rerender, withBody({ my_answer: 'yes', places_left: 27 }))).toBe(true);
      expect(land(load(0), rerender, withBody({ my_answer: null, places_left: 28 }))).toBe(false);
      expect(screen.getByRole('radio', { name: 'Yes' })).toBeChecked();
      expect(screen.getByText('27 places left')).toBeInTheDocument();
      expect(screen.getByRole('status')).toHaveTextContent('Saved: Yes');
    });

    it('cancels the load that runs when a new load starts, and leaves a load that ended alone', () => {
      const { rerender } = renderPage(withBody({ places_left: 28 }));

      places();
      places();
      expect(loads).toHaveLength(2);
      expect(load(0).cancelled).toBe(true);
      expect(load(1).cancelled).toBe(false);

      // The second load lands: the next one has nothing to cancel
      expect(land(load(1), rerender, withBody({ places_left: 27 }))).toBe(true);
      places();
      expect(loads).toHaveLength(3);
      expect(load(1).cancelled).toBe(false);
      expect(load(2).cancelled).toBe(false);
    });

    it('loads the whole page in place of a load of the whole page that it cancelled, until one lands', () => {
      const { rerender } = renderPage(withBody({ places_left: 28 }));

      // The event changed: every prop. Then the places changed: the event alone would lose the other props
      signal('space.event.updated');
      expect(load(0).options.only).toBeUndefined();
      places();
      expect(load(0).cancelled).toBe(true);
      expect(load(1).options.only).toBeUndefined();

      // The whole page landed: the next load of the places is of the event alone
      expect(land(load(1), rerender, withBody({ places_left: 27 }))).toBe(true);
      places();
      expect(load(2).options.only).toEqual(['event']);
    });

    it('does one load of the whole page after the save, when the event changed while the answer was saved', async () => {
      const endSave = slowSave();
      renderPage(withBody({ places_left: 28 }));

      await userEvent.click(screen.getByRole('radio', { name: 'Yes' }));
      signal('space.event.updated');
      places();
      expect(loads).toHaveLength(0);

      await endSave();
      expect(loads).toHaveLength(1);
      expect(load(0).options.only).toBeUndefined();
    });
  });

  describe('accessibility (design 11.6)', () => {
    const cover = {
      cuid: 'up1',
      url: '/uploads/cover.webp',
      mime_type: 'image/webp',
      width: 1600,
      height: 900,
      size_bytes: 1000,
      alt: 'x',
    };

    it.each([
      ['the host of a draft', withBody({ state: 'draft', cover, cover_alt: 'The team', can_answer: false }), { permissions: ALL }],
      ['a member of a cancelled event', withBody({ state: 'cancelled', place: 'Room 2', can_answer: false, my_answer: 'yes' }), {}],
      ['a member who did not answer an event with a limit and a replay', withBody({ replay_expected: true, places_left: 28 }), {}],
      [
        'a member who answered Yes on a "going" event',
        withBody({ replay_expected: true, places_left: 27, my_answer: 'yes', location_visibility: 'going' }),
        {},
      ],
      ['a member of a full event', withBody({ replay_expected: true, places_left: 0 }), {}],
      ['the host of a published event, with "Answers"', withBody({ capacity: 40, places_left: 28 }), { permissions: ALL }],
      ['a visitor', withBody({ can_view_location: false, meeting_url: null, place: null, host: null }), { reader: 'visitor' as const }],
      [
        'an outsider of a past event',
        withBody({ can_view_location: false, meeting_url: null, is_past: true }),
        { reader: 'outsider' as const },
      ],
    ])('has no automated violation for %s (axe)', async (_name, event, options) => {
      const { container } = renderPage(event, options);

      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });

      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('has no automated violation with the menu open (axe)', async () => {
      renderPage(withBody(), { permissions: ALL });
      await openMenu();

      const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });

      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });
  });
});
