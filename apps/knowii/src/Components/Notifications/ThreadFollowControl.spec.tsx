import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { NavigationSpaceGroup } from '@knowii/common';
import { spyOnFollowApi } from '@/test-utils/notifications';
import type { ThreadFollowControlProps } from './ThreadFollowControl';
import { ThreadFollowControl } from './ThreadFollowControl';
import { followSpaceOf } from './thread-follow-words';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
}));

describe('the follow control (#1497, #1584)', () => {
  let api: ReturnType<typeof spyOnFollowApi>;

  beforeEach(() => {
    api = spyOnFollowApi();
    vi.stubGlobal('route', (name: string) => `/${name}`);
  });
  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  const NONE = { state: null, reason: null };
  const FOLLOWING = { state: 'following', reason: 'manual' } as const;
  const MUTED = { state: 'muted', reason: 'manual' } as const;
  const control = (props: Partial<ThreadFollowControlProps> = {}) => (
    <ThreadFollowControl
      communityCuid="c1"
      space={{ cuid: 's1', name: 'Garden talk', muted: false }}
      kind="post"
      cuid="p1"
      isOwn={false}
      follow={NONE}
      {...props}
    />
  );
  const show = (props: Partial<ThreadFollowControlProps> = {}) => render(control(props));
  const group = () => screen.getByRole('group', { name: /^Notifications for this (post|thread)$/ });
  const button = (name: RegExp | string) => screen.getByRole('button', { name });
  const open = async (name: RegExp) => {
    await userEvent.click(button(name));
    return screen.findByRole('menu');
  };
  // The name of each choice and its line
  const choices = (menu: HTMLElement) =>
    within(menu)
      .getAllByRole('menuitem')
      .map((item) => Array.from(item.querySelectorAll('span span')).map((part) => part.textContent));

  it('asks nothing: the state comes with the post', () => {
    show({ follow: FOLLOWING });

    expect(button('Following. Change the notifications for this post')).toBeInTheDocument();
    expect(api.getPost).not.toHaveBeenCalled();
    expect(api.getMessage).not.toHaveBeenCalled();
  });

  // jsdom has no layout: the class is what a test can see
  it('keeps its room while the state is not known, then shows it', () => {
    const { container, rerender } = show({ follow: undefined });
    expect(container.firstChild).toBeEmptyDOMElement();
    expect(container.firstChild).toHaveClass('min-h-11', 'md:min-h-8');

    rerender(control({ follow: FOLLOWING }));
    expect(button(/^Following/)).toBeInTheDocument();
  });

  describe('its words', () => {
    const STOP_POST = 'Only when someone replies to you or mentions you';
    const STOP_OWN = 'Only comments on your post, replies to you and mentions';
    const STOP_THREAD = 'Only when someone mentions you';
    const NOTHING = 'Nothing, also when someone mentions you';

    it.each([
      ['post', false, STOP_POST],
      ['post', true, STOP_OWN],
      ['message', false, STOP_THREAD],
    ] as const)('say what the choices of a %s give (own: %s)', async (kind, isOwn, without) => {
      const thing = kind === 'post' ? 'post' : 'thread';
      const { unmount } = show({ kind, isOwn, follow: FOLLOWING });
      expect(choices(await open(/^Following\./))).toEqual([
        ['Stop following', without],
        [`Mute this ${thing}`, NOTHING],
      ]);
      unmount();

      show({ kind, isOwn, follow: MUTED });
      expect(choices(await open(/^Muted\./))).toEqual([
        ['Follow', `A notification for ${kind === 'message' ? 'new replies' : isOwn ? 'new comments and replies' : 'new comments'}`],
        ['Unmute', 'As it was before you muted it'],
      ]);
    });

    it.each([
      ['post', false, { state: 'following', reason: 'wrote' }, 'You get a notification for new comments, because you wrote this'],
      ['post', false, { state: 'following', reason: 'replied' }, 'You get a notification for new comments, because you replied'],
      ['post', false, FOLLOWING, 'You get a notification for new comments'],
      ['message', false, FOLLOWING, 'You get a notification for new replies'],
      ['post', false, NONE, 'Get a notification for new comments'],
      ['post', false, { state: 'stopped', reason: 'replied' }, 'Get a notification for new comments'],
      ['post', true, { state: 'stopped', reason: 'manual' }, 'You still get a notification for comments on your post'],
      ['message', false, { state: 'stopped', reason: 'manual' }, 'Get a notification for new replies'],
      ['post', false, MUTED, 'You get no notification from this post'],
      ['message', false, MUTED, 'You get no notification from this thread'],
    ] as const)('say what the member gets now: %s (own: %s) %j', (kind, isOwn, follow, hint) => {
      show({ kind, isOwn, follow });
      expect(within(group()).getByText(hint)).toBeInTheDocument();
    });
  });

  it('follows, stops, mutes and ends the mute, says each state, and keeps the focus in the control', async () => {
    show();
    const status = () => screen.getByRole('status');

    await userEvent.click(button('Follow'));
    expect(api.followPost).toHaveBeenCalledWith('c1', 's1', 'p1');
    await waitFor(() => expect(button(/^Following\./)).toHaveFocus());
    expect(status()).toHaveTextContent('Following');

    // With the keyboard alone from here
    await userEvent.keyboard('{Enter}');
    await screen.findByRole('menu');
    await userEvent.keyboard('{Enter}');
    expect(api.stopPost).toHaveBeenCalledWith('c1', 's1', 'p1');
    await waitFor(() => expect(button('Follow')).toHaveFocus());
    expect(status()).toHaveTextContent('Not following');

    await userEvent.tab();
    expect(button('More choices for the notifications of this post')).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    expect(choices(await screen.findByRole('menu'))).toEqual([['Mute this post', 'Nothing, also when someone mentions you']]);
    await userEvent.keyboard('{Enter}');
    expect(api.mutePost).toHaveBeenCalledWith('c1', 's1', 'p1');
    await waitFor(() => expect(button(/^Muted\./)).toHaveFocus());
    expect(status()).toHaveTextContent('Muted');

    // The state from before the mute comes back, with its reason
    api.unmutePost.mockResolvedValue(api.follow('following', 'replied'));
    await userEvent.click(within(await open(/^Muted\./)).getByRole('menuitem', { name: /^Unmute/ }));
    expect(api.unmutePost).toHaveBeenCalledWith('c1', 's1', 'p1');
    expect(api.stopPost).toHaveBeenCalledOnce();
    expect(await screen.findByText('You get a notification for new comments, because you replied')).toBeInTheDocument();
  });

  it('works on a chat thread by its first message', async () => {
    show({ kind: 'message', cuid: 'm1' });

    await userEvent.click(button('Follow'));
    expect(api.followMessage).toHaveBeenCalledWith('c1', 's1', 'm1');
    await screen.findByRole('button', { name: /^Following\./ });
    await userEvent.click(within(await open(/^Following\./)).getByRole('menuitem', { name: /^Mute this thread/ }));
    expect(api.muteMessage).toHaveBeenCalledWith('c1', 's1', 'm1');
    await screen.findByRole('button', { name: /^Muted\./ });
    await userEvent.click(within(await open(/^Muted\./)).getByRole('menuitem', { name: /^Unmute/ }));
    expect(api.unmuteMessage).toHaveBeenCalledWith('c1', 's1', 'm1');
  });

  it('does not take the focus from a person who moved on during the request', async () => {
    let answer: (value: ReturnType<typeof api.follow>) => void = () => undefined;
    api.followPost.mockReturnValue(new Promise((done) => (answer = done)));
    render(
      <>
        {control()}
        <input aria-label="Another field" />
      </>,
    );
    await userEvent.click(button('Follow'));
    await userEvent.click(screen.getByRole('textbox'));

    await act(async () => answer(api.follow('following', 'manual')));

    expect(button(/^Following\./)).toBeInTheDocument();
    expect(screen.getByRole('textbox')).toHaveFocus();
  });

  it('takes a new state of the page, and keeps the own choice when the page gives the old state again', async () => {
    const { rerender } = show();
    await userEvent.click(button('Follow'));
    await screen.findByRole('button', { name: /^Following\./ });

    // The answer of an earlier request
    rerender(control({ follow: { ...NONE } }));
    expect(button(/^Following\./)).toBeInTheDocument();

    rerender(control({ follow: MUTED }));
    expect(button(/^Muted\./)).toBeInTheDocument();
  });

  it.each([
    ['post', FOLLOWING],
    ['post', MUTED],
    ['message', NONE],
    ['message', undefined],
  ] as const)('is one line with the way to the setting while the whole space is muted: %s, %j', (kind, follow) => {
    const muted = { cuid: 's1', name: 'Garden talk', muted: true };
    const { rerender } = show({ kind, space: muted, follow });

    expect(group()).toHaveTextContent(/^You muted this space, so you get nothing from it\. Notification settings for \W*Garden talk\W*$/);
    expect(within(group()).queryByRole('button')).toBeNull();
    expect(screen.getByRole('link', { name: 'Notification settings for Garden talk' })).toHaveAttribute(
      'href',
      '/profile.notifications#notifications-space-s1',
    );

    rerender(control({ kind, space: { ...muted, muted: false }, follow: follow ?? NONE }));
    expect(within(group()).getAllByRole('button').length).toBeGreaterThan(0);
    expect(group()).not.toHaveTextContent('You muted this space');
  });

  it('has another picture for each choice', async () => {
    const pictures = async (name: RegExp) =>
      within(await open(name))
        .getAllByRole('menuitem')
        .map((item) => item.querySelector('svg path')?.getAttribute('d'));
    const { unmount } = show({ follow: FOLLOWING });
    const following = await pictures(/^Following\./);
    unmount();
    show({ follow: MUTED });

    const all = [...following, ...(await pictures(/^Muted\./))];
    expect(all).not.toContain(undefined);
    expect(new Set(all).size).toBe(4);
  });

  it('reads the level of the space in the navigation', () => {
    const groups = (level: string) =>
      [{ spaces: [{ cuid: 's0', locked: true }] }, { spaces: [{ cuid: 's1', notification_level: level }] }] as NavigationSpaceGroup[];
    const space = { cuid: 's1', name: 'Garden talk' };

    expect(followSpaceOf(space, groups('none'))).toEqual({ ...space, muted: true });
    expect(followSpaceOf(space, groups('mine')).muted).toBe(false);
    expect(followSpaceOf({ ...space, cuid: 's0' }, groups('none')).muted).toBe(false);
    expect(followSpaceOf(space, []).muted).toBe(false);
  });

  it('keeps the old state and says "Not saved. Retry." in an alert, with the focus on the button', async () => {
    api.followPost.mockResolvedValue({ ok: false, status: 500, message: 'Failed', errors: {} });
    show();
    const follow = button('Follow');
    await userEvent.click(follow);

    expect(await screen.findByRole('alert')).toHaveTextContent('Not saved. Retry.');
    expect(follow).toHaveFocus();

    api.followPost.mockResolvedValue(api.follow('following', 'manual'));
    await userEvent.click(follow);
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
  });

  it('never uses disabled: a second press while the first waits is ignored', async () => {
    let answer: (value: ReturnType<typeof api.follow>) => void = () => undefined;
    api.followPost.mockReturnValue(new Promise((done) => (answer = done)));
    show();
    const follow = button('Follow');

    await userEvent.click(follow);
    act(() => follow.click());

    expect(follow).not.toBeDisabled();
    expect(follow).toHaveAttribute('aria-disabled', 'true');
    expect(follow).toHaveAttribute('aria-busy', 'true');
    expect(api.followPost).toHaveBeenCalledTimes(1);
    await act(async () => answer(api.follow('following', 'manual')));
  });

  it.each([
    ['not followed', NONE, 'More choices'],
    ['followed', FOLLOWING, 'Following.'],
    ['muted', MUTED, 'Muted.'],
  ])('has no automated violation (axe), open, %s', async (_case, follow, name) => {
    show({ follow });
    await open(new RegExp(`^${name}`));

    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });
});
