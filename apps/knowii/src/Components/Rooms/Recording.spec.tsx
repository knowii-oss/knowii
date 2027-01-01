import type * as Inertia from '@inertiajs/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, within } from '@testing-library/react';
import { knowiiApiClient } from '@knowii/common';
import { falseTrack } from '@/test-utils/false-devices';
import { RECORDING_NOTICE, refused } from '@/test-utils/false-room-api';
import { CHAT_IDS, roomEvent, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import type { RoomWorld } from '@/test-utils/room-page';
import { EventRoom } from './EventRoom';
import { RoomFrame } from './RoomFrame';
import { ROOM_WORDS } from './room-words';

const page = vi.hoisted(() => ({
  props: { auth: { user: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada' } }, legalPages: ['privacy-policy'] as string[] },
}));
vi.mock('@inertiajs/react', async (load) => ({
  ...(await load<typeof Inertia>()),
  usePage: () => page,
  Head: ({ title }: { title: string }) => <title>{title}</title>,
}));

let world: RoomWorld;

beforeEach(async () => {
  world = startRoomWorld();
  world.api.openRoom();
  world.api.records();
  await world.api.comesIn('u2');
  page.props.legalPages = ['privacy-policy'];
});
afterEach(endRoomWorld);

const press = async (name: string | RegExp, ms = 0) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(ms);
};
const button = (name: string | RegExp) => screen.queryByRole('button', { name });

const phone = (isPhone: boolean) =>
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: isPhone && query.includes('max-width'),
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
  }));

async function openDoor(): Promise<void> {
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
      hostName="Ben Host"
    />,
  );
  session.toDoor();
  await passes();
}
async function goIn(name: string = ROOM_WORDS.join): Promise<void> {
  await openDoor();
  await press(name, 500);
}
async function isRecorded(): Promise<void> {
  world.api.recordingIs('starting');
  await passes(500);
  world.api.recordingIs('running');
  await passes(500);
}

describe('the door of a session that is recorded (#1939)', () => {
  it('shows the notice whole, and two buttons of the same size and look', async () => {
    world.api.records({ is_planned: true });
    await openDoor();
    const notice = screen.getByRole('region', { name: ROOM_WORDS.recording });
    for (const words of [RECORDING_NOTICE.title, RECORDING_NOTICE.what, ...RECORDING_NOTICE.texts]) {
      expect(notice).toHaveTextContent(words);
    }
    expect(within(notice).getByRole('link', { name: /^More about recordings/ })).toHaveAttribute(
      'href',
      '/privacy-policy#recordings-of-live-sessions',
    );
    const [yes, no] = [button(ROOM_WORDS.joinRecorded), button(ROOM_WORDS.joinNotRecorded)];
    expect(yes?.className).toBe(no?.className);
    // On a phone the person passes the notice on the way to them: they do not stand over it at the foot of the screen
    expect(yes?.closest('[class*="sticky"]')).toBeNull();
    expect(button(ROOM_WORDS.join)).toBeNull();
    expect(screen.getByText(RECORDING_NOTICE.no)).toBeInTheDocument();
    expect(screen.queryByText(new RegExp(ROOM_WORDS.notRecorded))).toBeNull();
    // Who says yes is written down
    expect(screen.getByText(ROOM_WORDS.chatIsKept).textContent?.trim()).toBe(ROOM_WORDS.chatIsKept);
    await press(ROOM_WORDS.joinNotRecorded, 500);
    expect(world.api.joins).toEqual([expect.objectContaining({ recorded: false })]);
  });

  it('has no link to a page that the instance does not have', async () => {
    page.props.legalPages = [];
    world.api.records({ is_planned: true });
    await openDoor();
    expect(screen.queryByRole('link', { name: /^More about recordings/ })).toBeNull();
  });

  it('says that nothing is recorded, and that the person is asked first', async () => {
    await openDoor();
    expect(screen.getByText(new RegExp(ROOM_WORDS.asksFirst))).toHaveTextContent(ROOM_WORDS.notRecorded);
    expect(button(ROOM_WORDS.join)?.closest('[class*="sticky"]')).not.toBeNull();
    expect(button(ROOM_WORDS.join)).not.toBeNull();
    expect(button(ROOM_WORDS.joinRecorded)).toBeNull();
  });

  it('is the door of before on an instance without a recorder', async () => {
    world.api.recordsNothing();
    await openDoor();
    expect(screen.getByText(/^This session is not recorded\./)).toHaveTextContent(
      /^This session is not recorded\. We keep no list of who came\. What you write in the chat/,
    );
    expect(button(ROOM_WORDS.join)).not.toBeNull();
    await press(ROOM_WORDS.join, 500);
    expect(button(ROOM_WORDS.record)).toBeNull();
    await press(ROOM_WORDS.more);
    expect(screen.queryByRole('heading', { name: ROOM_WORDS.recording })).toBeNull();
  });
});

describe('the question in the room (#1939)', () => {
  it('names who asks, and Escape is no answer', async () => {
    await goIn();
    world.api.recordingIs('starting');
    await passes(500);
    const question = screen.getByRole('dialog', { name: /wants to record this session$/ });
    expect(question).toHaveAccessibleName(ROOM_WORDS.wantsToRecord('Ben Host'));
    expect(question).toHaveTextContent(ROOM_WORDS.notInUntilYes);
    expect(question).toHaveTextContent(RECORDING_NOTICE.no);
    // The tab says that a question waits, as long as it does
    expect(document.title).toBe(ROOM_WORDS.wantsToRecord('Ben Host'));
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
    await passes(1000);
    expect(screen.queryByRole('dialog', { name: /wants to record/ })).toBeNull();
    expect(document.title).toBe('');
    expect(world.api.answers).toEqual([]);
    // It stays easy to find, and the notice comes first
    await press(ROOM_WORDS.more);
    expect(screen.getByText(ROOM_WORDS.isNotIn)).toBeInTheDocument();
    await press(ROOM_WORDS.beIn, 1000);
    expect(world.api.answers).toEqual([]);
    await press(ROOM_WORDS.beIn, 500);
    expect(world.api.answers).toMatchObject([{ recorded: true }]);
    expect(screen.getByText(ROOM_WORDS.isIn)).toBeInTheDocument();
  });

  it.each([
    ['under the title on a phone', true],
    ['beside the title on a larger screen', false],
  ])('counts down %s', async (_where, isPhone) => {
    phone(isPhone);
    await goIn();
    world.api.recordingIs('starting');
    await passes();
    const line = screen.getByText(ROOM_WORDS.beginsIn(5)).closest('button')?.parentElement;
    expect(line?.contains(document.getElementById('room-title')?.nextElementSibling ?? null)).toBe(true);
    expect(line?.classList.contains('flex-col')).toBe(isPhone);
    vi.unstubAllGlobals();
  });

  it('counts down for everybody, then shows the mark, and says each of them once', async () => {
    await goIn();
    world.api.recordingIs('starting');
    await passes();
    // Its name holds the words that a person sees. It is in no live region, so nobody hears each second
    const mark = screen.getByText(ROOM_WORDS.beginsIn(5)).closest('button');
    expect(mark).toHaveAccessibleName(`${ROOM_WORDS.beginsIn(5)}. ${ROOM_WORDS.openOwnRecording}`);
    expect(mark?.closest('[role=status], [aria-live]')).toBeNull();
    expect(screen.getByText(ROOM_WORDS.begins)).toBeInTheDocument();
    await passes(2100);
    expect(screen.getByText(ROOM_WORDS.beginsIn(3))).toBeInTheDocument();
    world.api.recordingIs('running');
    await passes(500);
    expect(screen.getByText(ROOM_WORDS.recordedNotYou)).toBeInTheDocument();
    expect(screen.getByText(ROOM_WORDS.recordedNow)).toBeInTheDocument();
    world.api.recordingIs(null);
    await passes(500);
    expect(screen.queryByText(/^Recorded/)).toBeNull();
    // One line to read for some seconds, and one to hear
    const [line, heard] = screen.getAllByText(ROOM_WORDS.recordingStopped);
    expect(line?.closest('[aria-hidden=true]')).not.toBeNull();
    expect(heard).toHaveClass('sr-only');
    await passes(9000);
    expect(screen.getAllByText(ROOM_WORDS.recordingStopped)).toEqual([heard]);
  });

  it('counts from the first second at most when the clock goes back', async () => {
    await goIn();
    world.api.recordingIs('starting');
    await passes();
    vi.setSystemTime(Date.now() - 600_000);
    await passes(400);
    expect(screen.getByText(ROOM_WORDS.beginsIn(5))).toBeInTheDocument();
  });

  it('has a mark that says whether this person is in it, and that opens the own part', async () => {
    const mark = () => screen.getByRole('button', { name: /^Recorded/ });
    const isMark = (words: string) => {
      expect(mark()).toHaveTextContent(words);
      expect(mark()).toHaveAccessibleName(`${words}. ${ROOM_WORDS.openOwnRecording}`);
      // Never by a color alone, and large enough for a finger
      expect(mark().querySelector('svg')).not.toBeNull();
      expect(mark()).toHaveClass('max-sm:h-11', 'min-w-11');
    };
    await goIn();
    await isRecorded();
    await press(ROOM_WORDS.stayOut, 500);
    isMark(ROOM_WORDS.recordedNotYou);

    fireEvent.click(mark());
    await passes(300);
    const own = screen.getByRole('region', { name: ROOM_WORDS.recording });
    expect(own).toHaveTextContent(ROOM_WORDS.isNotIn);
    await press(ROOM_WORDS.beIn, 1000);
    // From the press on, our server can have it
    let arrives = (): void => undefined;
    world.api.answersAfter = new Promise((done) => (arrives = done));
    await press(ROOM_WORDS.beIn, 500);
    isMark(ROOM_WORDS.recorded);
    arrives();
    await passes(500);
    isMark(ROOM_WORDS.recorded);

    // And until our server confirmed the no
    world.api.answersAfter = new Promise((done) => (arrives = done));
    fireEvent.click(mark());
    await passes(300);
    await press(ROOM_WORDS.stopRecordingMe, 500);
    isMark(ROOM_WORDS.recorded);
    arrives();
    await passes(500);
    isMark(ROOM_WORDS.recordedNotYou);
  });

  it('is heard by a screen reader while the question stands over the room, and with a sound', async () => {
    const pitches: number[] = [];
    const node = {
      connect: () => node,
      gain: { setValueAtTime: vi.fn(), linearRampToValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() },
    };
    vi.stubGlobal(
      'AudioContext',
      class {
        currentTime = 0;
        destination = {};
        resume = async () => undefined;
        createGain = () => node;
        createOscillator = () => ({
          connect: () => node,
          start: vi.fn(),
          stop: vi.fn(),
          frequency: {
            set value(pitch: number) {
              pitches.push(pitch);
            },
          },
        });
      },
    );
    await goIn();
    const heard = (words: string) => {
      const said = screen.getByText(words, { selector: '[role=status]' });
      // A dialog makes the room behind it inert
      expect(said.closest('[role=dialog]')).toBeNull();
      expect(said.closest('[inert], [aria-hidden=true]')).toBeNull();
    };
    world.api.recordingIs('starting');
    await passes(500);
    expect(screen.getByRole('dialog', { name: /wants to record/ })).toBeInTheDocument();
    heard(ROOM_WORDS.begins);
    world.api.recordingIs('running');
    await passes(500);
    heard(ROOM_WORDS.recordedNow);
    expect(pitches).toEqual([523, 784]);
    world.api.recordingIs(null);
    await passes(500);
    heard(ROOM_WORDS.recordingStopped);
    expect(pitches).toEqual([523, 784, 784, 523]);
  });

  it('has the way out from the press on, also when no answer came', async () => {
    await goIn();
    await isRecorded();
    world.api.answersAfter = new Promise(() => undefined);
    await press(ROOM_WORDS.beIn, 3500);
    expect(screen.getByText(ROOM_WORDS.answerIsLate)).toBeInTheDocument();
    await press(ROOM_WORDS.more, 300);
    expect(screen.queryByText(ROOM_WORDS.isNotIn)).toBeNull();
    expect(screen.getByText(ROOM_WORDS.yesOnItsWay)).toBeInTheDocument();
    await press(ROOM_WORDS.stopRecordingMe, 500);
    expect(screen.getByText(ROOM_WORDS.takingOut)).toBeInTheDocument();
    await press(ROOM_WORDS.more, 300);
    // Our server can have the yes, so nobody says that this person is out
    expect(screen.queryByText(ROOM_WORDS.isNotIn)).toBeNull();
    expect(screen.queryByText(ROOM_WORDS.recordedNotYou)).toBeNull();
    expect(screen.getByText(ROOM_WORDS.goingOut)).toBeInTheDocument();
    expect(button(ROOM_WORDS.stopRecordingMe)).toBeNull();
  });

  it('says "not in it" only after our server confirmed the no', async () => {
    world.api.records({ is_planned: true });
    await goIn(ROOM_WORDS.joinRecorded);
    await isRecorded();
    let arrives = (): void => undefined;
    world.api.answersAfter = new Promise((done) => (arrives = done));
    await press(ROOM_WORDS.more, 300);
    await press(ROOM_WORDS.stopRecordingMe, 500);
    await press(ROOM_WORDS.more, 300);
    expect(screen.queryByText(ROOM_WORDS.isIn)).toBeNull();
    expect(screen.queryByText(ROOM_WORDS.isNotIn)).toBeNull();
    expect(screen.getByText(ROOM_WORDS.goingOut)).toBeInTheDocument();
    arrives();
    await passes(500);
    expect(screen.getByText(ROOM_WORDS.isNotIn)).toBeInTheDocument();
  });

  it('has the way out before the recording, and the words for it', async () => {
    world.api.records({ is_planned: true });
    await goIn(ROOM_WORDS.joinRecorded);
    await press(ROOM_WORDS.more, 300);
    expect(screen.getByText(ROOM_WORDS.saidYes)).toBeInTheDocument();
    await press(ROOM_WORDS.takeBack, 500);
    expect(screen.getByText(ROOM_WORDS.willNotBeIn)).toBeInTheDocument();
  });

  it('gives a member no word that is for the people who run the room', async () => {
    world.api.records({ is_empty: true, last_ended_because: 'no_host' });
    await goIn();
    expect(button(ROOM_WORDS.record)).toBeNull();
    await isRecorded();
    expect(screen.queryByText(ROOM_WORDS.nobodyIsIn)).toBeNull();
    world.api.recordingIs(null);
    await passes(500);
    expect(screen.queryByText(/Nobody who can run the session was here/)).toBeNull();
    expect(button(ROOM_WORDS.recordAgain)).toBeNull();
  });

  it('takes a person out, says when that is not done yet, and "Leave" works', async () => {
    world.api.records({ is_planned: true });
    await goIn(ROOM_WORDS.joinRecorded);
    await isRecorded();
    world.api.answersAfter = new Promise(() => undefined);
    await press(ROOM_WORDS.more);
    await press(ROOM_WORDS.stopRecordingMe, 500);
    expect(screen.getByText(ROOM_WORDS.takingOut)).toBeInTheDocument();
    await passes(3000);
    const line = screen.getByText(ROOM_WORDS.notTakenOut, { exact: false });
    expect(line).toHaveTextContent(ROOM_WORDS.notTakenOutWhat);
    expect(button(ROOM_WORDS.tryAgain)).not.toBeNull();
    fireEvent.click(within(line.parentElement as HTMLElement).getByRole('button', { name: ROOM_WORDS.leave }));
    await passes(500);
    expect(world.session.getState().step).toBe('page');
  });
});

describe('a no that the recorder did not take in time', () => {
  const refuses = async () => {
    world.api.records({ is_planned: true });
    await goIn(ROOM_WORDS.joinRecorded);
    await isRecorded();
    world.api.isOffline = true;
    await press(ROOM_WORDS.more, 300);
    await press(ROOM_WORDS.stopRecordingMe, 4000);
    expect(screen.getByText(ROOM_WORDS.notTakenOut, { exact: false })).toBeInTheDocument();
  };
  const line = () => screen.queryByText(ROOM_WORDS.stoppedAndOut)?.parentElement ?? null;

  it('says that somebody who runs the event took them out, until the person closes it (#1941)', async () => {
    world.api.records({ is_planned: true });
    await goIn(ROOM_WORDS.joinRecorded);
    await isRecorded();
    world.api.counts = false;
    world.api.records({ taken_out_by_team: true });
    await world.session.look();
    await passes(500);
    const line = screen.getByText(ROOM_WORDS.takenOutWhat, { exact: false }).parentElement as HTMLElement;
    expect(line).toHaveTextContent(
      'Somebody who runs this event took you out of the recording. Nothing more of you is recorded, and we delete your voice, your camera and your screen from this recording. The page of this event says what happens with its replay.',
    );
    // It is in the part of the page that a screen reader says by itself
    expect(line.closest('[role="status"]')).not.toBeNull();
    expect(button(new RegExp(`^${ROOM_WORDS.recordedNotYou}`))).not.toBeNull();
    // "More" has the button only while there is a recording
    expect(line).toHaveTextContent(ROOM_WORDS.takenOutAgain);
    world.api.recordingIs(null);
    await passes(500);
    expect(line).not.toHaveTextContent(ROOM_WORDS.takenOutAgain);
    await press(ROOM_WORDS.close);
    expect(screen.queryByText(ROOM_WORDS.takenOutWhat, { exact: false })).toBeNull();
    expect(document.getElementById('room-title')).toHaveFocus();
  });

  it('ends with a line that says what is true now, and stays until the person closes it', async () => {
    await refuses();
    world.api.recordingIs(null);
    await passes(500);
    // Nothing goes out before our server has the answer
    expect(screen.queryByText(ROOM_WORDS.notTakenOut, { exact: false })).toBeNull();
    expect(screen.getByText(ROOM_WORDS.stoppedWithoutAnswer).parentElement).toHaveTextContent(ROOM_WORDS.recordingStopped);
    // One line for the eyes: the other one is for a screen reader
    expect(screen.getAllByText(ROOM_WORDS.recordingStopped, { exact: false })).toHaveLength(2);
    expect(button(ROOM_WORDS.tryAgain)).not.toBeNull();
    expect(line()).toBeNull();
    world.api.isOffline = false;
    await passes(30_000);
    expect(line()).toHaveTextContent(ROOM_WORDS.recordingStopped);
    expect(screen.queryByText(ROOM_WORDS.stoppedWithoutAnswer)).toBeNull();
    expect(screen.queryByText(ROOM_WORDS.notRecordedAnyMore)).toBeNull();
    await press(ROOM_WORDS.close, 100);
    expect(line()).toBeNull();
    expect(document.getElementById('room-title')).toHaveFocus();
  });

  it('says it too when the answer came first, and the next recording takes it away', async () => {
    await refuses();
    world.api.isOffline = false;
    await passes(6000);
    expect(screen.getByText(ROOM_WORDS.notRecordedAnyMore)).toBeInTheDocument();
    world.api.recordingIs(null);
    await passes(500);
    expect(screen.queryByText(ROOM_WORDS.notRecordedAnyMore)).toBeNull();
    expect(line()).not.toBeNull();
    world.api.recordingIs('running', 'r2');
    await passes(500);
    expect(line()).toBeNull();
  });
});

describe('the people who run the room (#1939)', () => {
  beforeEach(() => {
    world.api.room = { ...world.api.room, can_run: true };
    world.api.records({ cannot_start: null, is_empty: false, has_no_answer: false, last_ended_because: null });
  });

  it('read what will happen, start, and stop', async () => {
    await goIn();
    await press(ROOM_WORDS.record, 500);
    const dialog = screen.getByRole('dialog', { name: ROOM_WORDS.recordTitle });
    expect(dialog).toHaveTextContent(ROOM_WORDS.recordWhat);
    world.api.next.startRecording = [refused(422, 'The server has too little space to record now.')];
    fireEvent.click(within(dialog).getByRole('button', { name: ROOM_WORDS.record }));
    await passes(500);
    expect(within(dialog).getByRole('alert')).toHaveTextContent('too little space');
    fireEvent.click(within(dialog).getByRole('button', { name: ROOM_WORDS.record }));
    await passes(1000);
    // The person who records says it for themselves too
    expect(screen.getByRole('dialog', { name: ROOM_WORDS.youRecord })).toBeInTheDocument();
    await press(ROOM_WORDS.stayOut, 1000);
    await press(ROOM_WORDS.stopRecording, 500);
    expect(world.session.recording.getState().mark).toBeNull();
    expect(button(ROOM_WORDS.record)).not.toBeNull();
  });

  it.each([
    ['in the bar', false],
    ['in "More" on a phone', true],
  ])('read "Stopping" from the press on until the recorder stopped, %s', async (_where, isPhone) => {
    phone(isPhone);
    const looks = async () => {
      if (isPhone) {
        await press(ROOM_WORDS.more, 300);
      }
    };
    await goIn();
    await isRecorded();
    await press(ROOM_WORDS.stayOut, 500);
    let answers = (): void => undefined;
    const { room } = knowiiApiClient.communities.events;
    const stop = vi.mocked(room.stopRecording).getMockImplementation();
    const calls = vi.mocked(room.stopRecording).mockImplementation(async (...ids) => {
      await new Promise<void>((done) => (answers = done));
      return stop?.(...ids) ?? refused(500, 'No answer.');
    });
    world.api.isRecorderSilent = true;
    const isStopping = () => {
      const control = screen.getByRole('button', { name: ROOM_WORDS.stopping });
      expect(isPhone ? control.hasAttribute('disabled') : control.getAttribute('aria-disabled') === 'true').toBe(true);
      expect(button(ROOM_WORDS.stopRecording)).toBeNull();
      // The recorder can still store
      expect(screen.getByText(ROOM_WORDS.recordedNotYou)).toBeInTheDocument();
      fireEvent.click(control);
      expect(calls).toHaveBeenCalledTimes(1);
    };
    await looks();
    await press(ROOM_WORDS.stopRecording, 500);
    await looks();
    isStopping();
    answers();
    await passes(500);
    isStopping();
    expect(screen.getByText(ROOM_WORDS.recorderSilent)).toBeInTheDocument();

    // The next recording has its button, also when the answer of our server about it is late
    world.api.next.get = [refused(0, 'No connection.'), refused(0, 'No connection.')];
    world.api.recordingIs(null);
    await passes(100);
    world.api.recordingIs('running', 'r2');
    await passes(100);
    expect(button(ROOM_WORDS.stopping)).toBeNull();
    expect(button(ROOM_WORDS.stopRecording)).not.toBeNull();
  });

  it('are asked in the name of the one who records, also after a try of their own', async () => {
    await goIn();
    await press(ROOM_WORDS.record, 500);
    const dialog = screen.getByRole('dialog', { name: ROOM_WORDS.recordTitle });
    world.api.next.startRecording = [refused(503, 'The recording did not start.')];
    fireEvent.click(within(dialog).getByRole('button', { name: ROOM_WORDS.record }));
    await passes(500);
    await press(ROOM_WORDS.cancel, 500);
    world.api.recordingIs('starting');
    await passes(500);
    expect(screen.getByRole('dialog', { name: /wants to record this session$/ })).toBeInTheDocument();
  });

  it('read that somebody is in it as soon as they said yes themselves', async () => {
    world.api.records({ is_empty: true });
    await goIn();
    await isRecorded();
    expect(screen.getByText(ROOM_WORDS.nobodyIsIn)).toBeInTheDocument();
    world.api.records({ is_empty: false });
    await press(ROOM_WORDS.beIn, 500);
    expect(screen.getByText(ROOM_WORDS.isIn)).toBeInTheDocument();
    expect(screen.queryByText(ROOM_WORDS.nobodyIsIn)).toBeNull();
  });

  it('read it some seconds after the first yes of somebody else', async () => {
    world.api.records({ is_empty: true });
    await goIn();
    await isRecorded();
    world.api.records({ is_empty: false });
    await passes(13_000);
    expect(screen.queryByText(ROOM_WORDS.nobodyIsIn)).toBeNull();
  });

  it('record and stop in "More" on a phone, and read why it did not stop', async () => {
    phone(true);
    await goIn();
    expect(button(ROOM_WORDS.record)).toBeNull();
    await press(ROOM_WORDS.more, 300);
    await press(ROOM_WORDS.record, 500);
    expect(screen.getByRole('dialog', { name: ROOM_WORDS.recordTitle })).toBeInTheDocument();
    await press(ROOM_WORDS.cancel, 500);
    await isRecorded();
    await press(ROOM_WORDS.stayOut, 500);
    world.api.next.stopRecording = [refused(503, 'We could not stop the recording.')];
    await press(ROOM_WORDS.more, 300);
    await press(ROOM_WORDS.stopRecording, 500);
    expect(screen.getByText('We could not stop the recording.')).toBeInTheDocument();
  });

  it('read why they cannot', async () => {
    world.api.records({ cannot_start: { message: 'The plan of this community has no recordings.' } });
    await goIn();
    await press(ROOM_WORDS.record, 500);
    const dialog = screen.getByRole('dialog', { name: ROOM_WORDS.recordTitle });
    expect(dialog).toHaveTextContent('The plan of this community has no recordings.');
    expect(within(dialog).queryByRole('button', { name: ROOM_WORDS.record })).toBeNull();
  });

  it('read who is in it without a name or a number, a silent recorder, and why it stopped', async () => {
    world.api.records({ is_planned: true });
    await goIn(ROOM_WORDS.joinNotRecorded);
    await isRecorded();
    expect(screen.getByText(ROOM_WORDS.whoIsIn)).toBeInTheDocument();
    world.api.records({ is_empty: true });
    await world.session.look();
    await passes();
    expect(screen.getByText(ROOM_WORDS.nobodyIsIn)).toBeInTheDocument();
    world.api.records({ has_no_answer: true });
    await world.session.look();
    await passes();
    expect(screen.getByText(ROOM_WORDS.recorderSilent)).toBeInTheDocument();
    world.api.records({ last_ended_because: 'no_host', has_no_answer: false });
    world.api.recordingIs(null);
    await passes(500);
    expect(screen.getByText(/Nobody who can run the session was here/).parentElement).toHaveTextContent(ROOM_WORDS.recordingStopped);
    expect(screen.getAllByText(ROOM_WORDS.recordingStopped, { exact: false })).toHaveLength(2);
    await press(ROOM_WORDS.goOnWithout);
    expect(screen.queryByText(/Nobody who can run the session was here/)).toBeNull();
  });
});

describe('the page of the event (#1939)', () => {
  it('goes to the door with the question when the event says that it is recorded', async () => {
    world.api.records({ is_planned: true });
    await show(<EventRoom event={roomEvent()} ids={['c1', 's1', 'e1']} now={new Date()} makes={world.api.makes} />);
    await press(ROOM_WORDS.join, 500);
    expect(button(ROOM_WORDS.joinRecorded)).not.toBeNull();
  });

  it('says that a no did not arrive, when another device took the place', async () => {
    world.api.records({ is_planned: true });
    await show(<EventRoom event={roomEvent()} ids={['c1', 's1', 'e1']} now={new Date()} makes={world.api.makes} />);
    await press(ROOM_WORDS.join, 500);
    await press(ROOM_WORDS.joinRecorded, 500);
    await isRecorded();
    // A new place that ends at once is tried again
    await passes(10_000);
    world.api.answersAfter = new Promise(() => undefined);
    fireEvent.click(screen.getByRole('button', { name: new RegExp(`^${ROOM_WORDS.recorded}`) }));
    await passes(300);
    await press(ROOM_WORDS.stopRecordingMe, 500);
    world.api.connection.end('elsewhere');
    await passes(500);
    expect(screen.getByText(ROOM_WORDS.elsewhereWithoutNo)).toBeInTheDocument();
  });
});

describe('the full view of a shared screen (#1939)', () => {
  it('has the mark, and it goes with the recording', async () => {
    await goIn();
    await world.api.shares('u2');
    await passes(500);
    await press(ROOM_WORDS.enlargeScreen('Ben Host'), 500);
    const view = screen.getByRole('dialog', { name: ROOM_WORDS.screenOf('Ben Host') });
    expect(within(view).queryByText(ROOM_WORDS.recorded)).toBeNull();
    world.api.recordingIs('starting');
    await passes(500);
    expect(within(view).getByText(/^The recording begins/)).toBeInTheDocument();
    world.api.recordingIs('running');
    await passes(500);
    await press(ROOM_WORDS.beIn, 500);
    // It opens the own part over the view, which stays
    fireEvent.click(within(view).getByRole('button', { name: /^Recorded/ }));
    await passes(500);
    await press(ROOM_WORDS.stopRecordingMe, 500);
    expect(within(view).getByText(ROOM_WORDS.recordedNotYou)).toBeInTheDocument();
    world.api.recordingIs(null);
    await passes(500);
    expect(within(view).queryByText(/^Recorded/)).toBeNull();
  });
});

describe('a shared screen that can be in the recording (#1939)', () => {
  it('shows no photo of the others either', async () => {
    world.api.records({ is_planned: true });
    const { answer } = world.api;
    world.api.answer = function photos() {
      const room = answer.call(this);
      return {
        ...room,
        people: room.people?.map((one) => ({ ...one, author: { ...one.author, avatar_url: `/photo-${one.author.cuid}.png` } })) ?? null,
      };
    };
    await goIn(ROOM_WORDS.joinRecorded);
    await isRecorded();
    const photos = () => document.querySelectorAll('img[src="/photo-u2.png"]').length;
    const before = photos();
    expect(before).toBeGreaterThan(0);
    await press(ROOM_WORDS.share(false), 1000);
    expect(screen.getByText(ROOM_WORDS.picturesClosed)).toBeInTheDocument();
    expect(photos()).toBe(0);
  });

  it('shows names in place of the pictures of the others, and says why', async () => {
    world.api.records({ is_planned: true });
    world.api.media.allow(world.api.name, 'u2', ['camera']);
    await world.api.others.get('u2')?.send('camera', falseTrack('camera'));
    await goIn(ROOM_WORDS.joinRecorded);
    const pictures = () => document.querySelectorAll('ul[aria-label="Who is here"] video').length;
    expect(pictures()).toBe(1);
    await isRecorded();
    expect(pictures()).toBe(1);
    await press(ROOM_WORDS.share(false), 1000);
    expect(screen.getAllByText(ROOM_WORDS.picturesClosed)).toHaveLength(1);
    expect(pictures()).toBe(0);
    fireEvent.click(screen.getAllByRole('button', { name: ROOM_WORDS.share(true) })[0] as HTMLElement);
    await passes(8000);
    expect(screen.queryByText(ROOM_WORDS.picturesClosed)).toBeNull();
    expect(pictures()).toBe(1);
  });
});
