import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ApiResult, ChatMessage } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider } from '@/Components/ui';
import type * as MessageList from '@/Components/Chat/message-list';
import { leavingCount } from '@/Components/Chat/message-list';
import { stubListLayout, stubMessagePlaces } from '@/test-utils/list-layout';
import type { SessionChatsProps } from './SessionChats';
import { SessionChats } from './SessionChats';

vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  usePage: () => ({ props: { auth: { user: { cuid: 'me' } } } }),
}));

vi.mock('@/Components/Chat/message-list', async (original) => {
  const list = await original<typeof MessageList>();
  return { ...list, leavingCount: vi.fn(list.leavingCount) };
});

const { chat: api } = knowiiApiClient.communities.events;
const IDS = { communityCuid: 'c1', spaceCuid: 's1', eventCuid: 'e1', communitySlug: 'pkm' };
const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
const NOT_FOUND = { ok: false as const, status: 404, message: 'Not found.', errors: {} } as Extract<ApiResult<never>, { ok: false }>;
const PAGE = 10;
const FIRST = { cuid: 'x1', opened_at: new Date('2026-12-30T14:25:00Z') };
const SECOND = { cuid: 'x2', opened_at: new Date('2026-12-30T16:00:00Z') };

/**
 * 24 messages: 4 of the first session, the others of the second one. A page has 10
 */
const written: ChatMessage[] = Array.from(
  { length: 24 },
  (_, at) =>
    ({
      ...{
        cuid: `m${at + 1}`,
        body: `Note ${at + 1}`,
        body_html: `<p>Note ${at + 1}</p>`,
        parent_cuid: null,
        reply_count: at === 12 ? 1 : 0,
      },
      ...{ author: { cuid: 'ben', name: 'Ben', username: 'ben', avatar_url: null, can_open: true }, reactions: [], edited_at: null },
      ...{
        last_reply_at: null,
        deleted_at: null,
        session: at < 4 ? FIRST : SECOND,
        created_at: new Date(Date.UTC(2026, 11, 30, 14, 30 + at)),
      },
    }) as unknown as ChatMessage,
);
const reply = {
  ...written[12],
  cuid: 'r1',
  body: 'An answer',
  body_html: '<p>An answer</p>',
  parent_cuid: 'm13',
  reply_count: 0,
} as ChatMessage;
const gone = { ...written[5], cuid: 'gone', body: null, body_html: null, author: null, deleted_at: new Date() } as ChatMessage;

const section = (props: Partial<SessionChatsProps> = {}) => (
  <AppDataProvider>
    <AccountTimeZoneProvider value="UTC">
      <SessionChats ids={IDS} meCuid="me" count={25} isInRoom={false} asks={0} {...props} />
    </AccountTimeZoneProvider>
  </AppDataProvider>
);
const button = () => screen.getByRole('button', { name: 'Chat of the sessions (25)' });
const log = () => screen.findByRole('log', { name: 'Messages' }, LONG);
const comesWith = (address: string) => window.history.replaceState(null, '', address);
// Each test draws a whole chat, some of them two times
vi.setConfig({ testTimeout: 20_000 });
const LONG = { timeout: 10_000 };
const SENTENCE = 'This message is not available. It was deleted, or you may not read it.';

describe('the chat of the sessions on the page of an event (#1935)', () => {
  // The chat comes in a file of its own: on a busy machine its first load is longer than one wait
  beforeAll(() => import('@/Components/Rooms/SessionLog'), 60_000);
  beforeEach(() => {
    vi.stubGlobal('route', (path: string) => path);
    vi.spyOn(api, 'list').mockImplementation(async (_ids, { start, after } = {}) => {
      const from = start === 'first' ? 0 : written.findIndex((one) => one.cuid === (start ?? after)) + (after ? 1 : 0);
      return ok({ messages: written.slice(from, from + PAGE), hasMore: from > 0, hasNewer: from + PAGE < written.length });
    });
    vi.spyOn(api, 'get').mockImplementation(async (_ids, cuid) => {
      const message = [...written, reply, gone].find((one) => one.cuid === cuid);
      return message ? ok(message) : NOT_FOUND;
    });
    vi.spyOn(api, 'thread').mockResolvedValue(ok({ message: written[12] as ChatMessage, replies: [reply] }));
  });
  afterEach(() => {
    comesWith('/');
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('is closed with its number, and starts at the first message, with a line for each session', async () => {
    const { container } = render(section());
    expect(button()).toHaveAttribute('aria-expanded', 'false');
    expect(api.list).not.toHaveBeenCalled();
    fireEvent.click(button());
    const messages = within(await log());
    expect(api.list).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ eventCuid: 'e1' }), { start: 'first' });
    expect(messages.getAllByRole('article')).toHaveLength(PAGE);
    expect(messages.getAllByRole('article')[0]).toHaveTextContent('Note 1');
    const lines = messages.getAllByRole('heading', { level: 3 });
    expect(lines.map((one) => one.parentElement?.textContent)).toEqual([
      expect.stringMatching(/^Session of Wed 30 Dec, 14:25.*Note 1$/),
      expect.stringMatching(/^Session of Wed 30 Dec, 16:00.*Note 5$/),
    ]);
    // To read only: no field, no reaction, and no "Reply in a thread", which is the only thing in the menu of a message of somebody else
    expect(screen.queryByRole('button', { name: /^More actions/ })).toBeNull();
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Add a reaction/ })).toBeNull();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    fireEvent.click(button());
    expect(screen.queryByRole('log')).toBeNull();
  });

  const loadMore = async () => {
    const more = screen.getByRole('button', { name: 'Load more messages' });
    more.focus();
    await act(async () => fireEvent.click(more));
  };
  // The list starts at its first message in an effect, which can come after the list
  const toEnd = async (list: HTMLElement) => {
    await act(async () => undefined);
    list.scrollTop = 600;
    fireEvent.scroll(list);
  };
  const shown = () => screen.getAllByRole('article').map((one) => one.id.replace('message-', ''));

  it('reads on in the order of time: the reader stays where they are, and the first new message takes the focus', async () => {
    const layout = stubListLayout((list) => list.querySelectorAll('article').length * 100, 400);
    try {
      render(section());
      fireEvent.click(button());
      const list = await log();
      stubMessagePlaces(
        () => list,
        () => 100,
        400,
      );
      await toEnd(list);
      await loadMore();
      expect(api.list).toHaveBeenLastCalledWith(expect.anything(), { after: 'm10' });
      expect(list.scrollTop).toBe(600);
      await waitFor(() => expect(document.getElementById('message-m11')).toHaveFocus(), LONG);
      await loadMore();
      expect(screen.queryByRole('button', { name: 'Load more messages' })).toBeNull();
      expect(shown()).toEqual(written.map(({ cuid }) => cuid));
      await waitFor(() => expect(document.getElementById('message-m21')).toHaveFocus(), LONG);
    } finally {
      layout.restore();
    }
  });

  it('goes on behind messages that are gone from the server, and shows each one once', async () => {
    render(section());
    fireEvent.click(button());
    await log();
    const list = vi.mocked(api.list).getMockImplementation() as typeof api.list;
    // Somebody deleted their account with their words: the server does not know the two last ones any more
    vi.mocked(api.list).mockImplementation(async (ids, options) =>
      ['m9', 'm10'].includes(options?.after ?? '') ? ok({ messages: [], hasMore: false, hasNewer: false }) : await list(ids, options),
    );
    await loadMore();
    expect(api.list).toHaveBeenLastCalledWith(expect.anything(), { after: 'm8' });
    expect(shown()).toEqual(written.slice(0, 18).map(({ cuid }) => cuid));
  });

  it('lets the first messages of a long evening go, keeps the place of the reader, and brings them back', async () => {
    const { leavingCount: rule } = await vi.importActual<typeof MessageList>('@/Components/Chat/message-list');
    vi.mocked(leavingCount).mockImplementation((messages, isInUse) => rule(messages, isInUse, { showsAtMost: 15, keeps: 14 }));
    const layout = stubListLayout((list) => list.querySelectorAll('article').length * 100, 400);
    try {
      render(section());
      fireEvent.click(button());
      const list = await log();
      stubMessagePlaces(
        () => list,
        () => 100,
        400,
      );
      await toEnd(list);
      expect(screen.queryByRole('button', { name: 'Load older messages' })).toBeNull();
      await loadMore();
      expect(shown()).toEqual(written.slice(6, 20).map(({ cuid }) => cuid));
      // The seventh one was at the top of the view, and is there now
      expect(list.scrollTop).toBe(0);
      expect(screen.getByRole('button', { name: 'Load older messages' })).toBeVisible();
    } finally {
      layout.restore();
      vi.mocked(leavingCount).mockReset();
    }
  });

  it.each(['/?message=m18#message-m18', '/?message=m18', '/#message-m18'])('opens at the message of a link: %s', async (address) => {
    comesWith(address);
    render(section());
    await log();
    expect(api.list).toHaveBeenCalledExactlyOnceWith(expect.anything(), { start: 'm18' });
    await waitFor(() => expect(document.getElementById('message-m18')).toHaveFocus(), LONG);
  });

  it('opens the thread of a reply, and follows the next link', async () => {
    comesWith('/#message-r1');
    render(section());
    await waitFor(() => expect(document.getElementById('thread-message-r1')).toHaveFocus(), LONG);
    // The page starts at the first message of the thread: a reply is no start
    expect(api.list).toHaveBeenCalledExactlyOnceWith(expect.anything(), { start: 'm13' });
    window.location.hash = 'message-m3';
    await waitFor(() => expect(document.getElementById('message-m3')).toHaveFocus(), LONG);
  });

  it('says one sentence for a message that is deleted and for one that the reader may not read, with messages and without', async () => {
    const said: string[] = [];
    for (const cuid of ['gone', 'hidden']) {
      for (const count of [25, 0]) {
        comesWith(`/?message=${cuid}`);
        const { container, unmount } = render(section({ count }));
        expect(await screen.findByText(SENTENCE)).toBeVisible();
        expect(screen.queryByRole('log')).toBeNull();
        said.push(`${count} ${container.innerHTML}`);
        unmount();
      }
    }
    // Nothing tells the two apart
    expect(said.slice(0, 2)).toEqual(said.slice(2));
  });

  it('comes from the block of the session that is over, also after a link', async () => {
    comesWith('/#message-m18');
    const { rerender } = render(section());
    await log();
    rerender(section({ asks: 1 }));
    await waitFor(() => expect(api.list).toHaveBeenLastCalledWith(expect.anything(), { start: 'first' }));
    expect(button()).toHaveFocus();
  });

  it('is not there without a message, and while this tab is in the room, which follows the links', async () => {
    comesWith('/#message-m18');
    const { container, rerender } = render(section({ isInRoom: true }));
    expect(container).toBeEmptyDOMElement();
    expect(api.get).not.toHaveBeenCalled();
    comesWith('/');
    rerender(section({ count: 0 }));
    expect(container).toBeEmptyDOMElement();
  });

  it('says that the messages did not load, and tries again', async () => {
    vi.mocked(api.list).mockResolvedValueOnce({ ...NOT_FOUND, status: 503 });
    render(section());
    fireEvent.click(button());
    fireEvent.click(within(await screen.findByRole('alert')).getByRole('button', { name: 'Try again' }));
    expect(within(await log()).getByText('Note 1')).toBeVisible();
  });
});
