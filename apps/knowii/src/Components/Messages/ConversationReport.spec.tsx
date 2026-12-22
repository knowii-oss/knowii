import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Author, ChatMessage, Community, Report } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { ReportDialogProvider } from '@/Components/Reports/ReportDialogProvider';
import { ConversationView } from './ConversationView';

/*
 * A direct message is reported from its conversation (#1394, reports design 5.3 and 6.2): from the page to the dialog, with
 * the real chat room. The room is the one of a chat space too, so the conversation has to say who takes part.
 */

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => undefined },
  usePage: () => ({
    props: { auth: { user: { cuid: 'me', username: 'me' } }, instance: { operator: 'Example Ltd', contactEmail: 'help@example.com' } },
    url: '/',
  }),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
  Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
  vi.restoreAllMocks();
});

const me: Author = { cuid: 'me', name: 'Me', username: 'me', avatar_url: null };
const ada: Author = { cuid: 'ada', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const bob: Author = { cuid: 'bob', name: 'Bob Marley', username: 'bob', avatar_url: null };

const message: ChatMessage = {
  cuid: 'm1',
  body: 'Hello',
  body_html: '<p>Hello</p>',
  author: ada,
  parent_cuid: null,
  reply_count: 0,
  last_reply_at: null,
  edited_at: null,
  deleted_at: null,
  created_at: new Date(),
};

async function openReport(participants: Author[]) {
  vi.spyOn(knowiiApiClient.communities.conversations, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
  const user = userEvent.setup();
  render(
    <AppDataProvider>
      <ReportDialogProvider community={{ cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private', is_member: true } as Community}>
        <ConversationView
          communityCuid="c1"
          communitySlug="tests"
          conversation={{
            cuid: 'k1',
            is_direct: participants.length === 2,
            participants,
            last_message: null,
            last_message_at: new Date(),
            unread_count: 0,
            created_at: new Date(),
          }}
          messages={{ items: [message], has_more: false, first_unread_cuid: null }}
          currentUserCuid="me"
          canSend
          blockedByMe={false}
          directMessagesEnabled
          showsOnlineStatus={false}
        />
      </ReportDialogProvider>
    </AppDataProvider>,
  );
  await user.click(screen.getByRole('button', { name: 'More actions for the message by Ada Lovelace' }));
  await user.click(await screen.findByRole('menuitem', { name: 'Report this direct message' }));
  return { user, dialog: await screen.findByRole('dialog', { name: 'Report this direct message' }) };
}

const otherPersonCanTell = 'You and Ada Lovelace are the only people in this conversation.';

describe('a report from a conversation (#1394)', () => {
  it('says to a person in a conversation of two that the other one can tell who reported, and sends a direct message', async () => {
    const send = vi
      .spyOn(knowiiApiClient.communities.reports, 'send')
      .mockResolvedValue({ ok: true, message: 'Thanks.', data: {} as Report });
    const { user, dialog } = await openReport([me, ada]);

    expect(dialog).toHaveTextContent(otherPersonCanTell);
    await user.click(within(dialog).getByRole('radio', { name: 'Spam' }));
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));
    await waitFor(() =>
      expect(send).toHaveBeenCalledExactlyOnceWith('c1', { item_kind: 'direct_message', item_cuid: 'm1', reason: 'spam' }),
    );
  });

  it('does not say it in a group', async () => {
    const { dialog } = await openReport([me, ada, bob]);
    expect(dialog).not.toHaveTextContent(otherPersonCanTell);
  });
});
