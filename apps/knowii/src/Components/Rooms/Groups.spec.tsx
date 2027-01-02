import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import axe from 'axe-core';
import { AppDataProvider } from '@knowii/common';
import { startHistoryMoves } from '@/history-moves';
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

// As main.tsx, before the application
beforeAll(() => startHistoryMoves());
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
    world.api.records({ is_planned: true, last_ended_because: 'groups' });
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
    await world.api.comesIn('u4');
    await passes(MINUTE + 1000);
    const ofRecording = /a replay is planned|The small groups opened/;
    expect(aloud().join()).not.toMatch(ofRecording);
    await passes(9 * MINUTE + 30_000);
    expect(screen.queryByText(/small groups until/)).toBeNull();
    expect(screen.getAllByRole('button', { name: 'Record' })[0]).toBeVisible();
    expect(aloud().join()).toMatch(ofRecording);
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

  it('names who runs the session, also beside others who come in, and asks again for another round', async () => {
    const room = await goToGroup();
    await act(async () => void (await Promise.all(['u3', 'u2'].map((one) => world.api.comesIn(one, room)))));
    await passes(50);
    expect(aloud().join()).toContain('Ben Host, who runs the session, came in.');
    world.api.media.remove(room, 'u3');
    await passes(1100);
    await world.api.comesIn('u3', room);
    await passes(50);
    expect(aloud().join()).toContain('Ben Host, who runs the session, came in.');
    world.api.closesGroups();
    await opens([['u4'], ['u1', 'u5']]);
    await passes(3000);
    expect(question()).toHaveTextContent('With Eli Stone.');
  });

  it('asks nothing about a recording while groups are open', async () => {
    world.api.records();
    await goIn();
    world.api.recordingIs('running');
    await passes(1100);
    expect(screen.getByRole('dialog', { name: /record this session/ })).toBeVisible();
    await opens();
    await passes(500);
    // Also not below the question about the group
    expect(screen.queryByText(/wants to record this session/)).toBeNull();
  });

  it('asks where to after "Back" of the browser, and a person who runs the session before they leave it', async () => {
    world.api.room = { can_run: true };
    await goToGroup();
    window.history.back();
    await passes(1000);
    expect(screen.getByRole('dialog', { name: 'Where do you want to go?' })).toBeVisible();
    await press('Leave the session');
    expect(screen.getByRole('dialog', { name: 'Leave the session?' })).toBeVisible();
    expect(world.session.getState().step).toBe('in');
  });

  it('asks nothing over another question, nor after the time', async () => {
    await goIn();
    world.api.isOffline = true;
    world.api.connection.end('lost');
    await passes(100);
    world.api.opensGroups([['u4'], ['u1', 'u3']], 1);
    world.api.isOffline = false;
    world.api.connectsAfter = new Promise((done) => setTimeout(done, 5000));
    world.session.lookAtGroups();
    await passes(3000);
    expect(world.session.getState()).toMatchObject({ isAway: true, room: { groups: { yours: { number: 2 } } } });
    expect(question()).toBeNull();
    await passes(5000);
    expect(question()).not.toBeNull();
    world.api.isOffline = true;
    await passes(MINUTE);
    expect(question()).toBeNull();
  });

  it('has one line for the way back while the line is lost, and takes no focus out of a text', async () => {
    await goToGroup();
    await press('Chat');
    const field = await screen.findByRole('textbox');
    field.focus();
    world.api.isOffline = true;
    world.api.connection.end('lost');
    await passes(100);
    expect(aloud().join()).toContain('Connecting again');
    void world.session.groups.goTo(null);
    await passes(100);
    expect(aloud().join()).toContain('You are going back to the session.');
    expect(aloud().join()).not.toContain('Connecting again');
    world.api.isOffline = false;
    await passes(6000);
    expect(aloud().join()).toContain('You are back in the session.');
    expect(field).toHaveFocus();
  });

  it('has "Hear the others" when a phone refuses the sound after the way back, which has no press', async () => {
    await goToGroup(1);
    await passes(MINUTE + 2100);
    expect(aloud().join()).toContain('You are back in the session.');
    world.api.connection.holdSound();
    await passes(50);
    await press('Hear the others');
    expect(screen.queryByRole('button', { name: 'Hear the others' })).toBeNull();
  });

  it.each(['Group 2', 'Review'])('has both ways at a door that asks about the recording: %s', async (name) => {
    world.api.records({ is_planned: true });
    world.api.opensGroups([['u4'], ['u1', 'u3']]);
    await toDoor();
    expect(aloud()).toContain('Come back to Group 2:');
    if (name === 'Review') {
      await press('Back to the session');
      expect(aloud()).toContain('Back to the session:');
    }
    await press('Join without being recorded');
    expect(screen.getByRole('heading', { name })).toBeVisible();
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
