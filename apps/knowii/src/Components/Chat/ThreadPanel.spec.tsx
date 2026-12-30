import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ChatMessage } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { UNDER_NAME } from '@/Components/Members/MemberIdentity';
import { spyOnFollowApi } from '@/test-utils/notifications';
import { ThreadPanel } from './ThreadPanel';
import { typedText } from '@/typed-texts';
import type { ThreadPanelProps } from './ThreadPanel';

vi.mock('./ChatMessageItem', () => ({
  ChatMessageItem: ({ message }: { message: ChatMessage }) => <p>{message.body}</p>,
}));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
}));
vi.mock('./ChatComposer', () => ({ ChatComposer: () => null }));
vi.mock('@/Components/Presence/TypingIndicator', () => ({ TypingIndicator: () => null }));

const parent = (changes: Partial<ChatMessage> = {}): ChatMessage => ({
  cuid: 'm1',
  body: 'First message',
  body_html: '<p>First message</p>',
  author: null,
  parent_cuid: null,
  reply_count: 0,
  last_reply_at: null,
  edited_at: null,
  deleted_at: null,
  created_at: new Date('2026-11-15T10:00:00Z'),
  ...changes,
});

function renderPanel(props: Partial<ThreadPanelProps> = {}) {
  return render(
    <ThreadPanel
      asColumn={false}
      thread={{ cuid: 'm1', message: parent(), replies: [], problem: null, isWhole: true }}
      onClose={vi.fn()}
      onRetry={vi.fn()}
      focusRequest={0}
      takesFocus={() => false}
      communityCuid="c1"
      canWrite={false}
      hasField={false}
      replyText={typedText()}
      onReply={() => Promise.resolve(true)}
      item={{} as ThreadPanelProps['item']}
      edited={null}
      onSaveEdit={() => Promise.resolve(true)}
      onCancelEdit={vi.fn()}
      onFocusLost={vi.fn()}
      onHold={vi.fn()}
      replyHolds={false}
      {...props}
    />,
    { wrapper: AppDataProvider },
  );
}

describe('the follow control of a chat thread (#1497)', () => {
  let api: ReturnType<typeof spyOnFollowApi>;

  beforeEach(() => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    api = spyOnFollowApi();
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  const follow = { cuid: 's1', name: 'Lounge', muted: false };
  const group = () => screen.queryByRole('group', { name: 'Notifications for this thread' });
  const thread = (changes: Partial<ChatMessage>, isWhole = true) => ({
    cuid: 'm1',
    message: parent(changes),
    replies: [],
    problem: null,
    isWhole,
  });

  it('shows the state that the first message has, and changes it, without a request to read it (#1584)', async () => {
    renderPanel({ follow, thread: thread({ follow_state: 'following', follow_reason: 'replied' }) });

    await screen.findByText('First message');
    expect(group()).toHaveTextContent('You get a notification for new replies, because you replied');
    // Under the name of the author, as the text of the message
    expect(group()).toHaveClass(UNDER_NAME);
    expect(api.getMessage).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: /^Following\./ }));
    await userEvent.click(await screen.findByRole('menuitem', { name: /^Stop following/ }));
    expect(api.stopMessage).toHaveBeenCalledWith('c1', 's1', 'm1');
  });

  // jsdom has no layout: the class is what a test can see
  it('has the number of the replies under the name too', async () => {
    renderPanel({ thread: thread({}) });

    expect(await screen.findByText(/^\d+ repl(y|ies)$/)).toHaveClass(UNDER_NAME);
  });

  it('waits for the answer of the server for the thread: a message of the room can have no state (#1584)', async () => {
    renderPanel({ follow, thread: thread({}, false) });

    await screen.findByText('First message');
    expect(group()).toBeNull();
  });

  it('does not show the state that the room had before the answer of the server (#1584)', async () => {
    renderPanel({ follow, thread: thread({ follow_state: 'following', follow_reason: 'wrote' }, false) });

    await screen.findByText('First message');
    expect(group()).toBeNull();
  });

  it('says that the whole space is muted (#1584)', async () => {
    renderPanel({ follow: { ...follow, muted: true }, thread: thread({ follow_state: null, follow_reason: null }) });

    expect(await screen.findByRole('link', { name: 'Notification settings for Lounge' })).toBeInTheDocument();
    expect(within(group() as HTMLElement).queryByRole('button')).toBeNull();
  });

  it('shows no control to a person who cannot follow (a visitor, or someone outside the community)', async () => {
    renderPanel();

    await screen.findByText('First message');
    expect(group()).toBeNull();
  });

  it('shows no control for a deleted message', async () => {
    renderPanel({
      follow,
      thread: thread({ deleted_at: new Date(), follow_state: null, follow_reason: null }),
    });

    await screen.findByText('First message');
    expect(group()).toBeNull();
  });
});
