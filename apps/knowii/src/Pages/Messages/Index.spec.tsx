import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import type { Author, Community, Conversation } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import MessagesPage from './Index';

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
  default: ({ children, fillsScreen }: { children: React.ReactNode; fillsScreen?: boolean }) => (
    <main data-fills-screen={fillsScreen}>{children}</main>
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

function renderPage(recipient: Author | null, canStart = true, conversation: Conversation | null = null) {
  return render(
    <AppDataProvider>
      <MessagesPage
        community={community}
        spaceGroups={[]}
        conversations={[]}
        conversation={conversation}
        messages={conversation ? { items: [], has_more: false, first_unread_cuid: null } : null}
        permissions={{ canStart, canSend: false }}
        blockedByMe={false}
        recipient={recipient}
      />
    </AppDataProvider>,
  );
}

describe('the Messages page, "Send a message" from a member page (#1466)', () => {
  it('opens the dialog with the recipient of the server, and does not search the member list', async () => {
    const search = vi.spyOn(knowiiApiClient.communities.members, 'search');
    renderPage(quinn);

    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    expect(within(dialog).getByText('Quinn Hidden')).toBeInTheDocument();
    expect(search).not.toHaveBeenCalled();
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
    renderPage(null, true, { cuid: 'd1', is_direct: true, participants: [quinn] } as unknown as Conversation);

    expect(screen.getByText('The conversation')).toBeInTheDocument();
    expect(screen.getByRole('main')).toHaveAttribute('data-fills-screen', 'true');
    expect(screen.getByTestId('shell')).toHaveAttribute('data-fills-screen', 'true');
    // Each element from the page to the conversation hands the height down
    const inner = screen.getByText('The conversation').parentElement;
    expect(inner).toHaveClass('fill-screen-part');
    expect(inner?.parentElement).toHaveClass('fill-screen-part');
    expect(inner?.parentElement?.parentElement).toHaveClass('max-md:grow', 'max-md:basis-0', 'max-md:grid-rows-[1fr]');
    expect(list()).toHaveClass('hidden', '@3xl:flex', 'max-md:h-0', 'max-md:min-h-full', 'max-md:overflow-y-auto');
  });

  it('keeps the usual page, with its footer, for the list alone', () => {
    renderPage(null);

    expect(screen.getByRole('main')).toHaveAttribute('data-fills-screen', 'false');
    expect(screen.getByTestId('shell')).toHaveAttribute('data-fills-screen', 'false');
    expect(list()).not.toHaveClass('hidden');
    expect(list()).not.toHaveClass('max-md:overflow-y-auto');
  });
});
