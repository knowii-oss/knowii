import { beforeEach, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ChatMessage, Community, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { stubScreen } from '@/test-utils/pointer';
import { chooseInMenu } from '@/test-utils/content-menu';
import { WithModerationRules } from '@/test-utils/moderation-rules';
import { ChatSpace } from './ChatSpace';

vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: (await import('@/test-utils/fake-router')).fakeRouter,
}));

const message = (cuid: string, extra: Partial<ChatMessage> = {}) =>
  ({
    cuid,
    body: cuid,
    body_html: `<p>${cuid}</p>`,
    author: { cuid: 'me', name: 'Me', username: 'me', avatar_url: null },
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    created_at: new Date(),
    ...extra,
  }) as ChatMessage;
const first = message('m1', { reply_count: 1 });
const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
// Who reads a chat, at each of its fields (#1581): the message, the reply of a thread and the edits
const LINE = /^Anyone with an account can read this, not only members\./;

beforeEach(() => {
  stubScreen({ pointer: 'fine', width: 1280 });
  Element.prototype.scrollIntoView = vi.fn();
  vi.spyOn(knowiiApiClient.communities.chat, 'markAsRead').mockResolvedValue(ok(undefined));
  vi.spyOn(knowiiApiClient.communities.chat, 'thread').mockResolvedValue(
    ok({ message: first, replies: [message('r1', { parent_cuid: 'm1' })] }),
  );
});

const chat = (space: Partial<Space>, community: Partial<Community> = {}) => (
  <AppDataProvider>
    <ChatSpace
      community={{ cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private', join_policy: 'invitation', ...community } as Community}
      space={{ cuid: 's1', slug: 'general', name: 'General', type: 'chat', visibility: 'public', ...space } as Space}
      initialMessages={[first]}
      hasMore={false}
      firstUnreadCuid={null}
      currentUserCuid="me"
      canWrite
      canReact
    />
  </AppDataProvider>
);

it('a public chat says who reads at the reply of a thread, and at the edit of a message and of a reply', async () => {
  render(chat({}), { wrapper: WithModerationRules });
  await userEvent.click(screen.getByRole('button', { name: /1 reply/ }));
  expect(await screen.findByRole('textbox', { name: 'Reply in the thread' })).toHaveAccessibleDescription(LINE);
  const edit = (id: string) => chooseInMenu('the message by Me', 'Edit', within(document.getElementById(id) as HTMLElement));
  await edit('thread-message-r1');
  expect(await screen.findByRole('textbox', { name: 'Edit your message' })).toHaveAccessibleDescription(LINE);
});

it('says it at the edit of a message of the room too', async () => {
  render(chat({}), { wrapper: WithModerationRules });
  await chooseInMenu('the message by Me', 'Edit', within(document.getElementById('message-m1') as HTMLElement));
  expect(await screen.findByRole('textbox', { name: 'Edit your message' })).toHaveAccessibleDescription(LINE);
});

it('follows a community that anyone can join now', () => {
  const { rerender } = render(chat({ visibility: 'members' }), { wrapper: WithModerationRules });
  rerender(chat({ visibility: 'members' }, { join_policy: 'open' }));
  expect(screen.getByRole('textbox', { name: 'Message General' })).toHaveAccessibleDescription(
    /^Every member of Tests can read this, and anyone can join\./,
  );
});
