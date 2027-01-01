import type * as Inertia from '@inertiajs/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { EventRoom, RoomRecording } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { refused } from '@/test-utils/false-room-api';
import { CHAT_IDS, roomEvent, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import type { RoomWorld } from '@/test-utils/room-page';
import { startHistoryMoves } from '@/history-moves';
import { RoomFrame } from './RoomFrame';
import type { NoMark } from './room-recording';
import { isMissing, noMarkOf } from './room-recording';
import { ROOM_WORDS } from './room-words';

vi.mock('@inertiajs/react', async (load) => ({
  ...(await load<typeof Inertia>()),
  usePage: () => ({ props: { auth: { user: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada' } }, legalPages: [] } }),
  Head: () => null,
}));

/*
 * A replay is planned, and nothing is recorded (#1939, rooms design 7.3): everybody in the room reads it, and the people who can record have
 * "Record" in view. The reader is Ada (u1), and Ben (u2) is there too
 */
const { noMark, noMarkAloud, record, nothingYet, nothingOfThisYet, notThisTime, nothingRecorded, nothingOfThisRecorded, openOwnRecording } =
  ROOM_WORDS;
const MINUTE = 60_000;
let world: RoomWorld;

// As main.tsx, before the application: "Back" of the browser asks in the room
beforeAll(() => startHistoryMoves());
beforeEach(() => {
  world = startRoomWorld();
  world.api.openRoom();
  world.api.records({ is_planned: true });
});
afterEach(() => {
  vi.unstubAllGlobals();
  endRoomWorld();
});

const press = async (name: string | RegExp, ms = 0) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(ms);
};
const marks = () => screen.queryAllByRole('button', { name: new RegExp(`${openOwnRecording}$`) }).map((one) => one.textContent);
const records = () => screen.queryAllByRole('button', { name: record });
// What a screen reader heard, one after the other
const heard: string[] = [];
const listens = () => {
  heard.length = 0;
  new MutationObserver(() => {
    const now = [...document.body.children].map((one) => one.querySelector(':scope > p[role=status]')?.textContent ?? '').join('');
    if (now !== '' && now !== heard.at(-1)) {
      heard.push(now);
    }
  }).observe(document.body, { subtree: true, childList: true, characterData: true });
};

async function goIn({ host = 'u2', others = ['u2'] }: { host?: string; others?: string[] } = {}): Promise<void> {
  for (const cuid of others) {
    await world.api.comesIn(cuid);
  }
  const { session } = world;
  const event = roomEvent();
  session.start({ starts_at: event.starts_at, ends_at: event.ends_at });
  await show(
    <RoomFrame
      chatIds={CHAT_IDS}
      session={session}
      title="Review of the week"
      when="Tue 18 Nov, 17:00"
      endsAt={event.ends_at}
      me={{ cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null }}
      hostName="The host"
      hostCuid={host}
    />,
  );
  session.toDoor();
  await passes();
  fireEvent.click(
    screen.queryByRole('button', { name: ROOM_WORDS.joinNotRecorded }) ?? screen.getByRole('button', { name: ROOM_WORDS.join }),
  );
  await passes(500);
}
const leaves = async () => {
  await world.session.leave();
  await passes(1000);
  cleanup();
};
const asHost = async (more: Parameters<typeof goIn>[0] = {}) => {
  world.api.room = { ...world.api.room, can_run: true };
  await goIn({ host: 'u1', ...more });
};

describe('what everybody reads while nothing is recorded', () => {
  const plan = { state: null, is_planned: true, is_skipped: false, began: false, began_before: false, can_start: true };
  it.each<[string, Partial<RoomRecording> | undefined, boolean, NoMark | null]>([
    ['a planned replay', plan, false, 'yet'],
    ['no plan', { ...plan, is_planned: false }, false, null],
    ['no plan, after a recording', { ...plan, is_planned: false, began: true }, false, 'now'],
    ['after a recording that our server knows', { ...plan, began: true }, false, 'now'],
    ['after a recording that this page saw', plan, true, 'now'],
    ['after a recording of an earlier session', { ...plan, began_before: true }, false, 'now'],
    ['a recording begins, and its mark is not here yet', { ...plan, state: 'starting' }, false, null],
    ['one runs, and its mark is not here yet', { ...plan, state: 'running', began: true }, true, null],
    ['one stops: the mark went, so nothing is stored any more', { ...plan, state: 'stopping', began: true }, true, 'now'],
    ['our server does not know yet that it stopped', { ...plan, id: 'r0', state: 'running', began: true }, true, 'now'],
    ['"Not this time"', { ...plan, is_skipped: true }, false, 'not'],
    ['nobody can record', { ...plan, can_start: false }, false, 'not'],
    ['no recorder on this instance', undefined, false, null],
  ])('%s', (_case, recording, hasRun, mark) => {
    expect(noMarkOf({ mark: null, hasRun, over: 'r0' }, { recording } as EventRoom)).toBe(mark);
    expect(noMarkOf({ mark: { id: 'r1', state: 'running' }, hasRun, over: 'r0' }, { recording } as EventRoom)).toBeNull();
  });

  it.each<[string, Partial<RoomRecording> | undefined, Partial<Parameters<typeof isMissing>[0]>, boolean]>([
    ['a planned replay', plan, {}, true],
    ['nobody can record', { ...plan, can_start: false }, {}, true],
    ['after a recording of an earlier session', { ...plan, began_before: true }, {}, true],
    ['no plan', { ...plan, is_planned: false }, {}, false],
    ['"Not this time"', { ...plan, is_skipped: true }, {}, false],
    ['after a recording of this session', { ...plan, began: true }, {}, false],
    ['a recording that this page saw, and our server did not tell yet', plan, { hasRun: true }, false],
    ['one runs', plan, { mark: { id: 'r1', state: 'running' } }, false],
    ['one begins, and its mark is not here yet', { ...plan, id: 'r1', state: 'starting' }, {}, false],
    ['no recorder on this instance', undefined, {}, false],
  ])('the people who can record are reminded of it: %s', (_case, recording, seen, isIt) => {
    expect(isMissing({ mark: null, hasRun: false, over: null, ...seen }, { recording } as EventRoom)).toBe(isIt);
  });

  it('a member reads one mark at a time, and a screen reader hears each change once', async () => {
    listens();
    await goIn();
    expect(marks()).toEqual([noMark.yet]);
    expect(screen.getByRole('button', { name: `${noMark.yet}. ${openOwnRecording}` })).toBeVisible();
    expect(records()).toHaveLength(0);
    // The place of the words is on the page before them
    expect(heard).toEqual([]);
    await passes(1000);
    world.api.recordingIs('starting');
    await passes(500);
    expect(marks()).toEqual([expect.stringContaining('The recording begins')]);
    world.api.recordingIs('running');
    await passes(500);
    expect(marks()).toEqual([ROOM_WORDS.recordedNotYou]);
    world.api.recordingIs(null);
    await passes(20_000);
    expect(marks()).toEqual([noMark.now]);
    expect(heard).toEqual([noMarkAloud.yet, ROOM_WORDS.begins, ROOM_WORDS.recordedNow, ROOM_WORDS.recordingStopped]);
  });

  it('a page that lost its connection says nothing about it until it is back: a recording can begin meanwhile', async () => {
    await goIn();
    expect(marks()).toEqual([noMark.yet]);
    world.api.isOffline = true;
    world.api.connection.end('lost');
    await passes(500);
    expect(world.session.getState().isAway).toBe(true);
    expect(marks()).toEqual([]);
    listens();
    world.api.recordingIs('starting');
    world.api.recordingIs('running');
    await passes(20_000);
    expect(marks()).toEqual([]);
    world.api.isOffline = false;
    await passes(30_000);
    expect(world.session.getState().isAway).toBe(false);
    expect(marks()).toEqual([ROOM_WORDS.recordedNotYou]);
    expect(heard).not.toContain(noMarkAloud.yet);
  });

  it('what a screen reader heard is not said again after a lost connection', async () => {
    await goIn();
    await passes(2000);
    const place = screen.getByText(noMarkAloud.yet);
    const changes = vi.fn();
    new MutationObserver(changes).observe(place, { childList: true, characterData: true, subtree: true });
    world.api.connection.end('lost');
    await passes(30_000);
    expect([world.session.getState().isAway, marks()]).toEqual([false, [noMark.yet]]);
    expect(place).toHaveTextContent(noMarkAloud.yet);
    expect(changes).not.toHaveBeenCalled();
  });

  it('a recording that stopped is over at once, also before our server says it', async () => {
    await goIn();
    world.api.recordingIs('running');
    await passes(500);
    world.api.isOffline = true;
    world.api.media.mark(world.api.name, '');
    await passes(500);
    expect(world.session.getState().room?.recording?.state).toBe('running');
    expect(marks()).toEqual([noMark.now]);
  });

  it('a page whose mark did not arrive never says that nothing is recorded while our server says that it is', async () => {
    await goIn();
    world.api.records({ state: 'running', id: 'r1', began: true });
    await world.session.look();
    await passes(500);
    expect(marks()).toEqual([]);
  });

  it('the mark leads to the own part: a no can become a yes before anything is recorded', async () => {
    await goIn();
    await press(new RegExp(`^${noMark.yet}`));
    expect(screen.getByText(ROOM_WORDS.saidNo)).toBeVisible();
    await press(ROOM_WORDS.beIn, 1000);
    await press(ROOM_WORDS.beIn, 500);
    expect(world.api.answers).toMatchObject([{ recorded: true }]);
    expect(screen.getByText(ROOM_WORDS.saidYes)).toBeVisible();
  });

  it('the door asks nothing after "Not this time"', async () => {
    world.api.records({ is_skipped: true });
    await goIn();
    expect(vi.mocked(knowiiApiClient.communities.events.room.join).mock.lastCall?.[3]).toEqual({ device: expect.any(String) });
    expect(marks()).toEqual([noMark.not]);
  });

  it('nothing of this is there without a recorder', async () => {
    world.api.recordsNothing();
    await asHost();
    await passes(2 * MINUTE);
    expect([...marks(), ...records()]).toEqual([]);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await press(ROOM_WORDS.leave);
    expect(screen.queryByText(nothingRecorded)).toBeNull();
  });
});

describe('"Record" beside the mark', () => {
  it.each([
    ['on a phone', true],
    ['on a large screen', false],
  ])('is in view for a person who can record, one time, and gives the focus to the title: %s', async (_where, isPhone) => {
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: isPhone && query.includes('max-width'),
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
    }));
    await asHost();
    expect(marks()).toEqual([noMark.yet]);
    expect(records()).toHaveLength(1);
    expect(records()[0]?.closest('[data-room-bar]')).toBeNull();
    await press(ROOM_WORDS.more, 500);
    expect(within(screen.getByRole('dialog', { name: ROOM_WORDS.settings })).queryByRole('button', { name: record })).toBeNull();
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
    await passes(1000);

    records()[0]?.focus();
    await press(record, 500);
    await press(record, 1500);
    expect(world.api.room.recording?.state).toBe('starting');
    expect(records()).toHaveLength(0);
    expect(document.getElementById('room-title')).toHaveFocus();
    world.api.recordingIs('running');
    await passes(500);
    world.api.recordingIs(null);
    await passes(500);
    expect(marks()).toEqual([noMark.now]);
    expect(records()).toHaveLength(1);
  });

  it('gives the focus to the title when somebody else records', async () => {
    await asHost();
    records()[0]?.focus();
    world.api.recordingIs('starting');
    await passes(500);
    expect(document.getElementById('room-title')).toHaveFocus();
  });

  it('stays in the bar when no replay is planned', async () => {
    world.api.records({ is_planned: false });
    await asHost();
    expect(marks()).toEqual([]);
    expect(records()[0]?.closest('[data-room-bar]')).not.toBeNull();
  });

  it('is not there when nobody can record: the team reads why, and the others never read "yet"', async () => {
    const why = 'The server has too little space to record now.';
    world.api.records({ can_start: false, cannot_start: { message: why }, began: true });
    await asHost();
    expect([marks(), screen.queryAllByText(why).length, screen.queryAllByRole('button', { name: notThisTime }).length]).toEqual([
      [noMark.now],
      1,
      0,
    ]);
    await leaves();
    world.api.records({ began: false });
    await asHost();
    expect(marks()).toEqual([noMark.not]);
    expect(screen.getByText(why)).toBeVisible();
    // The one in the bar says the same after a press
    expect(records().map((one) => one.closest('[data-room-bar]') !== null)).toEqual([true]);
    await passes(2 * MINUTE);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await press(notThisTime, 500);
    expect(screen.queryByText(why)).toBeNull();
  });
});

describe('the reminder', () => {
  it('comes one minute after two people are there, stays, and "Not this time" ends it for everybody', async () => {
    await asHost({ others: [] });
    await passes(2 * MINUTE);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await world.api.comesIn('u3');
    await passes(MINUTE - 2000);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await passes(3000);
    expect(screen.getByText(nothingYet).closest('[role=status]')).not.toBeNull();
    await passes(10 * MINUTE);
    expect(screen.getByText(nothingYet)).toBeVisible();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);

    screen.getByRole('button', { name: notThisTime }).focus();
    await press(notThisTime, 500);
    expect(world.api.room.recording?.is_skipped).toBe(true);
    expect(screen.queryByText(nothingYet)).toBeNull();
    expect(document.getElementById('room-title')).toHaveFocus();
    expect(marks()).toEqual([noMark.not]);
    // A person can change their mind
    expect(records()).toHaveLength(1);
  });

  it('is not there while the page is "Connecting again", and is there again after it', async () => {
    await asHost();
    await passes(MINUTE + 1000);
    expect(screen.getByText(nothingYet)).toBeVisible();
    world.api.isOffline = true;
    world.api.connection.end('lost');
    await passes(5000);
    expect(screen.queryByText(nothingYet)).toBeNull();
    // What is lost when they leave now is true all the same
    await press(ROOM_WORDS.leave);
    expect(screen.getByText(nothingRecorded)).toBeVisible();
    await press(ROOM_WORDS.stay, 1000);
    world.api.isOffline = false;
    await passes(30_000);
    expect(screen.getByText(nothingYet)).toBeVisible();
  });

  it('a member reads "Not recorded" soon after the team said "Not this time"', async () => {
    await goIn();
    world.api.skips();
    await passes(500);
    expect(marks()).toEqual([noMark.not]);
  });

  it('is for the host, and for another one of the team only without the host', async () => {
    world.api.room = { ...world.api.room, can_run: true };
    await goIn({ host: 'u2', others: ['u2', 'u3'] });
    await passes(2 * MINUTE);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await world.api.others.get('u2')?.close();
    await passes(500);
    expect(screen.getByText(nothingYet)).toBeVisible();
  });

  it('comes in a later session too, and says what it is about: a test before the start is no recording of this one', async () => {
    world.api.records({ began_before: true });
    await asHost();
    expect(marks()).toEqual([noMark.now]);
    await passes(MINUTE + 1000);
    expect(screen.getByText(nothingOfThisYet)).toBeVisible();
    await press(ROOM_WORDS.leave);
    expect(screen.getByText(nothingOfThisRecorded)).toBeVisible();
    expect(screen.queryByText(nothingRecorded)).toBeNull();
    await press(ROOM_WORDS.stay, 1000);
    await press(notThisTime, 500);
    expect(screen.queryByText(nothingOfThisYet)).toBeNull();
    await press(ROOM_WORDS.leave);
    expect(screen.queryByText(nothingOfThisRecorded)).toBeNull();
  });

  it('waits for the end of another question, is there again for a person who comes back, and goes with the recording', async () => {
    await asHost();
    await press(ROOM_WORDS.leave);
    await passes(2 * MINUTE);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await press(ROOM_WORDS.stay, 1000);
    expect(screen.getByText(nothingYet)).toBeVisible();
    await leaves();
    await asHost({ others: [] });
    expect(screen.getByText(nothingYet)).toBeVisible();
    world.api.recordingIs('starting');
    await passes(500);
    world.api.recordingIs('running');
    world.api.recordingIs(null);
    await passes(2 * MINUTE);
    expect(screen.queryByText(nothingYet)).toBeNull();

    // Another session has its own minute
    world.api.records({ began: false });
    await leaves();
    world.api.room = { ...world.api.room, session: 'cksecond' };
    await asHost({ others: [] });
    expect(screen.queryByText(nothingYet)).toBeNull();
    await passes(MINUTE + 1000);
    expect(screen.getByText(nothingYet)).toBeVisible();
  });

  it('a recording that did not begin asks the same once: "Go on without it" is "Not this time"', async () => {
    await asHost();
    await passes(MINUTE + 1000);
    expect(screen.getByText(nothingYet)).toBeVisible();
    world.api.records({ last_ended_because: 'not_started' });
    await world.session.look();
    await passes(500);
    expect(screen.queryByText(nothingYet)).toBeNull();
    world.api.next.skipRecording = [refused(500, 'We could not say it.')];
    await press(ROOM_WORDS.goOnWithout, 500);
    expect(screen.getByText('We could not say it.')).toBeVisible();
  });

  it('"Go on without it" is only for this person when something of the session is recorded', async () => {
    world.api.records({ began: true, last_ended_because: 'not_started' });
    await asHost();
    await press(ROOM_WORDS.goOnWithout, 500);
    expect(knowiiApiClient.communities.events.room.skipRecording).not.toHaveBeenCalled();
    expect(marks()).toEqual([noMark.now]);
  });

  it('is not there when nobody else is there any more, and is there again with the next one', async () => {
    await asHost();
    await passes(MINUTE + 1000);
    await world.api.others.get('u2')?.close();
    await passes(500);
    expect([screen.queryAllByText(nothingYet).length, screen.queryAllByText(ROOM_WORDS.aloneAgain).length]).toEqual([0, 1]);
    await world.api.comesIn('u3');
    await passes(500);
    expect(screen.getByText(nothingYet)).toBeVisible();
  });

  it('can go while its question is open: the focus is on the title after the question', async () => {
    await asHost();
    await passes(MINUTE + 1000);
    const ofReminder = within(screen.getByText(nothingYet).closest<HTMLElement>('[role=status]') ?? document.body);
    const opener = ofReminder.getByRole('button', { name: record });
    opener.focus();
    fireEvent.click(opener);
    await passes(500);
    within(screen.getByRole('dialog', { name: ROOM_WORDS.recordTitle }))
      .getByRole('button', { name: ROOM_WORDS.cancel })
      .focus();
    world.api.skips();
    await passes(500);
    expect(screen.queryByText(nothingYet)).toBeNull();
    await press(ROOM_WORDS.cancel, 1000);
    expect(screen.queryByRole('dialog', { name: ROOM_WORDS.recordTitle })).toBeNull();
    expect(document.getElementById('room-title')).toHaveFocus();
  });

  it('a second press before the answer asks nothing more', async () => {
    await asHost();
    await passes(MINUTE + 1000);
    await Promise.all([world.session.recording.skip(), world.session.recording.skip()]);
    expect(knowiiApiClient.communities.events.room.skipRecording).toHaveBeenCalledTimes(1);
  });

  it('comes after a countdown that somebody took back', async () => {
    world.api.records({ last_ended_because: 'asked' });
    await asHost();
    await passes(MINUTE + 1000);
    expect(screen.getByText(nothingYet)).toBeVisible();
    await press(notThisTime, 500);
    expect(world.api.room.recording?.is_skipped).toBe(true);
  });

  it('says why our server did not take "Not this time"', async () => {
    await asHost();
    await passes(MINUTE + 1000);
    world.api.next.skipRecording = [refused(500, 'We could not say it.')];
    await press(notThisTime, 500);
    expect(screen.getByText('We could not say it.')).toBeVisible();
    expect(screen.getByText(nothingYet)).toBeVisible();
  });
});

describe('the ways out', () => {
  it('say first that nothing was recorded', async () => {
    await asHost();
    await press(ROOM_WORDS.leave);
    for (const way of [ROOM_WORDS.leave, ROOM_WORDS.endForAll]) {
      expect(
        within(screen.getByRole('dialog', { name: ROOM_WORDS.leaveTitle })).getByRole('button', { name: way }),
      ).toHaveAccessibleDescription(new RegExp(`^${nothingRecorded.slice(0, 40)}`));
    }
  });

  it('say nothing about it to a member, whom "Back" of the browser asks', async () => {
    await goIn();
    window.history.back();
    await passes(1000);
    expect(screen.getByRole('dialog', { name: ROOM_WORDS.leaveTitle })).toBeVisible();
    expect(screen.queryByText(nothingRecorded)).toBeNull();
  });

  it.each<[string, Partial<RoomRecording>]>([
    ['something was recorded', { began: true }],
    ['the team said "Not this time"', { is_skipped: true }],
    ['no replay is planned', { is_planned: false }],
  ])('say nothing about it when %s', async (_case, recording) => {
    world.api.records(recording);
    await asHost();
    await press(ROOM_WORDS.leave);
    expect(screen.queryByText(nothingRecorded)).toBeNull();
  });
});
