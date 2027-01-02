import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import axe from 'axe-core';
import { AppDataProvider } from '@knowii/common';
import { emitSocketEvent, fakeEcho } from '@/test-utils/fake-echo';
import { EVENT_END } from '@/test-utils/events';
import { ROOM_IDS } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { CHAT_IDS, ROOM_TIMES, endRoomWorld, passes, roomEvent, show, startRoomWorld } from '@/test-utils/room-page';
import { playNotes } from './DeviceControls';
import { EventRoom } from './EventRoom';
import { RoomFrame } from './RoomFrame';

const page = vi.hoisted(() => ({ props: { auth: { user: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada' } } } }));
vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: { on: vi.fn(() => vi.fn()) },
  usePage: () => page,
  Head: () => null,
}));
vi.mock('./DeviceControls', async (original) => ({ ...(await original<object>()), playNotes: vi.fn() }));

const MINUTE = 60_000;
const QUESTION = 'Your group: Group 2';
let world: RoomWorld;
let stop: () => void;
const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const press = async (name: string | RegExp, ms = 400) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(ms);
};
const violations = async () =>
  (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations;
const aloud = () => screen.getAllByRole('status').map((one) => one.textContent);
const question = () => screen.queryByRole('dialog', { name: QUESTION });

async function toDoor() {
  stop = world.session.start(ROOM_TIMES);
  await passes();
  world.session.toDoor();
  await show(
    <AppDataProvider>
      <RoomFrame chatIds={CHAT_IDS} session={world.session} title="Review" when="" endsAt={EVENT_END} me={me} hostName="Ben Host" />
    </AppDataProvider>,
  );
  await passes(50);
}

async function goIn() {
  await world.api.comesIn('u2');
  await toDoor();
  await press('Join');
}

async function opens(groups = [['u4'], ['u1', 'u3', 'u5']], minutes = 10) {
  const all = world.api.opensGroups(groups, minutes);
  world.session.lookAtGroups();
  await passes(1100);
  return all;
}

async function goToGroup(minutes = 10) {
  await goIn();
  const [, group] = await opens(undefined, minutes);
  await press('Go to Group 2');
  return group?.room ?? '';
}

beforeEach(() => {
  world = startRoomWorld();
  world.api.openRoom();
  stop = () => undefined;
  vi.stubGlobal('Echo', fakeEcho);
  vi.mocked(playNotes).mockClear();
});
afterEach(async () => {
  stop();
  await passes();
  endRoomWorld();
});

describe('the small groups on the screen of a member (#2049)', () => {
  it('says in the group where the person is, until when, and that nobody is recorded', async () => {
    world.api.records({ is_planned: true, is_skipped: true });
    const room = await goToGroup();
    const title = screen.getByRole('heading', { name: 'Group 2' });
    await waitFor(() => expect(title).toHaveFocus());
    expect(title.parentElement).toHaveTextContent('Small group of Review, until 16:10 · 10 minutes left');
    expect(screen.getByText('Not recorded')).toBeVisible();
    expect(screen.queryByText(/Not recorded yet|Nobody else is here/)).toBeNull();
    expect(aloud().join()).toContain('You are in Group 2. Your microphone is off.');
    expect(aloud().join()).toContain('You are the first one here. Cem Aksoy and Eli Stone were asked to come too.');

    vi.mocked(playNotes).mockClear();
    await world.api.comesIn('u3', room);
    await passes(50);
    expect(aloud().join()).toContain('Cem Aksoy came in.');
    await world.api.comesIn('u2', room);
    await passes(50);
    expect(aloud().join()).toContain('Ben Host, who runs the session, came in.');
    expect(playNotes).toHaveBeenCalledTimes(2);
    await passes(7000);
    expect(aloud().join()).not.toContain('came in');
    world.api.media.remove(room, 'u3');
    world.api.media.remove(room, 'u2');
    await passes(50);
    expect(aloud().join()).toContain('Nobody else is in this group now.');
    expect(await violations()).toEqual([]);
  });

  it('asks once, with who is there, until when and what goes along, and takes no text and no press', async () => {
    await goIn();
    await press('Chat');
    const field = await screen.findByRole('textbox');
    fireEvent.change(field, { target: { value: 'I think' } });
    field.focus();
    await opens();
    const dialog = screen.getByRole('dialog', { name: QUESTION });
    expect(dialog).toHaveTextContent('With Cem Aksoy and Eli Stone.');
    expect(dialog).toHaveTextContent('Until 16:10, in 10 minutes. Then we bring you back.');
    expect(dialog).toHaveTextContent('We record nothing in a small group.');
    expect(playNotes).toHaveBeenCalledOnce();
    // Not a button: an Enter that was on its way presses nothing
    await waitFor(() => expect(dialog).toHaveFocus());
    expect(await violations()).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'Microphone off' }));
    await passes(50);
    expect(within(dialog).getByRole('button', { name: 'Microphone on' })).toBeVisible();

    await press('Stay here');
    expect(question()).toBeNull();
    expect(screen.getByRole('textbox')).toHaveValue('I think');
    expect(world.api.joins).toHaveLength(1);
    // The way stays. Its time runs, and nobody reads it aloud
    expect(screen.getByText(/Your group: Group 2\. 10 minutes left/)).toBeVisible();
    await passes(MINUTE);
    expect(screen.getByText(/Your group: Group 2\. 9 minutes left/)).toBeVisible();
    expect(aloud().join()).not.toContain('minutes left');
    expect(question()).toBeNull();
  });

  it('says the last minute one time, brings the person back, and says that too', async () => {
    await goToGroup(2);
    vi.mocked(playNotes).mockClear();
    const said: string[] = [];
    const observer = new MutationObserver(() => said.push(aloud().join()));
    observer.observe(document.body, { childList: true, subtree: true, characterData: true });
    await passes(1.5 * MINUTE);
    expect(screen.getByText('Last minute')).toBeVisible();
    expect(screen.getByText('One minute left. Then we bring you back to the session.')).toBeVisible();
    expect(playNotes).toHaveBeenCalledOnce();
    await passes(MINUTE / 2 + 2100);
    observer.disconnect();
    // The words come one time and stay: a screen reader reads what is new only
    const has = said.map((one) => one.includes('One minute left.'));
    expect(has.filter((one, at) => one && !has[at - 1])).toHaveLength(1);
    const title = screen.getByRole('heading', { name: 'Review' });
    await waitFor(() => expect(title).toHaveFocus());
    expect(aloud().join()).toContain('You are back in the session. Your microphone is off.');
    expect(screen.queryByText('Not recorded')).toBeNull();
  });

  it('brings the person back when the host closes the groups, and says nothing of a minute', async () => {
    await goToGroup();
    vi.spyOn(Math, 'random').mockReturnValue(0.5);
    world.api.closesGroups();
    world.session.lookAtGroups();
    await passes(600);
    expect(aloud().join()).toContain('You are going back to the session.');
    expect(aloud().join()).not.toContain('One minute left');
    await passes(1100);
    expect(aloud().join()).toContain('You are back in the session. Your microphone is off.');
  });

  it('asks where to go after "Leave", and says who reads the chat', async () => {
    await goToGroup();
    await press('Chat');
    const field = await screen.findByRole('textbox');
    expect(field).toHaveAccessibleDescription(expect.stringContaining('Everybody in the session reads this chat, not only your group.'));
    expect(screen.getByRole('button', { name: 'Send to everybody' })).toBeVisible();
    await press('Leave');
    const dialog = within(screen.getByRole('dialog', { name: 'Where do you want to go?' }));
    expect(dialog.getAllByRole('button').map((one) => one.textContent)).toEqual(
      expect.arrayContaining(['Back to the session', 'Leave the session', 'Stay']),
    );
    fireEvent.click(dialog.getByRole('button', { name: 'Back to the session' }));
    await passes(400);
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Review' })).toHaveFocus());
    expect(screen.queryByText(/not only your group/)).toBeNull();
    // The group is still open, and the question does not come a second time
    expect(question()).toBeNull();
    await press('Go to Group 2');
    await press('Leave');
    await press('Leave the session');
    expect(world.session.getState()).toMatchObject({ step: 'page', back: 'left' });
  });

  it('says where the others are to a host and to a person who comes during a round', async () => {
    world.api.room = { can_run: true, can_moderate: true };
    world.api.records({ is_planned: true });
    await world.api.comesIn('u2');
    const [group] = world.api.opensGroups([['u2', 'u3']]);
    await world.api.comesIn('u3', group?.room);
    await toDoor();
    await press('Join without being recorded');
    expect(aloud().join()).toContain('The others are in small groups until 16:10.');
    expect(screen.queryByText(/Nobody else is here/)).toBeNull();
    // Our server refuses a recording now
    expect(screen.queryByRole('button', { name: 'Record' })).toBeNull();
    expect(screen.queryByText('Not recorded yet')).toBeNull();
    await passes(10 * MINUTE + 31_000);
    expect(screen.queryByText(/small groups until/)).toBeNull();
    expect(screen.getAllByRole('button', { name: 'Record' })[0]).toBeVisible();
  });

  it('hears on the own channel that groups opened, for this event only', async () => {
    const event = roomEvent();
    await show(
      <AppDataProvider>
        <EventRoom event={event} ids={ROOM_IDS} now={new Date(event.starts_at)} makes={world.api.makes} />
      </AppDataProvider>,
    );
    await press('Join');
    await waitFor(() => screen.getByRole('heading', { name: /Before you go in/ }));
    fireEvent.click(screen.getAllByRole('button', { name: 'Join' }).at(-1) as HTMLElement);
    await passes(100);
    world.api.opensGroups([['u4'], ['u1', 'u3']]);
    emitSocketEvent('user.u1', 'session.groups.changed', { community_cuid: 'c1', event_cuid: 'another' });
    await passes(1100);
    expect(question()).toBeNull();
    emitSocketEvent('user.u1', 'session.groups.changed', { community_cuid: 'c1', event_cuid: 'e1' });
    await passes(1100);
    expect(question()).not.toBeNull();
  });

  it.each([
    ['Come back to Group 2', 'Group 2'],
    ['Back to the session', 'Review'],
  ])('has both ways at the door after the page was loaded again, and asks nothing twice: %s', async (way, name) => {
    world.api.opensGroups([['u4'], ['u1', 'u3']]);
    await toDoor();
    await press(way);
    expect(screen.getByRole('heading', { name })).toBeVisible();
    expect(screen.queryByRole('dialog', { name: /Your group|small groups/ })).toBeNull();
    expect(screen.queryAllByRole('button', { name: 'Go to Group 2' })).toHaveLength(name === 'Review' ? 1 : 0);
  });
});
