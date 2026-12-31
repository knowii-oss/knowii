import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ApiResult, ChatMessage } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import type { SessionChatsProps } from './SessionChats';
import { SessionChats } from './SessionChats';

vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  usePage: () => ({ props: { auth: { user: { cuid: 'me' } } } }),
}));

const { chat: api } = knowiiApiClient.communities.events;
const IDS = { communityCuid: 'c1', spaceCuid: 's1', eventCuid: 'e1', communitySlug: 'pkm' };
const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
const NOT_FOUND = { ok: false as const, status: 404, message: 'Not found.', errors: {} } as Extract<ApiResult<never>, { ok: false }>;
const FIRST = { cuid: 'x1', opened_at: new Date('2026-12-30T14:25:00Z') };
const SECOND = { cuid: 'x2', opened_at: new Date('2026-12-30T16:00:00Z') };

/**
 * 120 messages: 20 of the first session, the others of the second one
 */
const written: ChatMessage[] = Array.from(
  { length: 120 },
  (_, at) =>
    ({
      ...{
        cuid: `m${at + 1}`,
        body: `Note ${at + 1}`,
        body_html: `<p>Note ${at + 1}</p>`,
        parent_cuid: null,
        reply_count: at === 60 ? 1 : 0,
      },
      ...{ author: { cuid: 'ben', name: 'Ben', username: 'ben', avatar_url: null, can_open: true }, reactions: [], edited_at: null },
      ...{
        last_reply_at: null,
        deleted_at: null,
        session: at < 20 ? FIRST : SECOND,
        created_at: new Date(Date.UTC(2026, 11, 30, 14, 30 + at)),
      },
    }) as unknown as ChatMessage,
);
const reply = {
  ...written[60],
  cuid: 'r1',
  body: 'An answer',
  body_html: '<p>An answer</p>',
  parent_cuid: 'm61',
  reply_count: 0,
} as ChatMessage;
const gone = { ...written[5], cuid: 'gone', body: null, body_html: null, author: null, deleted_at: new Date() } as ChatMessage;

const section = (props: Partial<SessionChatsProps> = {}) => (
  <AppDataProvider>
    <SessionChats ids={IDS} meCuid="me" count={121} isInRoom={false} asks={0} {...props} />
  </AppDataProvider>
);
const button = () => screen.getByRole('button', { name: 'Chat of the sessions (121)' });
const log = () => screen.findByRole('log', { name: 'Messages' });
const comesWith = (address: string) => window.history.replaceState(null, '', address);
const SENTENCE = 'This message is not available. It was deleted, or you may not read it.';

describe('the chat of the sessions on the page of an event (#1935)', () => {
  beforeEach(() => {
    vi.stubGlobal('route', (path: string) => path);
    vi.spyOn(api, 'list').mockImplementation(async (_ids, { start, after } = {}) => {
      const from = start === 'first' ? 0 : written.findIndex((one) => one.cuid === (start ?? after)) + (after ? 1 : 0);
      return ok({ messages: written.slice(from, from + 50), hasMore: from > 0, hasNewer: from + 50 < written.length });
    });
    vi.spyOn(api, 'get').mockImplementation(async (_ids, cuid) => {
      const message = [...written, reply, gone].find((one) => one.cuid === cuid);
      return message ? ok(message) : NOT_FOUND;
    });
    vi.spyOn(api, 'thread').mockResolvedValue(ok({ message: written[60] as ChatMessage, replies: [reply] }));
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
    expect(messages.getAllByRole('article')).toHaveLength(50);
    expect(messages.getAllByRole('article')[0]).toHaveTextContent('Note 1');
    const lines = messages.getAllByRole('heading', { level: 3 });
    expect(lines.map((one) => one.parentElement?.textContent)).toEqual([
      expect.stringMatching(/^Session of Wed 30 Dec, 14:25.*Note 1$/),
      expect.stringMatching(/^Session of Wed 30 Dec, 16:00.*Note 21$/),
    ]);
    // To read only
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Add a reaction/ })).toBeNull();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    fireEvent.click(button());
    expect(screen.queryByRole('log')).toBeNull();
  });

  it('reads on in the order of time, and the first of the last messages takes the focus of the button', async () => {
    render(section());
    fireEvent.click(button());
    await log();
    const loadMore = async () => {
      const more = screen.getByRole('button', { name: 'Load more messages' });
      more.focus();
      await act(async () => fireEvent.click(more));
    };
    await loadMore();
    expect(api.list).toHaveBeenLastCalledWith(expect.anything(), { after: 'm50' });
    expect(screen.getByRole('button', { name: 'Load more messages' })).toHaveFocus();
    await loadMore();
    expect(screen.queryByRole('button', { name: 'Load more messages' })).toBeNull();
    expect(screen.getAllByRole('article').map((one) => one.id)).toEqual(written.map(({ cuid }) => `message-${cuid}`));
    await waitFor(() => expect(document.getElementById('message-m101')).toHaveFocus());
  });

  it.each(['/?message=m90#message-m90', '/?message=m90', '/#message-m90'])('opens at the message of a link: %s', async (address) => {
    comesWith(address);
    render(section());
    await log();
    expect(api.list).toHaveBeenCalledExactlyOnceWith(expect.anything(), { start: 'm90' });
    await waitFor(() => expect(document.getElementById('message-m90')).toHaveFocus());
  });

  it('opens the thread of a reply, and follows the next link', async () => {
    comesWith('/#message-r1');
    render(section());
    await waitFor(() => expect(document.getElementById('thread-message-r1')).toHaveFocus());
    window.location.hash = 'message-m3';
    await waitFor(() => expect(document.getElementById('message-m3')).toHaveFocus());
  });

  it('says one sentence for a message that is deleted and for one that the reader may not read, with messages and without', async () => {
    const said: string[] = [];
    for (const cuid of ['gone', 'hidden']) {
      for (const count of [121, 0]) {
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
    comesWith('/#message-m90');
    const { rerender } = render(section());
    await log();
    rerender(section({ asks: 1 }));
    await waitFor(() => expect(api.list).toHaveBeenLastCalledWith(expect.anything(), { start: 'first' }));
    expect(button()).toHaveFocus();
  });

  it('is not there without a message, and while this tab is in the room, which follows the links', async () => {
    comesWith('/#message-m90');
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
