import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, Community } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider } from '@/Components/ui';
import { JoinPauseControl } from './JoinPauseControl';

const community = { cuid: 'c1', name: 'Writers Club', slug: 'writers-club', visibility: 'private', join_policy: 'open' } as Community;
const paused = { ...community, joins_paused_until: '2031-01-06T13:05:27Z' };

const START = 'Nobody new for 7 days';
const END = 'End the pause';
const NO_PAUSE =
  'You can pause new members for 7 days: nobody can then join by themselves, not even with an invite link. People whom the team invites by email can still join.';
const PAUSE =
  'Nobody new can join until Mon 6 Jan 2031, 14:05 Central European Standard Time. People whom the team invites by email can still join.';

const pageOf = (value: Community, onSaved?: (community: Community) => void) => (
  <AccountTimeZoneProvider value="Europe/Brussels">
    <main>
      <h2>Who can join</h2>
      <JoinPauseControl community={value} onSaved={onSaved} />
    </main>
  </AccountTimeZoneProvider>
);
const saved = (data: Community): ApiResult<Community> => ({ ok: true, message: '', data });
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

beforeEach(() => {
  vi.restoreAllMocks();
});

describe('JoinPauseControl (#1910)', () => {
  it('says what the pause does, and what still works, before the press', async () => {
    render(pageOf(community));

    expect(screen.getByRole('heading', { level: 3, name: 'Pause new members' })).toBeInTheDocument();
    expect(screen.getByRole('status').textContent).toBe(NO_PAUSE);
    expect(screen.getByRole('button', { name: START })).toHaveAccessibleDescription(NO_PAUSE);
    expect(screen.queryByRole('button', { name: END })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('starts at once, says the end in the time zone of the account, and keeps the focus on the button that ends it', async () => {
    const start = vi.spyOn(knowiiApiClient.communities, 'pauseJoins').mockResolvedValue(saved(paused));
    const onSaved = vi.fn();
    render(pageOf(community, onSaved));
    await userEvent.click(screen.getByRole('button', { name: START }));

    expect(start).toHaveBeenCalledExactlyOnceWith('c1');
    expect(screen.getByRole('status')).toHaveTextContent(PAUSE);
    expect(screen.getByRole('button', { name: END })).toHaveFocus();
    expect(screen.queryByRole('button', { name: START })).toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(onSaved).toHaveBeenCalledExactlyOnceWith(paused);
    expect(await violations()).toEqual([]);
  });

  it('"End the pause" ends it', async () => {
    const end = vi.spyOn(knowiiApiClient.communities, 'endJoinPause').mockResolvedValue(saved(community));
    const start = vi.spyOn(knowiiApiClient.communities, 'pauseJoins');
    render(pageOf(paused));
    await userEvent.click(screen.getByRole('button', { name: END }));

    expect(end).toHaveBeenCalledExactlyOnceWith('c1');
    expect(start).not.toHaveBeenCalled();
    expect(screen.getByRole('status').textContent).toBe(`The pause is over. ${NO_PAUSE}`);
    expect(screen.getByRole('button', { name: START })).toHaveFocus();
  });

  it('says that the pause is over when it ends by itself', () => {
    const { rerender } = render(pageOf(paused));
    rerender(pageOf(community));
    expect(screen.getByRole('status').textContent).toBe(`The pause is over. ${NO_PAUSE}`);
  });

  it('a second press while it saves does nothing, and the button stays enabled', async () => {
    let answer: (result: ApiResult<Community>) => void = () => undefined;
    const start = vi.spyOn(knowiiApiClient.communities, 'pauseJoins').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    render(pageOf(community));
    const button = screen.getByRole('button', { name: START });
    await userEvent.click(button);
    await userEvent.click(button);

    expect(start).toHaveBeenCalledTimes(1);
    expect(button).toHaveAttribute('aria-busy', 'true');
    expect(button).toBeEnabled();
    expect(button).not.toHaveAttribute('aria-disabled', 'true');
    expect(within(button).getByText('Saving')).toBeInTheDocument();
    await act(async () => answer(saved(paused)));
    expect(screen.getByRole('button', { name: END })).toHaveAttribute('aria-busy', 'false');
  });

  it('a refusal stands under the button, and nothing changes; the next press takes it away', async () => {
    vi.spyOn(knowiiApiClient.communities, 'pauseJoins')
      .mockResolvedValueOnce({ ok: false, status: 0, message: 'We could not start the pause', errors: {} })
      .mockResolvedValueOnce(saved(paused));
    const onSaved = vi.fn();
    render(pageOf(community, onSaved));
    await userEvent.click(screen.getByRole('button', { name: START }));

    expect(screen.getByRole('alert')).toHaveTextContent('We could not start the pause');
    expect(screen.getByRole('button', { name: START })).toHaveAccessibleDescription(`${NO_PAUSE} We could not start the pause`);
    expect(screen.getByRole('status')).toHaveTextContent(NO_PAUSE);
    expect(onSaved).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    await userEvent.click(screen.getByRole('button', { name: START }));
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByRole('button', { name: END })).toBeInTheDocument();
  });

  it('an error goes when the page brings another state', async () => {
    vi.spyOn(knowiiApiClient.communities, 'pauseJoins').mockResolvedValue({
      ok: false,
      status: 0,
      message: 'We could not start the pause',
      errors: {},
    });
    const { rerender } = render(pageOf(community));
    await userEvent.click(screen.getByRole('button', { name: START }));
    expect(screen.getByRole('alert')).toBeInTheDocument();
    rerender(pageOf(paused));
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByRole('button', { name: END })).toHaveAccessibleDescription(PAUSE);
  });

  it('follows the page: another person starts a pause, and it ends', () => {
    const { rerender } = render(pageOf(community));
    rerender(pageOf(paused));
    expect(screen.getByRole('status')).toHaveTextContent(PAUSE);
    expect(screen.getByRole('button', { name: END })).toBeInTheDocument();
    rerender(pageOf(community));
    expect(screen.getByRole('button', { name: START })).toBeInTheDocument();
  });
});
