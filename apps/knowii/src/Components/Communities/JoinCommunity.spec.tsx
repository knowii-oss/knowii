import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider, Toaster } from '@/Components/ui';
import { JoinCommunity } from './JoinCommunity';
import { HIDDEN_FROM_MEMBER_LIST, MEMBER_LIST_SETTING_LINK } from './membership-texts';

const page = vi.hoisted(() => ({ user: null as { cuid: string } | null }));
const router = vi.hoisted(() => ({ reload: vi.fn(), visit: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router,
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: page.user } } }),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

// The page where the person presses "Join", and the landing space of the community (#1398)
const PAGE = '/community/atlas-garden/space/talk/post/hello';
const WELCOME = '/community/atlas-garden/space/welcome';

beforeEach(() => {
  vi.restoreAllMocks();
  router.reload.mockClear();
  router.visit.mockClear();
  window.history.replaceState({}, '', PAGE);
  Element.prototype.scrollIntoView = vi.fn();
});

const community = (changes: Partial<Community> = {}) =>
  ({
    cuid: 'c1',
    name: 'Atlas Garden',
    slug: 'atlas-garden',
    description: '',
    visibility: 'private',
    join_policy: 'open',
    is_member: false,
    ...changes,
  }) as Community;

const JOIN_NOTE = 'Members see your name and profile. You can leave at any time.';
const BY_INVITATION = 'This community is by invitation. Ask the team for an invitation.';

const UNTIL = '2031-01-06T13:05:27Z';
const PAUSED = 'Nobody new can join Atlas Garden until Mon 6 Jan 2031, 14:05 Central European Standard Time.';
const FULL = 'Atlas Garden is full at the moment. You can join when there is a place.';

const pageOf = (props: Partial<Parameters<typeof JoinCommunity>[0]> = {}) => (
  <AppDataProvider>
    <AccountTimeZoneProvider value="Europe/Brussels">
      <main>
        <h1>The page</h1>
        <JoinCommunity community={community()} {...props} />
      </main>
      <Toaster />
    </AccountTimeZoneProvider>
  </AppDataProvider>
);

const renderJoin = (props: Partial<Parameters<typeof JoinCommunity>[0]> = {}) => render(pageOf(props));

/**
 * The options of the last visit of another page: the test plays the answer of the server
 */
function visitOptions(): { onSuccess?: () => void } {
  const call = router.visit.mock.calls.at(-1) as [string, { onSuccess?: () => void }] | undefined;
  return call?.[1] ?? {};
}

/**
 * The options of the last reload of the page: the test plays the answer of the server
 */
function reloadOptions(): { onSuccess?: () => void } {
  const call = router.reload.mock.calls.at(-1) as [{ onSuccess?: () => void }] | undefined;
  return call?.[0] ?? {};
}

describe('JoinCommunity (#1486)', () => {
  it('offers "Sign up to join Atlas Garden" and "Sign in" to a visitor of an open community (#1578)', () => {
    page.user = null;
    renderJoin();

    expect(screen.getByRole('link', { name: 'Sign up to join Atlas Garden' })).toHaveAttribute('href', '/register');
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
  });

  it('offers "Join" to a signed-in person who is not a member', () => {
    page.user = { cuid: 'u9' };
    renderJoin();

    expect(screen.getByRole('button', { name: 'Join Atlas Garden' })).toBeEnabled();
    expect(screen.queryByRole('link', { name: /Sign/ })).toBeNull();
  });

  it.each([
    ['a visitor', null],
    ['a signed-in person', { cuid: 'u9' }],
  ])('a community without a free place says so to %s, with no button and no way to make an account (#1910)', (_, user) => {
    page.user = user;
    renderJoin({ community: community({ is_full: true }), label: 'Join to comment' });

    expect(screen.getByText(FULL)).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
    expect(screen.queryByText(JOIN_NOTE)).toBeNull();
  });

  it.each([
    ['a visitor', null],
    ['a signed-in person', { cuid: 'u9' }],
  ])('during a pause of the joins, %s reads until when, with no button and no way to make an account (#1910)', (_, user) => {
    page.user = user;
    renderJoin({ community: community({ joins_paused_until: UNTIL }), label: 'Join to comment' });

    expect(screen.getByText(PAUSED)).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
    expect(screen.queryByText(JOIN_NOTE)).toBeNull();
    expect(document.body).toHaveFocus();
  });

  it('loads the page again when the time of a pause is over (#1910)', () => {
    vi.useFakeTimers();
    renderJoin({ community: community({ joins_paused_until: new Date(Date.now() + 10_000).toISOString() }) });
    expect(router.reload).not.toHaveBeenCalled();
    vi.advanceTimersByTime(30_000);
    vi.useRealTimers();
    expect(router.reload).toHaveBeenCalledOnce();
  });

  it('a pause started while the page was open: its end stands in the place of the button, in the time zone of the account (#1910)', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'Nobody new can join until 6 January 2031, 13:05.',
      errors: {},
      pausedUntil: UNTIL,
    });
    const { rerender } = renderJoin();
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    expect(await screen.findByText(PAUSED)).toHaveFocus();
    expect(screen.queryByRole('button', { name: 'Join Atlas Garden' })).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(router.visit).not.toHaveBeenCalled();
    expect(router.reload).toHaveBeenCalledTimes(1);
    rerender(pageOf({ community: community({ joins_paused_until: UNTIL }) }));
    expect(screen.getAllByText(PAUSED)).toHaveLength(1);
    expect(screen.getByText(PAUSED)).toHaveFocus();
    // A page that loads again later knows more than this refusal
    rerender(pageOf({ community: community({ is_full: true }) }));
    expect(screen.getByText(FULL)).toBeInTheDocument();
    expect(screen.queryByText(PAUSED)).toBeNull();
  });

  it('keeps a name that goes from right to left apart from the sentence of a full community (#1910)', () => {
    page.user = { cuid: 'u9' };
    renderJoin({ community: community({ name: 'חורש', is_full: true }) });

    expect(screen.getByText(/is full at the moment/).textContent).toBe(
      '\u2068חורש\u2069 is full at the moment. You can join when there is a place.',
    );
  });

  it('the last place went while the page was open: the sentence stands in the place of the button, with the focus (#1910)', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 403,
      message: FULL,
      errors: {},
      isOfPlan: true,
    });
    const { rerender } = renderJoin();
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    expect(await screen.findByText(FULL)).toHaveFocus();
    expect(screen.queryByRole('button', { name: 'Join Atlas Garden' })).toBeNull();
    expect(screen.queryByText(JOIN_NOTE)).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(router.visit).not.toHaveBeenCalled();

    // The page loads again without a word when that fails: another way in, and the text around, then know it too
    expect(router.reload).toHaveBeenCalledTimes(1);
    const { onHttpException, onNetworkError } = router.reload.mock.calls[0]![0];
    expect(onNetworkError()).toBe(false);
    expect(onHttpException({ status: 503, data: null })).toBe(false);
    expect(onHttpException({ status: 404, data: { component: 'Error' } })).toBe(false);
    // The page without access is a 403 too, and it is the page: the router takes it
    expect(onHttpException({ status: 403, data: { component: 'Communities/NoAccess' } })).toBeUndefined();
    rerender(pageOf({ community: community({ is_full: true }) }));
    expect(screen.getAllByText(FULL)).toHaveLength(1);
    expect(screen.getByText(FULL)).toHaveFocus();

    // The page of now has the last word: somebody left, and people can join
    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByText(FULL)).toBeInTheDocument();
    rerender(pageOf({ community: community() }));
    expect(screen.queryByText(FULL)).toBeNull();
    expect(screen.getByRole('button', { name: 'Join Atlas Garden' })).toBeInTheDocument();
  });

  it('the sentence of a full community takes no focus from a field where the person writes (#1910)', async () => {
    page.user = { cuid: 'u9' };
    let answer: (result: Awaited<ReturnType<typeof knowiiApiClient.communities.members.join>>) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    render(<input aria-label="Search" />);
    renderJoin();
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));
    await userEvent.type(screen.getByLabelText('Search'), 'note');
    answer({ ok: false, status: 403, message: FULL, errors: {}, isOfPlan: true });

    expect(await screen.findByText(FULL)).toBeInTheDocument();
    expect(screen.getByLabelText('Search')).toHaveFocus();
  });

  it('shows nothing to a member', () => {
    page.user = { cuid: 'u9' };
    const { container } = render(
      <AppDataProvider>
        <JoinCommunity community={community({ is_member: true })} />
      </AppDataProvider>,
    );

    expect(container).toBeEmptyDOMElement();
  });

  it('joins with the keyboard and loads the page again as a member', async () => {
    page.user = { cuid: 'u9' };
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: PAGE } },
    });
    renderJoin();

    screen.getByRole('button', { name: 'Join Atlas Garden' }).focus();
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(join).toHaveBeenCalledWith('c1', PAGE));
    await waitFor(() => expect(router.reload).toHaveBeenCalled());
  });

  it('keeps the focus on the button while it works, and ignores a second press', async () => {
    page.user = { cuid: 'u9' };
    let finish: (value: Awaited<ReturnType<typeof knowiiApiClient.communities.members.join>>) => void = () => undefined;
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockReturnValue(new Promise((resolve) => (finish = resolve)));
    renderJoin();

    const button = screen.getByRole('button', { name: 'Join Atlas Garden' });
    button.focus();
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(button).toHaveAttribute('aria-busy', 'true'));
    expect(button).toHaveFocus();
    expect(button).toBeEnabled();
    await userEvent.keyboard('{Enter}');
    expect(join).toHaveBeenCalledTimes(1);

    finish({ ok: false, status: 422, message: 'No', errors: {} });
    await waitFor(() => expect(button).toHaveAttribute('aria-busy', 'false'));
  });

  it.each([
    ['the search', '?kind=posts&query=atomic%20notes%20%26%20more', '?query=atomic%20notes%20%26%20more'],
    ['the members', '?query=ada', '?query=ada'],
    ['a page without a question', '?kind=posts', ''],
    ['a question that is too long to go along', `?query=${'%C3%A9'.repeat(400)}`, ''],
  ])('takes the question of the link along: %s', async (_, address, sent) => {
    page.user = { cuid: 'u9' };
    const search = '/community/atlas-garden/search';
    window.history.replaceState({}, '', `${search}${address}`);
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: `${search}?query=atomic+notes` } },
    });
    renderJoin();
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    await waitFor(() => expect(join).toHaveBeenCalledWith('c1', `${search}${sent}`));
    // The same page: it loads again, with all that its address says
    await waitFor(() => expect(router.reload).toHaveBeenCalledTimes(1));
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('after a community closed, the page loads again: the button goes, no sentence says the opposite, and the title has the focus', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'This community is by invitation only.',
      errors: {},
    });
    const { rerender } = renderJoin();
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('This community is by invitation only.');
    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.reload.mock.calls[0]![0].onNetworkError()).toBe(false);
    rerender(pageOf({ community: community({ join_policy: 'invitation' }) }));
    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Join Atlas Garden' })).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByRole('heading', { level: 1, name: 'The page' })).toHaveFocus();
  });

  it('a refusal that says nothing of the community keeps the page as it is', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 429,
      message: 'Too many requests',
      errors: {},
    });
    renderJoin();
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Too many requests');
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('shows the message of the refusal, tied to the button, and stays', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'You cannot join this community by yourself. Ask the team for an invitation.',
      errors: {},
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('You cannot join this community by yourself. Ask the team for an invitation.');
    expect(screen.getByRole('button', { name: 'Join Atlas Garden' })).toHaveAccessibleDescription(
      `${JOIN_NOTE} You cannot join this community by yourself. Ask the team for an invitation.`,
    );
    // The page of now offers "Join" still: the message and the focus stay
    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByRole('alert')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Join Atlas Garden' })).toHaveFocus();
  });
});

describe('JoinCommunity says what joining does (#1578)', () => {
  it('names the community on the button, with one line under it that describes the button', () => {
    page.user = { cuid: 'u9' };
    renderJoin();

    const button = screen.getByRole('button', { name: 'Join Atlas Garden' });
    expect(screen.getByText(JOIN_NOTE)).toBeInTheDocument();
    expect(button).toHaveAccessibleDescription(JOIN_NOTE);
  });

  it('takes another label, with the same line ("Join to comment")', () => {
    page.user = { cuid: 'u9' };
    renderJoin({ label: 'Join to comment' });

    expect(screen.getByRole('button', { name: 'Join to comment' })).toHaveAccessibleDescription(JOIN_NOTE);
    expect(screen.queryByRole('button', { name: 'Join Atlas Garden' })).toBeNull();
  });

  it('confirms the join in a status message, and gives the focus to the title of the page that loads again', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: PAGE } },
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    await waitFor(() => expect(router.reload).toHaveBeenCalled());
    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent('You joined Atlas Garden'));

    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByRole('heading', { level: 1, name: 'The page' })).toHaveFocus();
  });

  it('says in the toast when the join hid the person from the member lists, and keeps the toast (#1396)', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: true, landing: PAGE } },
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent('You joined Atlas Garden'));
    expect(toast).toHaveTextContent(HIDDEN_FROM_MEMBER_LIST);
    expect(HIDDEN_FROM_MEMBER_LIST).toBe(
      'In the tool that this community used before, you chose to be hidden from its member list. So you are hidden from the member lists of all your communities here. You can change this in your account settings.',
    );
    // A link to the switch of the profile (#1795)
    expect(screen.getByRole('link', { name: MEMBER_LIST_SETTING_LINK })).toHaveAttribute('href', '/profile.show#member-list');
    expect(MEMBER_LIST_SETTING_LINK).toBe('Open the member list setting');
  });

  it('says nothing more in the toast when the join hid nobody (#1396)', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: PAGE } },
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent('You joined Atlas Garden'));
    expect(toast).not.toHaveTextContent(HIDDEN_FROM_MEMBER_LIST);
    expect(screen.queryByRole('link', { name: MEMBER_LIST_SETTING_LINK })).toBeNull();
  });

  it('gives the focus to the element that the page chooses after the join', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: PAGE } },
    });
    render(
      <AppDataProvider>
        <label htmlFor="field">Write a comment</label>
        <textarea id="field" />
        <JoinCommunity community={community()} label="Join to comment" focusAfterJoin={() => document.getElementById('field')} />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Join to comment' }));
    await waitFor(() => expect(router.reload).toHaveBeenCalled());

    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByRole('textbox', { name: 'Write a comment' })).toHaveFocus();
  });
});

describe('JoinCommunity goes to the page after the join (#1398)', () => {
  it('sends the page of the person, and loads it again when the server answers that page', async () => {
    page.user = { cuid: 'u9' };
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: PAGE } },
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    await waitFor(() => expect(router.reload).toHaveBeenCalled());
    expect(join).toHaveBeenCalledWith('c1', PAGE);
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('opens another page that the server answers, and gives the focus to its title, after the toast', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: WELCOME } },
    });
    // The element that the page of before chooses is not the one of the next page
    render(
      <AppDataProvider>
        <main>
          <h1>The page</h1>
          <label htmlFor="field">Write a comment</label>
          <textarea id="field" />
          <JoinCommunity community={community()} focusAfterJoin={() => document.getElementById('field')} />
        </main>
        <Toaster />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith(WELCOME, expect.anything()));
    expect(router.reload).not.toHaveBeenCalled();
    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent('You joined Atlas Garden'));

    act(() => visitOptions().onSuccess?.());
    expect(screen.getByRole('heading', { level: 1, name: 'The page' })).toHaveFocus();
  });

  it('keeps the toast of a join that hid the person when another page opens (#1396)', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: true, landing: WELCOME } },
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith(WELCOME, expect.anything()));
    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent(HIDDEN_FROM_MEMBER_LIST));
    expect(screen.getByRole('link', { name: MEMBER_LIST_SETTING_LINK })).toBeInTheDocument();
  });

  it('keeps the toast of a join that hid the person when the same page loads again (#1396)', async () => {
    page.user = { cuid: 'u9' };
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: true, landing: PAGE } },
    });
    renderJoin();

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    await waitFor(() => expect(router.reload).toHaveBeenCalled());
    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent(HIDDEN_FROM_MEMBER_LIST));
  });
});

describe('JoinCommunity in a community by invitation (#1578)', () => {
  it('tells a signed-in person who is not a member to ask for an invitation, with no button', () => {
    page.user = { cuid: 'u9' };
    renderJoin({ community: community({ join_policy: 'invitation' }) });

    expect(screen.getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('tells a visitor the same, with no "Sign in" (the top bar has it) and no "Sign up" (#1594)', () => {
    page.user = null;
    renderJoin({ community: community({ join_policy: 'invitation' }) });

    expect(screen.getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.queryByRole('link')).toBeNull();
    expect(within(document.body).queryByRole('button')).toBeNull();
  });

  it('shows nothing to a member of a community by invitation', () => {
    page.user = { cuid: 'u9' };
    const { container } = render(
      <AppDataProvider>
        <JoinCommunity community={community({ join_policy: 'invitation', is_member: true })} />
      </AppDataProvider>,
    );

    expect(container).toBeEmptyDOMElement();
  });
});

describe('JoinCommunity from a link to a program (#1883)', () => {
  const PROGRAM = '/community/atlas-garden/program/first-steps';
  const NOT_FOUND = 'We did not find the program of this link.';

  async function joinFrom(address: string, landing: string, hidden = false, fromProgramLink = true) {
    page.user = { cuid: 'u9' };
    window.history.replaceState({}, '', address);
    const join = vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      data: { community: community(), metadata: { hidden_from_member_list: hidden, landing } },
    });
    renderJoin({ fromProgramLink });
    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));
    const toast = await screen.findByRole('status');
    await waitFor(() => expect(toast).toHaveTextContent('You joined Atlas Garden'));
    return join;
  }

  it('loads the same address again when the member sees the program, and says nothing more', async () => {
    const join = await joinFrom(PROGRAM, PROGRAM);

    expect(join).toHaveBeenCalledWith('c1', PROGRAM);
    await waitFor(() => expect(router.reload).toHaveBeenCalledOnce());
    expect(router.visit).not.toHaveBeenCalled();
    expect(screen.queryByText(NOT_FOUND)).toBeNull();

    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  });

  it('takes an address with a slash at its end as the same address', async () => {
    const join = await joinFrom(`${PROGRAM}/`, PROGRAM);

    expect(join).toHaveBeenCalledWith('c1', PROGRAM);
    await waitFor(() => expect(router.reload).toHaveBeenCalledOnce());
    expect(screen.queryByText(NOT_FOUND)).toBeNull();
  });

  it('keeps the address "/" as it is', async () => {
    const join = await joinFrom('/', '/', false, false);

    expect(join).toHaveBeenCalledWith('c1', '/');
    await waitFor(() => expect(router.reload).toHaveBeenCalledOnce());
  });

  it('says that the program was not found when the server answers another page, and the message stays', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      await joinFrom(PROGRAM, WELCOME);

      await waitFor(() => expect(router.visit).toHaveBeenCalledWith(WELCOME, expect.anything()));
      expect(screen.getByRole('status')).toHaveTextContent(/You joined Atlas Garden.*We did not find the program of this link\./);
      act(() => vi.advanceTimersByTime(60_000));
      expect(screen.getByText(NOT_FOUND)).toBeInTheDocument();
    } finally {
      vi.useRealTimers();
    }
  });

  it('says both when the join also hid the person', async () => {
    await joinFrom(PROGRAM, WELCOME, true);

    expect(await screen.findByText(`${NOT_FOUND} ${HIDDEN_FROM_MEMBER_LIST}`)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: MEMBER_LIST_SETTING_LINK })).toBeInTheDocument();
  });

  it('says nothing of a program on the other pages', async () => {
    await joinFrom('/community/atlas-garden', WELCOME, false, false);

    await waitFor(() => expect(router.visit).toHaveBeenCalled());
    expect(screen.queryByText(NOT_FOUND)).toBeNull();
  });

  it('says that no answer came, and the button works again', async () => {
    page.user = { cuid: 'u9' };
    window.history.replaceState({}, '', PROGRAM);
    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'));
    renderJoin({ fromProgramLink: true });

    await userEvent.click(screen.getByRole('button', { name: 'Join Atlas Garden' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not reach the server. Check your connection, then try again.');
    const button = screen.getByRole('button', { name: 'Join Atlas Garden' });
    expect(button).toHaveFocus();
    expect(button).toHaveAttribute('aria-busy', 'false');
    expect(button).toHaveAccessibleDescription(`${JOIN_NOTE} Could not reach the server. Check your connection, then try again.`);
  });

  // The first press joined, and its answer got lost: the second one learns that the person is a member
  async function pressTwice(landing: string) {
    page.user = { cuid: 'u9' };
    window.history.replaceState({}, '', PROGRAM);
    vi.spyOn(knowiiApiClient.communities.members, 'join')
      .mockResolvedValueOnce({
        ok: false,
        status: 0,
        message: 'Could not reach the server. Check your connection, then try again.',
        errors: {},
      })
      .mockResolvedValueOnce({ ok: false, status: 422, message: 'You are already a member of this community', errors: {}, landing });
    renderJoin({ fromProgramLink: true });
    const button = screen.getByRole('button', { name: 'Join Atlas Garden' });

    await userEvent.click(button);
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not reach the server. Check your connection, then try again.');
    expect(router.reload).not.toHaveBeenCalled();
    await userEvent.click(button);
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('You joined Atlas Garden'));
    expect(screen.queryByRole('alert')).toBeNull();
  }

  it('goes on as after a join when the answer of the join got lost', async () => {
    await pressTwice(PROGRAM);

    await waitFor(() => expect(router.reload).toHaveBeenCalledOnce());
    expect(router.visit).not.toHaveBeenCalled();
    act(() => reloadOptions().onSuccess?.());
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  });

  it('says that the program was not found also when the answer of the join got lost', async () => {
    await pressTwice(WELCOME);

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith(WELCOME, expect.anything()));
    expect(screen.getByText(NOT_FOUND)).toBeInTheDocument();
  });
});
