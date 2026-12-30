import type { ComponentProps, ReactNode } from 'react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Author, Conversation } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { ConversationView } from './ConversationView';

vi.mock('@inertiajs/react', () => ({
  router: { reload: vi.fn(), visit: vi.fn() },
}));

// The chat room has its own tests: here only the header of the conversation counts
vi.mock('@/Components/Chat/ChatRoom', () => ({
  ChatRoom: ({ canWrite, readOnlyReason, presence }: { canWrite: boolean; readOnlyReason: ReactNode; presence: { visible: boolean } }) => (
    <div data-testid="chat-room" data-joins={presence.visible}>
      {!canWrite && <p>{readOnlyReason}</p>}
    </div>
  ),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.mocked(router.visit).mockClear();
});

const me: Author = { cuid: 'me', name: 'Me', username: 'me', avatar_url: null };
const ada: Author = { cuid: 'ada', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const bob: Author = { cuid: 'bob', name: 'Bob Marley', username: 'bob', avatar_url: null };

const conversation = (participants: Author[]): Conversation => ({
  cuid: 'k1',
  is_direct: participants.length === 2,
  participants,
  last_message: null,
  last_message_at: new Date(),
  unread_count: 0,
  created_at: new Date(),
});

function renderView(participants: Author[], props: Partial<ComponentProps<typeof ConversationView>> = {}) {
  return render(
    <AppDataProvider>
      <ConversationView
        communityCuid="c1"
        communitySlug="tests"
        conversation={conversation(participants)}
        messages={{ items: [], has_more: false, first_unread_cuid: null }}
        currentUserCuid="me"
        canSend
        blockedByMe={false}
        directMessagesEnabled
        showsOnlineStatus
        {...props}
      />
      <Toaster />
    </AppDataProvider>,
  );
}

it('hands the height of a small screen down to the chat (#1582)', () => {
  renderView([me, ada]);

  expect(screen.getByTestId('chat-room').parentElement).toHaveClass('fill-screen-part');
});

// jsdom has no layout: the class is what a test can see
it.each([
  [true, true],
  [false, false],
])('shows who types only where the member can write: canSend %s', (canSend, joins) => {
  renderView([me, ada], { canSend });

  expect(screen.getByTestId('chat-room')).toHaveAttribute('data-joins', String(joins));
});

it('breaks a long name in the button "Block", which keeps its icon and the height of a touch target', () => {
  renderView([me, ada]);

  const button = screen.getByRole('button', { name: 'Block Ada Lovelace' });
  expect(button.querySelector('svg')).toHaveClass('shrink-0');
  // 44 px on a small screen
  expect(button).toHaveClass('h-auto', 'min-h-11', 'md:min-h-8', 'max-w-full', 'shrink', 'whitespace-normal', 'wrap-anywhere');
});

it('shortens a long name of the title in its own direction of writing', () => {
  renderView([me, ada]);

  const title = screen.getByRole('heading', { name: 'Ada Lovelace' });
  expect(title).toHaveClass('truncate');
  expect(title).toHaveAttribute('dir', 'auto');
});

it.each([
  ['Block', false],
  ['Unblock', true],
])('the button "%s" gives the name its own direction of writing', (word, blockedByMe) => {
  renderView([me, ada], { blockedByMe });

  const button = screen.getByRole('button', { name: `${word} Ada Lovelace` });
  expect(within(button).getByText('Ada Lovelace')).toHaveAttribute('dir', 'auto');
});

it('says who the member blocked, with the name in its own direction of writing', () => {
  renderView([me, ada], { canSend: false, blockedByMe: true });

  const reason = screen.getByTestId('chat-room');
  expect(reason).toHaveTextContent('You blocked Ada Lovelace. Unblock them to write again.');
  expect(within(reason).getByText('Ada Lovelace')).toHaveAttribute('dir', 'auto');
});

describe('ConversationView, "Leave conversation" (ADR 0028)', () => {
  it('offers "Leave conversation" in the menu of a group, and asks first with what happens', async () => {
    const user = userEvent.setup();
    const leave = vi.spyOn(knowiiApiClient.communities.conversations, 'leave');
    renderView([me, ada, bob]);

    // The keyboard opens the menu and chooses the entry
    screen.getByRole('button', { name: 'Conversation actions' }).focus();
    await user.keyboard('{Enter}');
    const entry = await screen.findByRole('menuitem', { name: 'Leave conversation' });
    expect(entry).toBeInTheDocument();
    await user.keyboard('{Enter}');

    const dialog = await screen.findByRole('dialog', { name: 'Leave this conversation?' });
    // The list of the page can be older than the conversation: the others can all have left meanwhile, and then the
    // server deletes it. The words are true in both cases
    expect(dialog).toHaveAccessibleDescription(
      'You will no longer read it or get its messages, and nobody can add you back. The others read that you left. Your messages stay. If the others all left already, the conversation is deleted with all its messages.',
    );
    // "Stay" has the focus: Enter never leaves by mistake
    expect(within(dialog).getByRole('button', { name: 'Stay' })).toHaveFocus();
    await user.click(within(dialog).getByRole('button', { name: 'Stay' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(leave).not.toHaveBeenCalled();
    // The entry of the menu is gone: its button gets the focus (#1577)
    await waitFor(() => expect(screen.getByRole('button', { name: 'Conversation actions' })).toHaveFocus());
  });

  it('leaves through the API and opens the list of the other conversations', async () => {
    const user = userEvent.setup();
    const leave = vi
      .spyOn(knowiiApiClient.communities.conversations, 'leave')
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    renderView([me, ada, bob]);

    await user.click(screen.getByRole('button', { name: 'Conversation actions' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Leave conversation' }));
    const dialog = await screen.findByRole('dialog', { name: 'Leave this conversation?' });
    await user.click(within(dialog).getByRole('button', { name: 'Leave conversation' }));

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/messages.index/tests'));
    expect(leave).toHaveBeenCalledWith('c1', 'k1');
    expect(await screen.findByText('You left the conversation')).toBeInTheDocument();
  });

  it('keeps the dialog open and says why when the server refuses', async () => {
    const user = userEvent.setup();
    vi.spyOn(knowiiApiClient.communities.conversations, 'leave').mockResolvedValue({
      ok: false,
      status: 500,
      message: 'Failed to leave the conversation.',
      errors: {},
    });
    renderView([me, ada, bob]);

    await user.click(screen.getByRole('button', { name: 'Conversation actions' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Leave conversation' }));
    const dialog = await screen.findByRole('dialog', { name: 'Leave this conversation?' });
    await user.click(within(dialog).getByRole('button', { name: 'Leave conversation' }));

    expect(await screen.findByText('Failed to leave the conversation.')).toBeInTheDocument();
    expect(screen.getByRole('dialog', { name: 'Leave this conversation?' })).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('tells the last person of a group that the conversation goes with its messages', async () => {
    const user = userEvent.setup();
    renderView([me]);

    await user.click(screen.getByRole('button', { name: 'Conversation actions' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Leave conversation' }));

    expect(await screen.findByRole('dialog', { name: 'Leave this conversation?' })).toHaveAccessibleDescription(
      'You are the last person in this conversation. If you leave, it is deleted with all its messages.',
    );
  });

  it('has no menu in a one-to-one conversation: Block is its tool', () => {
    renderView([me, ada]);

    expect(screen.queryByRole('button', { name: 'Conversation actions' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Block Ada Lovelace' })).toBeInTheDocument();
  });
});
