import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { InviteLinkCommunity, InviteLinkPageState } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { INVITE_LINK_WORDS } from '@/Components/InviteLinks/invite-link-words';
import InviteLinkPage from './Show';

const page = vi.hoisted(() => ({
  user: null as { cuid: string; time_zone?: string } | null,
  title: '',
  errors: {} as Record<string, string>,
}));
const router = vi.hoisted(() => ({ visit: vi.fn(), reload: vi.fn(), post: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router,
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: page.user }, errors: page.errors } }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, browserPageTitle }: { children: React.ReactNode; browserPageTitle: string }) => {
    page.title = browserPageTitle;
    return <main>{children}</main>;
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

const community: InviteLinkCommunity = {
  cuid: 'c1',
  name: 'Harbour of Links',
  slug: 'harbour-of-links',
  description: 'A harbour of example',
  visibility: 'private',
  join_policy: 'invitation',
  is_member: false,
};

function renderPage(state: InviteLinkPageState, signedIn = true, errors: Record<string, string> = {}, isFull = false) {
  page.user = signedIn ? { cuid: 'u1' } : null;
  page.errors = errors;
  return render(
    <AppDataProvider>
      <InviteLinkPage community={state === 'unusable' ? null : community} state={state} {...(isFull ? { is_full: true } : {})} />
      <Toaster />
    </AppDataProvider>,
  );
}

beforeEach(() => {
  vi.restoreAllMocks();
  router.visit.mockReset();
  router.post.mockReset();
});

afterEach(() => {
  vi.restoreAllMocks();
});

const FULL = 'Harbour of Links is full at the moment. You can join when there is a place. Ask the person who sent you this link.';
// As the server writes it: the name always has its marks of direction (PlanRefusals::ISOLATED)
const REFUSED = FULL.replace('Harbour of Links', '\u2068Harbour of Links\u2069');

describe('The page of an invite link of a full community (#1910)', () => {
  it('loads again when the time of a pause of the joins is over', () => {
    vi.useFakeTimers();
    page.user = { cuid: 'u1' };
    router.reload.mockReset();
    render(
      <AppDataProvider>
        <InviteLinkPage community={community} state="join" joins_paused_until={new Date(Date.now() + 10_000).toISOString()} />
      </AppDataProvider>,
    );
    expect(router.reload).not.toHaveBeenCalled();
    vi.advanceTimersByTime(30_000);
    vi.useRealTimers();
    expect(router.reload).toHaveBeenCalledOnce();
  });

  it('a visitor reads why, with no way to make an account for nothing, and a member signs in', () => {
    renderPage('join', false, {}, true);

    expect(screen.getByText(FULL)).toBeInTheDocument();
    expect(screen.getByText('Are you a member already?')).toBeInTheDocument();
    expect(screen.getAllByRole('link').map((link) => link.textContent)).toEqual(['Sign in']);
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(screen.queryByText(INVITE_LINK_WORDS.visitorHint)).toBeNull();
  });

  it('another refusal is an alert of its own beside the sentence, which has the focus of the button', () => {
    const newer = 'This browser opened another invite link after this page. The community is Harbour of Links now.';
    renderPage('join', true, { join: newer }, true);

    expect(screen.getByText(FULL)).toHaveFocus();
    expect(screen.getByRole('alert')).toHaveTextContent(newer);
  });

  it('a signed-in person reads why in the place of "Join"', () => {
    renderPage('join', true, {}, true);

    expect(screen.getByText(FULL)).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByText('Are you a member already?')).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
    // Nobody pressed something, so the page does not move the focus
    expect(document.body).toHaveFocus();
  });

  // A name of right-to-left letters has its marks of direction on the page too
  it.each(['Harbour of Links', 'נמל הקישורים'])(
    'the last place of %s went while the page was open: one sentence, with the focus',
    (name) => {
      const { rerender } = renderPage('join');
      page.errors = { closed: REFUSED.replace('Harbour of Links', name) };
      rerender(
        <AppDataProvider>
          <InviteLinkPage community={{ ...community, name }} state="join" is_full />
        </AppDataProvider>,
      );

      const sentences = screen.getAllByText(/is full at the moment/);
      expect(sentences).toHaveLength(1);
      expect(sentences[0]).toHaveTextContent(name);
      expect(sentences[0]).toHaveFocus();
      expect(screen.queryByRole('alert')).toBeNull();
      expect(screen.queryByRole('button', { name: 'Join' })).toBeNull();
    },
  );

  it('a place got free after the refusal: the reason stands under "Join", which works again', () => {
    renderPage('join', true, { closed: REFUSED });

    expect(screen.getByRole('alert')).toHaveTextContent('is full at the moment');
    expect(screen.getByRole('button', { name: 'Join' })).toHaveAccessibleDescription(/is full at the moment/);
  });
});

describe('The page of an invite link during a pause of the joins (#1910)', () => {
  const paused = (signedIn: boolean, errors: Record<string, string> = {}) => {
    page.user = signedIn ? { cuid: 'u1' } : null;
    page.errors = errors;
    return (
      <AppDataProvider>
        <InviteLinkPage community={community} state="join" joins_paused_until="2031-01-06T13:05:27Z" />
      </AppDataProvider>
    );
  };
  const PAUSED = /^Nobody new can join Harbour of Links until Mon 6 Jan 2031, \d\d:\d\d .+\.$/;

  it('a visitor reads until when, with no way to make an account for nothing, and a member signs in', () => {
    render(paused(false));

    expect(screen.getByText(PAUSED)).toBeInTheDocument();
    expect(screen.getAllByRole('link').map((link) => link.textContent)).toEqual(['Sign in']);
    expect(screen.queryByText(INVITE_LINK_WORDS.visitorHint)).toBeNull();
  });

  it('the end is in the time zone of the account', () => {
    const view = paused(true);
    page.user = { cuid: 'u1', time_zone: 'Asia/Tokyo' };
    render(view);
    expect(screen.getByText(PAUSED)).toHaveTextContent('until Mon 6 Jan 2031, 22:05 Japan Standard Time.');
  });

  it('a signed-in person reads it in the place of "Join", one time, with the focus after a press', () => {
    const { unmount } = render(paused(true));
    expect(screen.getByText(PAUSED)).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(document.body).toHaveFocus();
    unmount();

    render(paused(true, { closed: 'Nobody new can join Harbour of Links until 6 January 2031, 14:05.' }));
    expect(screen.getAllByText(/Nobody new can join/)).toHaveLength(1);
    expect(screen.getByText(PAUSED)).toHaveFocus();
    expect(screen.queryByRole('alert')).toBeNull();
  });
});

describe('The page of an invite link (#1391)', () => {
  it('a visitor: the title, the description, "Sign up to join", "Sign in" and the hint, no "Join"', () => {
    renderPage('join', false);

    expect(screen.getByRole('heading', { level: 1, name: 'Join Harbour of Links' })).toBeInTheDocument();
    expect(page.title).toBe('Join Harbour of Links');
    expect(screen.getByText('A harbour of example')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sign up to join' })).toHaveAttribute('href', '/register');
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(screen.getByText(INVITE_LINK_WORDS.visitorHint)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Join' })).toBeNull();
  });

  it('a signed-in person joins with a POST of the page: the button is busy once, then the community opens with the toast', async () => {
    renderPage('join');

    const button = screen.getByRole('button', { name: 'Join' });
    await userEvent.click(button);
    expect(button).toHaveAttribute('aria-busy', 'true');
    // A second click while it works does nothing
    await userEvent.click(button);
    expect(router.post).toHaveBeenCalledTimes(1);
    // The page sends the cuid of its community, never a token
    expect(router.post).toHaveBeenCalledWith('/invite-links.join', { community: 'c1' }, expect.objectContaining({ preserveScroll: true }));

    const options = router.post.mock.calls[0]?.[2] as { onSuccess?: () => void; onFinish: () => void };
    act(() => {
      options.onSuccess?.();
      options.onFinish();
    });
    // The message of the join comes once, from the server, on the page of the community (#1795): the page adds none
    expect(screen.queryByText(/Welcome to/)).toBeNull();
    expect(button).not.toHaveAttribute('aria-busy', 'true');
  });

  it('a refused join says why with an alert, and the button works again', async () => {
    renderPage('join', true, { join: 'This browser opened another invite link after this page loaded.' });

    const button = screen.getByRole('button', { name: 'Join' });
    expect(screen.getByRole('alert')).toHaveTextContent('This browser opened another invite link after this page loaded.');
    expect(button).toHaveAccessibleDescription('This browser opened another invite link after this page loaded.');
    expect(button).not.toHaveAttribute('aria-busy', 'true');

    await userEvent.click(button);
    expect(router.post).toHaveBeenCalledTimes(1);
  });

  it('a member: the text and a link to the community, no "Join"', () => {
    renderPage('member');

    expect(screen.getByText('You are already a member of this community.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the community' })).toHaveAttribute('href', '/communities.show/harbour-of-links');
    expect(screen.queryByRole('button', { name: 'Join' })).toBeNull();
  });

  it('a person whom a manager removed: the text of the block and no button', () => {
    renderPage('blocked');

    expect(screen.getByText('You cannot join this community by yourself. Ask the team for an invitation.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('link', { name: 'Open the community' })).toBeNull();
  });

  it('a link that does not work: one title, one message, and nothing of a community', () => {
    renderPage('unusable');

    expect(screen.getByRole('heading', { level: 1, name: 'This invite link does not work' })).toBeInTheDocument();
    expect(screen.getByText('This invite link does not work. Ask the person who gave it to you for a new one.')).toBeInTheDocument();
    expect(screen.queryByText('Harbour of Links', { exact: false })).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('has no automated violation (axe), for a visitor and for a person who joins', async () => {
    for (const signedIn of [false, true]) {
      const { container, unmount } = renderPage('join', signedIn);
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false } } });
      expect(results.violations.map((violation) => violation.id)).toEqual([]);
      unmount();
    }
  });
});
