import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { Author, Community, Conversation } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, useSocket } from '@knowii/common';
import { emitConnectionState } from '@/test-utils/fake-echo';
import * as history from '@/history-moves';
import MessagesPage, { LIST_RELOAD_GAP_MS } from './Index';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn() },
}));

vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<Record<string, unknown>>()),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'me', name: 'Me', username: 'me', show_online_status: true } } } }),
  useSocket: vi.fn(),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({
    children,
    fillsScreen,
    browserPageTitle,
  }: {
    children: React.ReactNode;
    fillsScreen?: boolean;
    browserPageTitle: string;
  }) => (
    <main data-fills-screen={fillsScreen} data-tab={browserPageTitle}>
      {children}
    </main>
  ),
}));

vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children, fillsScreen }: { children: React.ReactNode; fillsScreen?: boolean }) => (
    <div data-testid="shell" data-fills-screen={fillsScreen}>
      {children}
    </div>
  ),
}));

vi.mock('@/Components/Messages/ConversationView', () => ({ ConversationView: () => <p>The conversation</p> }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
  Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
  vi.restoreAllMocks();
});

const community = { cuid: 'c1', name: 'Tests', slug: 'tests', visibility: 'private' } as Community;
const quinn: Author = { cuid: 'q1', name: 'Quinn Hidden', username: 'quinn', avatar_url: null };

const withQuinn = {
  cuid: 'd1',
  is_direct: true,
  participants: [quinn],
  last_message: { cuid: 'm1', text: 'See you soon', author_name: 'Quinn Hidden', deleted: false },
  last_message_at: new Date(),
  unread_count: 0,
  created_at: new Date(),
} as Conversation;

function pageWith(
  recipient: Author | null,
  canStart = true,
  conversation: Conversation | null = null,
  conversations: Conversation[] = conversation ? [conversation] : [],
  of: Partial<Community> = {},
) {
  return (
    <AppDataProvider>
      <MessagesPage
        community={{ ...community, ...of }}
        spaceGroups={[]}
        conversations={conversations}
        conversation={conversation}
        messages={conversation ? { items: [], has_more: false, first_unread_cuid: null } : null}
        permissions={{ canStart, canSend: false }}
        blockedByMe={false}
        recipient={recipient}
      />
    </AppDataProvider>
  );
}

const renderPage = (...props: Parameters<typeof pageWith>) => render(pageWith(...props));

describe('the tab of the Messages page (#1580)', () => {
  it('says who is in the open conversation, so that two tabs with two conversations differ', () => {
    renderPage(null, true, withQuinn);

    expect(screen.getByRole('main')).toHaveAttribute('data-tab', 'Quinn Hidden - Messages - Tests');
  });

  it('says only "Messages" and the community on the list', () => {
    renderPage(null, true, null, [withQuinn]);

    expect(screen.getByRole('main')).toHaveAttribute('data-tab', 'Messages - Tests');
  });
});

describe('the Messages page, "Send a message" from a member page (#1466)', () => {
  it('opens the dialog with the recipient of the server, and does not search the member list', async () => {
    const search = vi.spyOn(knowiiApiClient.communities.members, 'search');
    renderPage(quinn);

    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    expect(within(dialog).getByText('Quinn Hidden')).toBeInTheDocument();
    expect(search).not.toHaveBeenCalled();
  });

  it('loads the list again when the server has the message of an earlier try, and keeps the words (#1981)', async () => {
    vi.spyOn(knowiiApiClient.communities.conversations, 'start').mockResolvedValue({
      ok: false,
      status: 409,
      message: 'Saved before',
      errors: {},
      savedCuid: 'd1',
    });
    renderPage(quinn);
    const field = await screen.findByRole('textbox', { name: 'Message' });
    await userEvent.type(field, 'Hello');
    vi.mocked(router.reload).mockClear();

    await userEvent.click(screen.getByRole('button', { name: 'Send' }));

    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['conversations', 'community', 'conversation'] }));
    expect(field).toHaveValue('Hello');
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('opens nothing without a recipient', async () => {
    const search = vi.spyOn(knowiiApiClient.communities.members, 'search');
    renderPage(null);

    await Promise.resolve();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(search).not.toHaveBeenCalled();
  });

  it('opens nothing when the community has no direct messages', async () => {
    renderPage(quinn, false);

    await Promise.resolve();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });
});

describe('the Messages page on a small screen (#1582)', () => {
  const list = () => screen.getByRole('region', { name: 'Conversations' });

  it('fills the screen with an open conversation; a list next to it scrolls by itself', () => {
    renderPage(null, true, withQuinn);

    expect(screen.getByText('The conversation')).toBeInTheDocument();
    expect(screen.getByRole('main')).toHaveAttribute('data-fills-screen', 'true');
    expect(screen.getByTestId('shell')).toHaveAttribute('data-fills-screen', 'true');
    // Each element from the page to the conversation hands the height down
    const inner = screen.getByText('The conversation').parentElement;
    expect(inner).toHaveClass('fill-screen-part');
    expect(inner?.parentElement).toHaveClass('fill-screen-part');
    const grid = inner?.parentElement?.parentElement;
    expect(grid).toHaveClass('max-md:grow', 'max-md:basis-0', 'max-md:grid-rows-[1fr]');
    // The place for the focus takes no part in the layout
    expect(grid?.parentElement).toHaveClass('contents');
    expect(list()).toHaveClass('hidden', '@3xl:flex', 'max-md:h-0', 'max-md:min-h-full', 'max-md:overflow-y-auto');
  });

  it('shows its title on the line of the way back, so that the messages keep their room (#1598)', () => {
    renderPage(null, true, withQuinn);

    const title = screen.getByRole('heading', { level: 1, name: 'Messages' });
    expect(title).toHaveClass('text-base', 'leading-5', 'md:text-3xl');
    expect(title.parentElement).toContainElement(screen.getByRole('link', { name: 'All conversations' }));
  });

  it('shows its title above the list, in the size of every page (#1598)', () => {
    renderPage(null);

    expect(screen.getByRole('heading', { level: 1, name: 'Messages' })).toHaveClass('text-2xl', 'sm:text-3xl');
    expect(screen.queryByRole('link', { name: 'All conversations' })).toBeNull();
  });

  it('keeps the usual page, with its footer, for the list alone', () => {
    renderPage(null, true, null, [withQuinn]);

    expect(screen.getByRole('main')).toHaveAttribute('data-fills-screen', 'false');
    expect(screen.getByTestId('shell')).toHaveAttribute('data-fills-screen', 'false');
    expect(list()).not.toHaveClass('hidden');
    expect(list()).not.toHaveClass('max-md:overflow-y-auto');
  });
});

describe('the Messages page without a conversation (#1589)', () => {
  const WHO_READS =
    'Write to one member or to a small group. Other members and the team do not see your messages here. When someone reports a message, the team sees it and some messages before it.';

  it('is one box, which says who reads the messages and holds the first action', async () => {
    const { container } = renderPage(null);

    expect(screen.getByRole('heading', { level: 2, name: 'Your direct messages' })).toBeInTheDocument();
    expect(screen.getByText(WHO_READS)).toBeInTheDocument();
    // No empty list beside it, and one button for one action
    expect(screen.queryByRole('region', { name: 'Conversations' })).toBeNull();
    expect(screen.queryByText('No conversations yet.')).toBeNull();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

    await userEvent.click(screen.getByRole('button', { name: 'New message' }));
    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    expect(
      within(dialog).getByText(/^Other members and the team do not see your messages here\. When someone reports/),
    ).toBeInTheDocument();
  });

  it.each([
    [
      'a person who is alone, when there will be somebody to write to',
      true,
      { member_count: 1 },
      'Nobody else is here yet. When people join, you can write to them here.',
    ],
    [
      'the person of a personal community',
      false,
      { visibility: 'personal' as const, member_count: 1 },
      'A personal community has no direct messages.',
    ],
  ])('tells %s, without a button', (_who, canStart, of, words) => {
    renderPage(null, canStart, null, [], of);

    expect(screen.getByText(words)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'New message' })).toBeNull();
  });

  it.each([
    ['is alone', 1, true, 1],
    ['has members', 3, false, 0],
  ])('asks again who is there, live and after "Back", for a person who %s', (_who, member_count, listens, reloads) => {
    vi.spyOn(history, 'cameFromHistory').mockReturnValue(true);
    vi.mocked(router.reload).mockClear();
    vi.mocked(useSocket).mockClear();
    renderPage(null, true, null, [], { member_count });
    expect(router.reload).toHaveBeenCalledTimes(reloads);

    const live = vi
      .mocked(useSocket)
      .mock.calls.map(([options]) => options)
      .find(({ event }) => String(event) === 'community.members.changed');
    expect(live).toMatchObject({ channel: { type: 'community', communityCuid: 'c1' }, enabled: listens });
    (live?.callback as () => void)();
    expect(router.reload).toHaveBeenLastCalledWith(expect.objectContaining({ only: ['community', 'conversations'] }));
  });

  it('says that the messages are off, without a button', () => {
    renderPage(null, false);

    expect(screen.getByText('Direct messages are turned off in this community.')).toBeInTheDocument();
    expect(screen.queryByText(/Write to one member/)).toBeNull();
    expect(screen.queryByRole('button', { name: 'New message' })).toBeNull();
  });

  it('asks to choose one beside a list of conversations', () => {
    renderPage(null, true, null, [withQuinn]);

    expect(screen.getByText('Choose a conversation')).toBeInTheDocument();
    expect(screen.queryByText('Your direct messages')).toBeNull();
    expect(screen.getAllByRole('button', { name: 'New message' })).toHaveLength(1);
  });

  it('says beside a list that the messages are off, and shows an open conversation that is in no list', () => {
    const { unmount } = renderPage(null, false, null, [withQuinn]);
    expect(screen.getByText('Direct messages are turned off in this community.')).toBeInTheDocument();
    unmount();

    renderPage(null, true, withQuinn, []);
    expect(screen.getByText('The conversation')).toBeInTheDocument();
    expect(screen.queryByText('Your direct messages')).toBeNull();
  });

  it('gives the focus to the conversation that came while the dialog was open', async () => {
    const { rerender } = renderPage(null);
    screen.getByRole('button', { name: 'New message' }).focus();
    await userEvent.keyboard('{Enter}');
    await screen.findByRole('dialog', { name: 'New message' });
    rerender(pageWith(null, true, null, [withQuinn]));

    await userEvent.keyboard('{Escape}');

    await waitFor(() => expect(screen.getByRole('link', { name: /Quinn Hidden/ })).toHaveFocus());
  });

  it('gives the focus to the list when the first message of another member comes in', async () => {
    const { rerender } = renderPage(null);
    screen.getByRole('button', { name: 'New message' }).focus();

    rerender(pageWith(null, true, null, [withQuinn]));

    expect(screen.getByRole('navigation', { name: 'Conversations' })).toHaveFocus();
  });
});

describe('the Messages page after a lost connection (#1849)', () => {
  const reload = vi.mocked(router.reload);
  const drop = () => {
    emitConnectionState('connected', 'unavailable');
    emitConnectionState('unavailable', 'connected');
  };
  const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

  beforeEach(() => {
    vi.useFakeTimers();
    reload.mockReset();
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  it('loads the conversations, the counts and the open conversation again, after the room marked its messages as read', async () => {
    renderPage(null);
    await wait(5000);
    expect(reload).not.toHaveBeenCalled();

    act(drop);
    await wait(1400);
    expect(reload).not.toHaveBeenCalled();
    await wait(100);

    expect(reload).toHaveBeenCalledOnce();
    expect(reload.mock.calls[0]?.[0]?.only).toEqual(['conversations', 'community', 'conversation']);
  });

  it('leaves a refusal of the server to the page around it', async () => {
    renderPage(null);
    act(drop);
    await wait(1500);

    expect(reload.mock.calls[0]?.[0]?.onHttpException?.({ status: 403 } as never)).toBe(false);
  });

  it('loads them once more after the last of several drops, not once for each', async () => {
    reload.mockImplementation((options) => options?.onFinish?.({} as never));
    renderPage(null);
    act(() => {
      drop();
      drop();
      drop();
    });
    await wait(1500);
    expect(reload).toHaveBeenCalledTimes(1);

    await wait(LIST_RELOAD_GAP_MS * 3);
    expect(reload).toHaveBeenCalledTimes(2);
  });

  it('loads nothing once the page is gone', async () => {
    const { unmount } = renderPage(null);
    act(drop);
    unmount();
    await wait(1500);

    expect(reload).not.toHaveBeenCalled();
  });
});
