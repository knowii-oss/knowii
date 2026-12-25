import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ChatMessage, Community, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { emitPresenceHere, emitSocketEvent, emitWhisper, joinedPresenceChannels, sentWhispers } from '@/test-utils/fake-echo';
import { ChatSpace } from './ChatSpace';

const community = { cuid: 'c1', slug: 'tests', name: 'Tests' } as Community;
const space = { cuid: 's1', slug: 'general', name: 'General', type: 'chat' } as Space;
const channel = 'community.c1.space.s1';

function message(cuid: string, body: string, authorCuid = 'ada', extra: Partial<ChatMessage> = {}): ChatMessage {
  return {
    cuid,
    body,
    body_html: `<p>${body}</p>`,
    author: { cuid: authorCuid, name: authorCuid === 'me' ? 'Me' : 'Ada', username: authorCuid, avatar_url: null },
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    created_at: new Date(Date.now() - 60_000 + Number(cuid.replace(/\D/g, '') || 0) * 1000),
    ...extra,
  } as ChatMessage;
}

function renderChat(
  messages: ChatMessage[],
  firstUnreadCuid: string | null = null,
  presence: { enabled: boolean; visible: boolean } | null = null,
  hasMore = false,
) {
  render(
    <AppDataProvider>
      <ChatSpace
        community={community}
        space={space}
        initialMessages={messages}
        hasMore={hasMore}
        firstUnreadCuid={firstUnreadCuid}
        currentUserCuid="me"
        canWrite
        canReact
        presenceEnabled={presence?.enabled ?? false}
        showsOnlineStatus={presence?.visible ?? true}
      />
    </AppDataProvider>,
  );
}

describe('ChatSpace', () => {
  beforeEach(() => {
    vi.spyOn(knowiiApiClient.communities.chat, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('shows the messages in order with the "new messages" line, and marks them as read (#1185)', () => {
    renderChat([message('m1', 'First'), message('m2', 'Second'), message('m3', 'Third')], 'm2');

    const log = screen.getByRole('log', { name: 'Messages' });
    expect(
      within(log)
        .getAllByRole('article')
        .map((item) => item.textContent),
    ).toEqual([expect.stringContaining('First'), expect.stringContaining('Second'), expect.stringContaining('Third')]);
    const line = within(log).getByRole('separator', { name: 'New messages' });
    expect(line.closest('li')).toHaveTextContent('Second');
    expect(knowiiApiClient.communities.chat.markAsRead).toHaveBeenCalledWith('c1', 's1', 'm3');
  });

  it('is a log around a list: a screen reader counts the messages (#1597)', async () => {
    renderChat([message('m1', 'First'), message('m2', 'Second')]);

    const log = screen.getByRole('log', { name: 'Messages' });
    expect(within(log).getByRole('list').children).toHaveLength(2);
    const { violations } = await axe.run(log, { runOnly: ['list', 'listitem', 'aria-allowed-role'] });
    expect(violations).toEqual([]);
  });

  describe('"Load older messages"', () => {
    const older = (hasMore: boolean) =>
      vi.spyOn(knowiiApiClient.communities.chat, 'list').mockResolvedValue({
        ok: true,
        message: '',
        data: { messages: [message('m1', 'The old one')], hasMore },
      });
    const renderNewest = () => {
      renderChat([message('m5', 'Newest')], null, null, true);
      return screen.getByRole('log', { name: 'Messages' });
    };

    it('is the first row of the log, and is not read as news', async () => {
      older(true);
      const log = renderNewest();
      const button = within(log).getByRole('button', { name: 'Load older messages' });
      expect(button.closest('[aria-live]')).toHaveAttribute('aria-live', 'off');

      await userEvent.click(button);

      expect(await within(log).findByText('The old one')).toBeInTheDocument();
      // There is more: the button stays, with the focus
      expect(button).toHaveFocus();
    });

    it('gives the focus to the log when the last page takes the button away', async () => {
      older(false);
      const log = renderNewest();

      await userEvent.click(within(log).getByRole('button', { name: 'Load older messages' }));

      await waitFor(() => expect(log).toHaveFocus());
      expect(screen.queryByRole('button', { name: 'Load older messages' })).not.toBeInTheDocument();
    });
  });

  it('sends with Enter, adds a line with Shift+Enter', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.chat, 'create')
      .mockResolvedValue({ ok: true, message: '', data: message('m9', 'Hello', 'me') });
    renderChat([message('m1', 'First')]);

    const field = screen.getByLabelText('Message General');
    await userEvent.type(field, 'Hello{Shift>}{Enter}{/Shift}there');
    expect(field).toHaveValue('Hello\nthere');
    expect(create).not.toHaveBeenCalled();

    await userEvent.type(field, '{Enter}');

    expect(create).toHaveBeenCalledWith('c1', 's1', { body: 'Hello\nthere' });
    await waitFor(() => expect(field).toHaveValue(''));
    expect(screen.getAllByRole('article').at(-1)).toHaveTextContent('Hello');
  });

  it('edits the last own message with the Up arrow', async () => {
    renderChat([message('m1', 'Mine', 'me'), message('m2', 'From Ada')]);

    await userEvent.click(screen.getByLabelText('Message General'));
    await userEvent.keyboard('{ArrowUp}');

    expect(screen.getByLabelText('Edit the message')).toHaveValue('Mine');
  });

  it('shows a message of another member live, loaded through the API (identifiers only)', async () => {
    vi.spyOn(knowiiApiClient.communities.chat, 'get').mockResolvedValue({ ok: true, message: '', data: message('m5', 'Live hello') });
    renderChat([message('m1', 'First')]);

    act(() => emitSocketEvent(channel, 'space.message.created', { space_cuid: 's1', message_cuid: 'm5', parent_cuid: null }));

    expect(await screen.findByText('Live hello')).toBeInTheDocument();
  });

  it('opens the thread of a message in a side panel and replies in it', async () => {
    const parent = message('m1', 'Question?', 'ada', { reply_count: 1 });
    vi.spyOn(knowiiApiClient.communities.chat, 'thread').mockResolvedValue({
      ok: true,
      message: '',
      data: { message: parent, replies: [message('r1', 'An answer', 'ada', { parent_cuid: 'm1' })] },
    });
    const create = vi
      .spyOn(knowiiApiClient.communities.chat, 'create')
      .mockResolvedValue({ ok: true, message: '', data: message('r2', 'Thanks', 'me', { parent_cuid: 'm1' }) });
    vi.spyOn(knowiiApiClient.communities.chat, 'get').mockResolvedValue({ ok: true, message: '', data: { ...parent, reply_count: 2 } });
    renderChat([parent]);

    await userEvent.click(screen.getByRole('button', { name: /1 reply/ }));
    const panel = await screen.findByRole('dialog', { name: 'Thread' });
    expect(await within(panel).findByText('An answer')).toBeInTheDocument();

    await userEvent.type(within(panel).getByLabelText('Reply in the thread'), 'Thanks{Enter}');

    expect(create).toHaveBeenCalledWith('c1', 's1', { body: 'Thanks', parent_cuid: 'm1' });
    expect(await within(panel).findByText('Thanks')).toBeInTheDocument();
    // The field of the thread stays: it keeps the focus for the next reply (#1624)
    const field = within(panel).getByLabelText('Reply in the thread');
    expect(field).toHaveValue('');
    expect(field).toHaveFocus();
  });

  it('puts the focus back in the message field after an edit with the Up arrow (#1185)', async () => {
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(knowiiApiClient.communities.chat, 'update').mockResolvedValue({ ok: true, message: '', data: message('m1', 'Mine!', 'me') });
    renderChat([message('m1', 'Mine', 'me'), message('m2', 'From Ada')]);

    const field = screen.getByLabelText('Message General');
    await userEvent.click(field);
    await userEvent.keyboard('{ArrowUp}!{Enter}');

    await waitFor(() => expect(screen.queryByLabelText('Edit the message')).not.toBeInTheDocument());
    expect(field).toHaveFocus();
  });

  describe('an edit in the thread panel (#1624)', () => {
    const parent = message('m1', 'Question?', 'ada', { reply_count: 1 });
    const answer = message('r1', 'My answer', 'me', { parent_cuid: 'm1' });

    beforeEach(() => {
      Element.prototype.scrollIntoView = vi.fn();
      vi.spyOn(knowiiApiClient.communities.chat, 'thread').mockResolvedValue({
        ok: true,
        message: '',
        data: { message: parent, replies: [answer] },
      });
    });

    async function openThread() {
      renderChat([parent]);
      await userEvent.click(screen.getByRole('button', { name: /1 reply/ }));
      const panel = await screen.findByRole('dialog', { name: 'Thread' });
      await within(panel).findByText('My answer');
      return panel;
    }

    it('puts the focus on the edited message once the edit field is gone', async () => {
      const update = vi.spyOn(knowiiApiClient.communities.chat, 'update').mockResolvedValue({
        ok: true,
        message: '',
        data: { ...answer, body: 'My answer, better', body_html: '<p>My answer, better</p>' },
      });
      const panel = await openThread();

      await userEvent.click(within(panel).getByRole('button', { name: 'Edit the message by Me' }));
      await userEvent.type(within(panel).getByLabelText('Edit the message'), ', better{Enter}');

      expect(update).toHaveBeenCalledWith('c1', 's1', 'r1', { body: 'My answer, better' });
      const edited = document.getElementById('thread-message-r1');
      await waitFor(() => expect(edited).toHaveFocus());
      expect(edited).toHaveTextContent('My answer, better');
      expect(within(panel).queryByLabelText('Edit the message')).not.toBeInTheDocument();
    });

    it('puts the focus back on the "Edit" button after Cancel and after Escape, and the panel stays open', async () => {
      const panel = await openThread();

      await userEvent.click(within(panel).getByRole('button', { name: 'Edit the message by Me' }));
      await userEvent.click(within(panel).getByRole('button', { name: 'Cancel' }));
      expect(within(panel).queryByLabelText('Edit the message')).not.toBeInTheDocument();
      await waitFor(() => expect(within(panel).getByRole('button', { name: 'Edit the message by Me' })).toHaveFocus());

      await userEvent.click(within(panel).getByRole('button', { name: 'Edit the message by Me' }));
      expect(within(panel).getByLabelText('Edit the message')).toHaveFocus();
      await userEvent.keyboard('{Escape}');
      expect(within(panel).queryByLabelText('Edit the message')).not.toBeInTheDocument();
      await waitFor(() => expect(within(panel).getByRole('button', { name: 'Edit the message by Me' })).toHaveFocus());
      expect(screen.getByRole('dialog', { name: 'Thread' })).toBeInTheDocument();
    });
  });

  describe('a link from a notification (#1484)', () => {
    afterEach(() => {
      window.history.replaceState(null, '', '/');
    });

    it('loads older messages until the message of the address is in the page, and gives it the focus', async () => {
      Element.prototype.scrollIntoView = vi.fn();
      window.history.replaceState(null, '', '/#message-m1');
      const list = vi.spyOn(knowiiApiClient.communities.chat, 'list').mockResolvedValue({
        ok: true,
        message: '',
        data: { messages: [message('m1', 'The old one'), message('m2', 'Another')], hasMore: false },
      });
      render(
        <AppDataProvider>
          <ChatSpace
            community={community}
            space={space}
            initialMessages={[message('m5', 'Newest')]}
            hasMore
            firstUnreadCuid={null}
            currentUserCuid="me"
            canWrite
            canReact
            presenceEnabled={false}
            showsOnlineStatus
          />
        </AppDataProvider>,
      );

      await waitFor(() => expect(document.getElementById('message-m1')).toHaveFocus());
      expect(list).toHaveBeenCalledWith('c1', 's1', 'm5');
    });

    it('opens the thread of the address and gives the reply the focus', async () => {
      Element.prototype.scrollIntoView = vi.fn();
      window.history.replaceState(null, '', '/?thread=m1#message-r1');
      const parent = message('m1', 'Question?', 'ada', { reply_count: 1 });
      vi.spyOn(knowiiApiClient.communities.chat, 'thread').mockResolvedValue({
        ok: true,
        message: '',
        data: { message: parent, replies: [message('r1', 'An answer', 'ada', { parent_cuid: 'm1' })] },
      });
      renderChat([parent]);

      const panel = await screen.findByRole('dialog', { name: 'Thread' });
      await within(panel).findByText('An answer');
      await waitFor(() => expect(document.getElementById('thread-message-r1')).toHaveFocus());
    });
  });

  it("deletes one's own message after the short question, without a rule", async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.chat, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    vi.spyOn(knowiiApiClient.communities.chat, 'get').mockResolvedValue({ ok: false, status: 404, message: '', errors: {} });
    renderChat([message('m1', 'Mine', 'me', { can_delete: true })]);

    await userEvent.click(screen.getByRole('button', { name: 'Delete the message by Me' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete this message?' });
    expect(within(dialog).queryByRole('textbox')).not.toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'm1', {});
  });

  it('asks for the rule before the delete of the message of another person (#1394)', async () => {
    const remove = vi
      .spyOn(knowiiApiClient.communities.chat, 'delete')
      .mockResolvedValueOnce({ ok: false, status: 400, message: 'Invalid', errors: { note: ['The note is not good.'] } })
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    vi.spyOn(knowiiApiClient.communities.chat, 'get').mockResolvedValue({ ok: false, status: 404, message: '', errors: {} });
    renderChat([message('m1', 'Buy now', 'ada', { can_delete: true })]);

    await userEvent.click(screen.getByRole('button', { name: 'Delete the message by Ada' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete this message?' });
    expect(dialog).toHaveTextContent('Ada will read the rule and your note in their account.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Choose the rule that it breaks.');
    expect(remove).not.toHaveBeenCalled();

    await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    expect(await within(dialog).findByText('The note is not good.')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenLastCalledWith('c1', 's1', 'm1', { ground: 'policy_spam', note: null });
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('shows a deleted message as a marker', () => {
    renderChat([message('m1', '', 'ada', { deleted_at: new Date(), body: null, body_html: null, author: null })]);

    expect(screen.getByText('This message was deleted.')).toBeInTheDocument();
  });
});

describe('ChatSpace presence and typing (#1187)', () => {
  const presenceChannel = 'community.c1.space.s1.presence';
  const me = { cuid: 'me', name: 'Me', username: 'me', avatar_url: null };
  const ada = { cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null };

  beforeEach(() => {
    Object.defineProperty(globalThis, 'route', { value: () => '/member', writable: true, configurable: true });
    vi.spyOn(knowiiApiClient.communities.chat, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('shows who is here and who is typing; ignores a signal from someone who is not in the channel', async () => {
    renderChat([message('m1', 'First')], null, { enabled: true, visible: true });

    act(() => emitPresenceHere(presenceChannel, [me, ada]));
    // One compact button (#1299); the panel lists everybody
    await userEvent.click(screen.getByRole('button', { name: '2 members here, show the list' }));
    const here = await screen.findByRole('list', { name: 'Here now' });
    expect(within(here).getByRole('link', { name: /^Ada/ })).toBeInTheDocument();
    expect(within(here).getByRole('link', { name: /^Me/ })).toBeInTheDocument();
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByRole('list', { name: 'Here now' })).toBeNull());

    act(() => emitWhisper(presenceChannel, 'typing', { scope: '', typing: true }, 'mallory'));
    expect(screen.queryByText(/is typing/)).toBeNull();

    act(() => emitWhisper(presenceChannel, 'typing', { scope: '', typing: true }, 'ada'));
    // The name and the words are two parts of one line
    expect(screen.getByText('is typing…').parentElement).toHaveTextContent('Ada is typing…');

    act(() => emitWhisper(presenceChannel, 'typing', { scope: '', typing: false }, 'ada'));
    expect(screen.queryByText(/is typing/)).toBeNull();
  });

  it('tells the others while the member types, and stops when the message is sent', async () => {
    vi.spyOn(knowiiApiClient.communities.chat, 'create').mockResolvedValue({ ok: true, message: '', data: message('m9', 'Hi', 'me') });
    renderChat([message('m1', 'First')], null, { enabled: true, visible: true });
    act(() => emitPresenceHere(presenceChannel, [me, ada]));

    await userEvent.type(screen.getByLabelText('Message General'), 'Hi');
    // Throttled: one signal for the two letters
    expect(sentWhispers(presenceChannel)).toEqual([{ event: 'typing', data: { scope: '', typing: true } }]);

    await userEvent.type(screen.getByLabelText('Message General'), '{Enter}');
    await waitFor(() => expect(sentWhispers(presenceChannel).at(-1)).toEqual({ event: 'typing', data: { scope: '', typing: false } }));
  });

  it('a hidden member never joins: the list comes from the API, and typing sends nothing', async () => {
    const online = vi.spyOn(knowiiApiClient.communities.spaces, 'onlineMembers').mockResolvedValue({ ok: true, message: '', data: [ada] });
    renderChat([message('m1', 'First')], null, { enabled: true, visible: false });

    expect(await screen.findByRole('button', { name: '1 member here, show the list' })).toBeInTheDocument();
    expect(online).toHaveBeenCalledWith('c1', 's1');
    expect(joinedPresenceChannels()).toEqual([]);

    await userEvent.type(screen.getByLabelText('Message General'), 'Hi');
    expect(sentWhispers(presenceChannel)).toEqual([]);
  });

  it('visitors who are not members get no presence at all', () => {
    const online = vi.spyOn(knowiiApiClient.communities.spaces, 'onlineMembers');
    renderChat([message('m1', 'First')], null, { enabled: false, visible: true });

    expect(joinedPresenceChannels()).toEqual([]);
    expect(online).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: /here, show the list/ })).toBeNull();
  });
});
