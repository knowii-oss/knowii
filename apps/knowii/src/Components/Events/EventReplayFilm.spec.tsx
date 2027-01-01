import { useState } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { EventReplay as EventReplayData } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider } from '@/Components/ui';
import { replayFixture } from '@/test-utils/events';
import { stubFilm } from '@/test-utils/film';
import { EVENT_WORDS } from './event-words';
import { EventReplay } from './EventReplay';
import { lastWholeDay, missingInWords, peopleInWords } from './replay-film';

/*
 * What the people who run an event read about the film of its recording (#1940), at each moment, and what they can do
 */

const showToast = vi.fn();
vi.mock('@knowii/common', async (original) => ({
  ...(await original<object>()),
  useAppData: () => ({ showToast }),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'ada' } } } }),
}));

beforeAll(() => {
  Element.prototype.scrollIntoView = vi.fn();
});

beforeEach(() => {
  // Before the day on which the recording goes. The timers stay real. `test-setup.ts` gives the clock back after each test
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-05T12:00:00Z') });
});

afterEach(() => {
  vi.restoreAllMocks();
  showToast.mockClear();
});

type Team = NonNullable<EventReplayData['team']>;

const FILM = { url: '/film?film=f1', download_url: '/film?film=f1&download=1', duration_ms: 3_720_000, size_bytes: 432_013_312 };

/** The film of a recording that is deleted in the first hour of 24 January in Brussels, so the 23rd is its last whole day */
const on = (changes: Partial<Team>): EventReplayData =>
  replayFixture({
    state: 'planned',
    planned_until: '2027-01-02T17:00:00.000000Z',
    team: {
      url: null,
      video: null,
      film: null,
      version: `v-${changes.state ?? 'nothing'}`,
      members_told: false,
      source: 'recording',
      recording_until: '2027-01-23T23:30:00.000000Z',
      ...changes,
    },
  });
const ready = (changes: Partial<Team> = {}) => on({ state: 'ready', film: FILM, recording_until: null, missing_ms: 0, ...changes });

function mount(replay: EventReplayData, after: EventReplayData = replay, notYet: string | null = null) {
  let come: (now: EventReplayData) => void = () => undefined;
  function Page() {
    const [shown, setShown] = useState(replay);
    come = setShown;
    return (
      <main>
        <h2>After the event</h2>
        <EventReplay
          ids={['c1', 's1', 'e1']}
          title="Weekly review"
          replay={shown}
          team={shown.team as Team}
          onChanged={() => setShown(after)}
          notYet={notYet}
        />
      </main>
    );
  }
  return {
    ...render(
      <AccountTimeZoneProvider value="Europe/Brussels">
        <Page />
      </AccountTimeZoneProvider>,
    ),
    come: (now: EventReplayData) => act(() => come(now)),
  };
}

const title = () => screen.getByRole('heading', { level: 3 });
const buttons = () => screen.queryAllByRole('button').map((one) => one.textContent);
const button = (name: string) => screen.getByRole('button', { name });
const SAFE = 'We try again by ourselves. The recording is safe until 23 January.';
const NO_WAIT = 'You do not have to wait here.';

describe('what the host reads about the film', () => {
  it.each<[string, Partial<Team>, string, string, string[]]>([
    [
      'the minute before',
      { state: null, source: null, is_recorded: true, recording_until: null },
      'Waiting',
      `We look at the recording of this session now. Its replay comes next if there is something in it. ${NO_WAIT}`,
      [],
    ],
    ['it waits', { state: 'waiting' }, 'Waiting', `We make the replay when the live rooms are quiet. ${NO_WAIT}`, ['Remove']],
    [
      'it is made once more',
      { state: 'waiting', reason: 'incomplete' },
      'Waiting',
      `Something was missing in the film, so we make it once more. ${NO_WAIT}`,
      ['Remove'],
    ],
    ['a try failed', { state: 'waiting', reason: 'broken' }, 'Waiting', `The replay could not be made yet. ${SAFE}`, ['Remove']],
    [
      'too little space',
      { state: 'waiting', reason: 'no_space' },
      'Waiting',
      `There is too little space for the replay at the moment. ${SAFE}`,
      ['Remove'],
    ],
    [
      'no answer',
      { state: 'waiting', reason: 'no_answer' },
      'Waiting',
      `The server cannot make the replay at the moment. ${SAFE}`,
      ['Remove'],
    ],
    ['it begins', { state: 'making', progress: 0 }, 'Being made', `The replay is being made. ${NO_WAIT}`, ['Remove']],
    ['it goes on', { state: 'making', progress: 40 }, 'Being made', `The replay is being made: 40 %. ${NO_WAIT}`, ['Remove']],
    [
      'nobody makes it any more',
      { state: 'making', progress: 40, reason: 'no_answer' },
      'Being made',
      `The server cannot make the replay at the moment. ${SAFE}`,
      ['Remove'],
    ],
    ['it is made', { state: 'making', progress: 100 }, 'Being made', 'The replay is made. We store it now.', ['Remove']],
    [
      'it is made, without space',
      { state: 'making', progress: 100, reason: 'no_space' },
      'Being made',
      `The replay is made, but there is too little space to store it at the moment. ${SAFE}`,
      ['Remove'],
    ],
    [
      'it is made, without its place',
      { state: 'making', progress: 100, reason: 'no_place' },
      'Being made',
      `The replay is made, but we cannot store it at the moment. ${SAFE}`,
      ['Remove'],
    ],
    [
      'no try is left',
      { state: 'failed', reason: 'broken', can_try_again: true },
      'Not made',
      'The replay could not be made. The recording is safe until 23 January, so you can try again.',
      ['Try again', 'Remove'],
    ],
    [
      'no film maker',
      { state: 'failed', reason: 'broken' },
      'Not made',
      'The replay could not be made. The recording is safe until 23 January.',
      ['Remove'],
    ],
    [
      'nobody is in it',
      { state: 'failed', reason: 'empty' },
      'Not made',
      'There is no replay: the recording has no picture and no sound that we can use. Only the people who say yes are recorded.',
      ['Remove'],
    ],
    [
      'its time is over',
      { state: 'failed', reason: 'expired', recording_until: null },
      'Not made',
      'There is no replay: a recording stays for a limited time, and this time is over.',
      ['Remove'],
    ],
  ])('%s', async (_case, team, badge, words, acts) => {
    const { container } = mount(on(team));

    expect(title()).toHaveAccessibleName(`Replay: ${badge}`);
    expect(screen.getByText(words)).toBeInTheDocument();
    expect(buttons()).toEqual(acts);
    // What the members read is another sentence, and it says nothing of the film
    const members = screen.getByText(/^Members read: “The host plans a replay\. It shows here when the host adds it\.” From 2 January on/);
    expect(members.textContent.includes('remove this first')).toBe(team.state === 'failed');
    expect(screen.queryByRole('textbox')).toBeNull();
    const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });

  it('says no day that nobody knows', () => {
    mount(on({ state: 'waiting', reason: 'broken', recording_until: null }));
    expect(screen.getByText('The replay could not be made yet. We try again by ourselves.')).toBeInTheDocument();
  });

  it.each([
    // The first and the last minute of a day in Brussels
    ['2027-01-23T23:00:00Z', 'Europe/Brussels', '23 January'],
    ['2027-01-23T22:59:00Z', 'Europe/Brussels', '22 January'],
    ['2027-01-23T23:00:00Z', 'America/New_York', '22 January'],
    ['2027-01-23T23:00:00Z', null, null],
    // 28 March 2027 has 23 hours, 31 October 2027 has 25
    ['2027-03-28T22:30:00Z', 'Europe/Brussels', '28 March'],
    ['2027-03-28T21:30:00Z', 'Europe/Brussels', '27 March'],
    ['2027-10-31T22:30:00Z', 'Europe/Brussels', '30 October'],
    ['2027-10-31T23:30:00Z', 'Europe/Brussels', '31 October'],
    ['2027-03-01T10:00:00Z', 'Europe/Brussels', '28 February'],
  ])('names the last day that is over before the recording goes: %s in %s', (until, zone, day) => {
    expect(lastWholeDay(new Date(until), zone)).toBe(
      day ?? lastWholeDay(new Date(until), Intl.DateTimeFormat().resolvedOptions().timeZone),
    );
  });

  it('promises no day any more on the day when the recording goes', () => {
    const until = new Date('2027-01-24T13:00:00Z');
    expect(lastWholeDay(until, 'Europe/Brussels', new Date('2027-01-23T22:59:00Z'))).toBe('23 January');
    expect(lastWholeDay(until, 'Europe/Brussels', new Date('2027-01-23T23:00:00Z'))).toBeNull();
    mount(on({ state: 'failed', reason: 'broken', can_try_again: true, recording_until: new Date('2027-01-05T18:00:00Z') }));
    expect(screen.getByText('The replay could not be made.')).toBeInTheDocument();
    expect(buttons()).toEqual(['Try again', 'Remove']);
  });

  it.each([true, false])('says beside a link that the session was recorded: %s', (isRecorded) => {
    mount(on({ state: 'ready', source: 'link', url: 'https://films.example.com/1', recording_until: null, is_recorded: isRecorded }));
    expect(screen.queryAllByText(/This session was recorded too\. Remove the link to use the recording in its place\.$/)).toHaveLength(
      isRecorded ? 1 : 0,
    );
  });

  it('says once that the film is there, or that there is none, and nothing of each step before', () => {
    stubFilm(3720);
    const { come } = mount(on({ state: 'waiting' }));
    for (const [now, said] of [
      [on({ state: 'making', progress: 40 }), ''],
      [on({ state: 'failed', reason: 'empty' }), /^There is no replay: the recording has no picture/],
      [on({ state: 'waiting' }), ''],
      [ready(), /^The replay is ready to check\./],
    ] as const) {
      come(now);
      expect(screen.getByRole('status')).toHaveTextContent(said === '' ? /^$/ : said);
    }
  });
});

it('says once that nothing is in the recording, also without a row of a replay', () => {
  const nothing = { state: null, source: null, recording_until: null } as const;
  const { come } = mount(on({ ...nothing, is_recorded: true }));
  expect(screen.getByRole('status')).toHaveTextContent(/^$/);
  come(on({ ...nothing, reason: 'empty' }));
  expect(screen.getByRole('status')).toHaveTextContent(/^There is no replay: the recording has no picture/);
  // The block says it too, and a link can take the place
  expect(title()).toHaveAccessibleName('Replay: No replay yet');
  expect(screen.getByText(/Only the people who say yes are recorded\. Members read: /)).toBeInTheDocument();
  expect(buttons()).toEqual(['Publish the replay', 'There will be no replay']);
});

describe('who is in the film', () => {
  const people = (...names: (string | null)[]) =>
    names.map((name, at) => ({ cuid: name === null ? null : `p${at}`, name, username: name, is_out: false }));

  it.each<[string, Team['people'], string | null]>([
    ['a list of events, or a link', null, null],
    ['a film from before the names', [], null],
    ['one person', people('Ada Lovelace'), 'In this replay: Ada Lovelace.'],
    ['two', people('Ada', 'Bob'), 'In this replay: Ada and Bob.'],
    ['a person whose account is gone', people('Ada', 'Bob', null), 'In this replay: Ada, Bob, and a deleted member.'],
    ['only people whose accounts are gone', people(null, null), 'In this replay: 2 deleted members.'],
    ['six', people('A', 'B', 'C', 'D', 'E', 'F'), 'In this replay: A, B, C, D, E, and F.'],
    ['more than six stay one line', people('A', 'B', 'C', 'D', 'E', 'F', null), 'In this replay: A, B, C, D, E, and 2 more.'],
    ['a name that reads from the right', people('Ada', '\u05d3\u05e0\u05d4'), 'In this replay: Ada and \u2068\u05d3\u05e0\u05d4\u2069.'],
  ])('%s', (_case, given, words) => {
    expect(peopleInWords(given)).toBe(words);
  });

  it.each(['planned', 'published'] as const)('is one line beside the film, and a list with every name, however long: %s', (state) => {
    stubFilm(3720);
    const names = [...Array.from({ length: 60 }, (_, at) => `Person ${at + 1}`), 'W'.repeat(255)];
    mount({ ...ready({ people: people(...names) }), state });

    const line = screen.getByText('In this replay: Person 1, Person 2, Person 3, Person 4, Person 5, and 56 more.');
    expect(line).toHaveClass('wrap-anywhere');
    expect(
      within(screen.getByText('All 61 people, and how to take somebody out').closest('details') as HTMLElement).getAllByRole('listitem', {
        hidden: true,
      }),
    ).toHaveLength(61);
    // The host reads it before the button that publishes
    const button = screen.getByRole('button', { name: state === 'planned' ? 'Publish the replay' : 'Take back' });
    expect(line.compareDocumentPosition(button) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('says nothing while no film is there', () => {
    mount(on({ state: 'making', progress: 40 }));
    expect(screen.queryByText(/In this replay/)).toBeNull();
  });
});

describe('"Take out", for a person who asked for it (#1941)', () => {
  const ADA = { cuid: 'ada', name: 'Ada', username: 'ada', is_out: false };
  const BOB = { cuid: 'bob', name: 'Bob', username: 'bob', is_out: false };
  const GONE = { cuid: null, name: null, username: null, is_out: false };
  const { replay } = knowiiApiClient.communities.events;
  const open = async (name: string) => {
    await userEvent.click(screen.getByText('Take somebody out'));
    await userEvent.click(button(`Take out: ${name}`));
    return screen.findByRole('dialog', { name: `Take ${name} out of this replay?` });
  };
  const OUT = EVENT_WORDS.replayOut;

  it.each<[string, EventReplayData['state'], Partial<Team>, string]>([
    ['published', 'published', { can_be_made_again: true, people: [ADA, BOB] }, OUT.comesBack('Bob', false)],
    [
      'a session of it was never watched: nobody promises that it is published by itself',
      'published',
      { can_be_made_again: true, has_unwatched_session: true, people: [ADA, BOB] },
      'The replay goes offline now, for everybody. We make it again without the voice, the camera and the screen of Bob. Everybody else stays in it. This time, it can have a session that nobody has watched yet. Then you publish it when it is ready. If not, it is published again by itself.',
    ],
    ['not published', 'planned', { can_be_made_again: true, people: [ADA, BOB] }, `${OUT.comes('Bob')} ${OUT.afterPublish}`],
    ['the only person who is left', 'published', { can_be_made_again: true, people: [BOB] }, OUT.isLast],
    ['it cannot be made again', 'published', { can_be_made_again: false, people: [ADA, BOB] }, OUT.staysOffline('Bob', null, true, false)],
    [
      'the same one, and everybody else is out already',
      'published',
      { can_be_made_again: false, people: [{ ...ADA, is_out: true }, BOB] },
      OUT.staysOffline('Bob', null, true, true),
    ],
    [
      'the same one, and a person who deleted their account stays in it',
      'published',
      { can_be_made_again: false, people: [BOB, GONE] },
      OUT.staysOffline('Bob', null, true, false),
    ],
    [
      'the same one before it is published',
      'planned',
      { can_be_made_again: false, people: [ADA, BOB] },
      OUT.staysOffline('Bob', null, false, false),
    ],
    [
      'nobody knows whether it can: nothing is promised',
      'published',
      { can_be_made_again: null, people: [ADA, BOB] },
      OUT.staysOffline('Bob', null, true, false),
    ],
    [
      'it has a last day already',
      'planned',
      {
        can_be_made_again: false,
        people: [ADA, BOB],
        taken_out_at: new Date('2026-12-31T10:00:00Z'),
        goes_at: new Date('2027-01-07T10:00:00Z'),
      },
      OUT.staysOffline('Bob', '7 January, 11:00', false, false),
    ],
  ])('asks to be sure, and says what happens to the replay: %s', async (_case, state, changes, follows) => {
    stubFilm(3720);
    mount({ ...ready(changes), state });
    expect(await open('Bob')).toHaveAccessibleDescription(OUT.asked('Bob') + follows + OUT.reads('Bob'));
  });

  it('has no button for the reader themselves, for an account that is gone, and for who is out already', async () => {
    stubFilm(3720);
    mount(ready({ people: [ADA, BOB, { cuid: 'cleo', name: 'Cleo', username: 'cleo', is_out: true }, GONE] }));
    await userEvent.click(screen.getByText('Take somebody out'));
    expect(screen.getAllByRole('listitem').map((one) => one.textContent)).toEqual([
      'AdaThis is you. \u201cTake me out\u201d is under this block.',
      'BobTake out: Bob',
      'CleoTaken out',
    ]);
  });

  it('shows the state of now after it, gives the title the focus, and keeps a refusal in the question', async () => {
    stubFilm(3720);
    const again = { ...on({ state: 'waiting', is_made_again: true, version: 'v2' }), state: 'again' } as EventReplayData;
    const takeOut = vi
      .spyOn(replay, 'takeOut')
      .mockResolvedValueOnce({ ok: false, status: 503, message: 'The rooms do not answer.', errors: {} });
    takeOut.mockResolvedValueOnce({ ok: true, message: '', data: again });
    mount({ ...ready({ can_be_made_again: true, people: [ADA, BOB] }), state: 'published' }, again);
    const dialog = await open('Bob');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Take out' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The rooms do not answer.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Take out' }));
    await waitFor(() => expect(title()).toHaveFocus());
    expect(takeOut).toHaveBeenLastCalledWith('c1', 's1', 'e1', 'bob');
    expect(showToast).toHaveBeenCalledExactlyOnceWith({ severity: 'success', summary: 'Bob is out of the replay.' });
    expect(title()).toHaveAccessibleName('Replay: Being made again');
    // The own act is no news from another place
    expect(screen.getByRole('status')).toHaveTextContent(/^$/);
  });

  const MADE_AGAIN = 'Somebody was taken out of this replay, so we make it again without them. Everybody else stays in it.';

  it('says that it is made again and comes back by itself, and the host can stop that', async () => {
    const save = vi.spyOn(replay, 'save');
    const later = on({ state: 'waiting', is_made_again: true, version: 'v2' });
    save.mockResolvedValue({ ok: true, message: '', data: later });
    mount({ ...on({ state: 'making', progress: 40, is_made_again: true, version: 'v1' }), state: 'again' }, later);
    expect(screen.getByText(/^Somebody was taken out/)).toHaveTextContent(
      `${MADE_AGAIN} The replay is being made: 40 %. ${NO_WAIT} When it is ready, it is published again by itself. ${OUT.deleteCopies}`,
    );
    expect(screen.getByText(/^Members read: /)).toHaveTextContent(
      '\u201cWe are making this replay again. You can watch it here when it is published.\u201d',
    );
    expect(buttons()).toEqual(['Do not publish it by itself', 'Remove']);
    await userEvent.click(button('Do not publish it by itself'));
    expect(save).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { published: false, expected_version: 'v1' });
    await waitFor(() => expect(buttons()).toEqual(['Remove']));
    expect(screen.queryByText(/published again by itself/)).toBeNull();
    expect(screen.getByText(/^Somebody was taken out/)).toHaveTextContent(MADE_AGAIN);
  });

  it('says that a person publishes it when it can have a session that nobody has watched', () => {
    mount({ ...on({ state: 'waiting', is_made_again: true, has_unwatched_session: true }), state: 'again' });
    expect(screen.getByText(/^Somebody was taken out/)).toHaveTextContent(new RegExp(`${OUT.unwatched} ${OUT.deleteCopies}$`));
    expect(screen.queryByText(OUT.byItself, { exact: false })).toBeNull();
    // Whoever wants to be sure can still say it
    expect(buttons()).toEqual(['Do not publish it by itself', 'Remove']);
  });

  it.each<[Partial<Team>, string, string[]]>([
    [
      { reason: null, can_try_again: true },
      'Somebody was taken out of this replay, and it could not be made again. The recording is safe until 23 January, so you can try again.',
      ['Try again', 'Remove'],
    ],
    [
      { reason: 'empty' },
      'There is no replay any more: somebody was taken out of it, and nothing that we can use is left in the recording.',
      ['Remove'],
    ],
    [
      { reason: 'expired' },
      'There is no replay any more: somebody was taken out of it, and its recording was deleted before we could make it again.',
      ['Remove'],
    ],
  ])('says why it did not come back: %o', (changes, words, acts) => {
    mount(on({ state: 'failed', is_made_again: true, ...changes }));
    expect(screen.getByText(`${words} ${OUT.deleteCopies}`)).toBeInTheDocument();
    expect(buttons()).toEqual(acts);
  });

  it('speaks of no copy before anybody could download a film', () => {
    mount(on({ state: 'making', progress: 40 }));
    expect(screen.queryByText(OUT.deleteCopies, { exact: false })).toBeNull();
  });

  it('asks to watch a replay once that was made again, and to delete the old copy', () => {
    stubFilm(3720);
    mount({ ...ready({ made_again_at: new Date('2026-12-31T10:00:00Z') }), state: 'published' });
    expect(
      screen.getByText(
        /made again on 31 December 2026, without somebody who was taken out\. Watch it once\. If you downloaded it before, delete that copy\.$/,
      ),
    ).toBeInTheDocument();
  });

  it('has no "Publish" for a film that shows somebody who is out, and says how to keep the talk', async () => {
    stubFilm(3720);
    const { container } = mount(
      ready({
        taken_out_at: new Date('2026-12-31T10:00:00Z'),
        goes_at: new Date('2027-01-07T10:00:00Z'),
        people: [ADA, { ...BOB, is_out: true }, { ...BOB, cuid: 'cleo', name: 'Cleo', username: 'cleo' }],
      }),
      undefined,
      'Not yet.',
    );
    expect(title()).toHaveAccessibleName('Replay: Cannot be published');
    expect(
      screen.getByText(
        /^Bob was taken out of this replay, and we cannot make it again without them\. Members cannot watch it\. You can keep the talk: download the film, cut them out with another tool, and add your new film as a link\. Then delete the copy that shows them\. If you do nothing, we delete this film on 7 January, 11:00, or earlier when another person in it deletes their account\. You can add a link only when the event is published and over\./,
      ),
    ).toBeInTheDocument();
    // A long name breaks, and the page does not get wider
    expect(screen.getByText(/^Bob was taken out/)).toHaveClass('wrap-anywhere');
    expect(screen.queryByText(/ready to check|Not yet\.|When you publish it/)).toBeNull();
    // The event is cancelled: no link now either
    expect(screen.queryByRole('button', { name: /^Publish the replay$|as a link$/ })).toBeNull();
    expect(screen.getByRole('link', { name: 'Download the film' })).toBeInTheDocument();
    expect(button('Delete the replay')).toBeInTheDocument();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await userEvent.click(screen.getByText('Take somebody out'));
    await userEvent.click(button('Take out: Cleo'));
    expect(await screen.findByRole('dialog')).toHaveAccessibleDescription(/You can add a link only when the event is published and over\./);
  });

  it.each<[string, EventReplayData, string, RegExp]>([
    [
      'before its last day',
      ready({ taken_out_at: new Date('2026-12-31T10:00:00Z'), goes_at: new Date('2027-01-07T10:00:00Z') }),
      'Add your new film as a link',
      /^This film is deleted when you publish the link\. When you publish it, members see it at once\./,
    ],
    [
      'after it',
      on({ state: 'failed', reason: 'taken_out', recording_until: null }),
      'Add a link',
      /^When you publish it, members see it at once\./,
    ],
  ])('takes a link in the place of the film %s, and publishes it', async (_case, now, name, hint) => {
    const save = vi.spyOn(replay, 'save').mockResolvedValue({ ok: true, message: '', data: now });
    mount(now);
    expect(screen.queryByText(/remove this first/)).toBeNull();
    await userEvent.click(button(name));
    expect(screen.getByRole('textbox')).toHaveFocus();
    expect(screen.getByText(hint)).toBeInTheDocument();
    await userEvent.type(screen.getByRole('textbox'), 'https://example.com/cut');
    await userEvent.click(button('Publish the replay'));
    expect(save).toHaveBeenCalledWith('c1', 's1', 'e1', {
      url: 'https://example.com/cut',
      published: true,
      expected_version: now.team?.version,
    });
  });

  it('says why there is no replay any more after the last day', () => {
    mount(on({ state: 'failed', reason: 'taken_out', recording_until: null }));
    expect(title()).toHaveAccessibleName('Replay: No replay');
    expect(
      screen.getByText(/^There is no replay any more: somebody was taken out of it, and we could not make it again\./),
    ).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull();
  });

  it('tells to delete a downloaded copy only of a film where somebody can be taken out', () => {
    stubFilm(3720);
    const { come } = mount(ready());
    expect(screen.getByText(/If you download the film/)).toBeInTheDocument();
    // The people who run the event uploaded this one: nobody knows who is in it
    come(ready({ source: 'file' }));
    expect(screen.queryByText(/If you download the film/)).toBeNull();
  });

  it('says that the film goes now after its last day, and has nothing for it any more', async () => {
    stubFilm(3720);
    mount(
      ready({
        film: null,
        taken_out_at: new Date('2026-12-31T10:00:00Z'),
        goes_at: new Date('2027-01-07T10:00:00Z'),
        people: [ADA, { ...BOB, is_out: true }],
      }),
    );
    expect(title()).toHaveAccessibleName('Replay: Cannot be published');
    expect(screen.getByText(/^Bob was taken out of this replay/)).toHaveTextContent(OUT.isOver);
    expect(screen.queryByText(/we delete this film on|Take somebody out/)).toBeNull();
    expect(screen.getAllByRole('button').map(({ textContent }) => textContent)).toEqual([OUT.addLink]);
    expect(screen.queryByRole('link')).toBeNull();
    await userEvent.click(button(OUT.addLink));
    expect(screen.queryByText(/This film is deleted when/)).toBeNull();
  });

  it('has nothing to keep of a film where everybody is out', () => {
    stubFilm(3720);
    mount(
      ready({
        taken_out_at: new Date('2026-12-31T10:00:00Z'),
        goes_at: new Date('2027-01-07T10:00:00Z'),
        people: [{ ...BOB, is_out: true }],
      }),
    );
    expect(screen.getByText(/^Bob was taken out of this replay/)).toHaveTextContent(OUT.keptNobody('7 January, 11:00'));
    expect(screen.queryByText(/You can keep the talk/)).toBeNull();
  });

  it('says what came of it when the recording went away while the question was open', async () => {
    stubFilm(3720);
    const kept = ready({ taken_out_at: new Date('2026-12-31T10:00:00Z'), people: [ADA, { ...BOB, is_out: true }], version: 'v2' });
    vi.spyOn(replay, 'takeOut').mockResolvedValue({ ok: true, message: '', data: kept });
    mount({ ...ready({ can_be_made_again: true, people: [ADA, BOB] }), state: 'published' }, kept);
    await userEvent.click(within(await open('Bob')).getByRole('button', { name: 'Take out' }));
    await waitFor(() => expect(title()).toHaveAccessibleName('Replay: Cannot be published'));
    // Never "Bob is out of the replay": the film that this team keeps shows him
    expect(showToast).toHaveBeenCalledExactlyOnceWith({ severity: 'success', summary: OUT.doneKept });
  });

  it('asks about what is left of the recording once the film is deleted: a link can take its place after it', async () => {
    mount(on({ state: 'failed', reason: 'taken_out', recording_until: null }));
    await userEvent.click(screen.getByRole('button', { name: 'Remove' }));
    const dialog = await screen.findByRole('dialog', { name: 'Remove this replay?' });
    expect(dialog).toHaveTextContent(
      'What is left of the recording goes too, and it cannot come back. Then you can add a link in its place.',
    );
  });

  it('says once that somebody was taken out, and that the replay is back, and never "in another place"', () => {
    stubFilm(3720);
    const { come } = mount({ ...ready({ version: 'v1' }), state: 'published' });
    for (const [now, said] of [
      [{ ...on({ state: 'waiting', is_made_again: true, version: 'v2' }), state: 'again' }, 'Somebody was taken out of this replay.'],
      [{ ...on({ state: 'making', is_made_again: true, version: 'v3' }), state: 'again' }, ''],
      [
        { ...ready({ version: 'v4', made_again_at: new Date('2027-01-05T10:00:00Z') }), state: 'published' },
        'The replay is published again.',
      ],
      [ready({ version: 'v5', taken_out_at: new Date('2027-01-05T11:00:00Z') }), 'Somebody was taken out of this replay.'],
    ] as [EventReplayData, string][]) {
      come(now);
      expect(screen.getByRole('status').textContent).toBe(said);
      expect(screen.getByRole('status')).toHaveClass('sr-only');
    }
  });
});

describe('the people who did not agree (#1941)', () => {
  const WORDS = EVENT_WORDS.replayRequests;
  const TIMES = { sent_at: '2027-01-04T10:00Z', due_at: '2027-01-11T10:00Z', at_ms: null, sentence: null };
  const request = (name: string, changes: object = {}) =>
    ({ cuid: name, name, username: name.toLowerCase(), is_changed: false, asked_before: false, ...TIMES, ...changes }) as never;
  const people = ['Mo', 'Sam'].map((name) => ({ cuid: name, name, username: name.toLowerCase(), is_out: name === 'Sam' }));
  const asked = (changes: Partial<Team>) => ({ ...ready({ people, can_be_made_again: true, ...changes }), state: 'published' as const });
  const answered = asked({ requests: [], version: 'v-2' });
  const answers = (result: object = { ok: true, data: answered }) =>
    vi.spyOn(knowiiApiClient.communities.events.replay, 'answer').mockResolvedValue({ message: '', ...result } as never);
  const open = async (name: string) => {
    await userEvent.click(button(`Answer: ${name}`));
    return within(await screen.findByRole('dialog', { name: `What do you answer ${name}?` }));
  };
  const choose = async (dialog: ReturnType<typeof within>, name: string, mo = 'Mo') => {
    await userEvent.click(dialog.getByRole('button', { name: /^Whose microphone/ }));
    // Nobody who is out already
    expect(screen.getAllByRole('option').map((one) => one.textContent)).toEqual([mo, expect.stringMatching(/^Nobody: /)]);
    await userEvent.click(screen.getByRole('option', { name }));
  };

  it('says who and until when, plays the film where they are in it, and takes somebody out for them', async () => {
    const film = stubFilm(3720);
    const answer = answers();
    const requests = [
      request('Kim', { at_ms: 760_000, sentence: 'I walk behind Mo', is_changed: true }),
      request('Lee', { asked_before: true }),
    ];
    const { container } = mount(asked({ requests }), answered);
    expect(container.querySelector('ul')).toHaveTextContent(
      `Kim @kim ${WORDS.says}Play from 12:40 ${WORDS.isBefore}I walk behind Mo${WORDS.goesOffline('11 January, 11:00')}Answer: KimLee @lee ${WORDS.says} ${WORDS.askedBefore}${WORDS.goesOffline('11 January, 11:00')}Answer: Lee`,
    );
    expect(container.querySelector('q')).toHaveAttribute('dir', 'auto');
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await userEvent.click(button('Play from 12:40'));
    expect(film.seeks).toContain(760);
    const dialog = await open('Kim');
    await userEvent.click(dialog.getByRole('button', { name: 'Send the answer' }));
    expect(dialog.getByText(WORDS.chooseWho)).toBeInTheDocument();
    await choose(dialog, 'Mo');
    expect(dialog.queryByText(WORDS.chooseWho)).toBeNull();
    // Whoever is out already is nobody who stays
    expect(dialog.getByText(new RegExp(`^${EVENT_WORDS.replayOut.isLast} .* reads that the people who run this event`))).toBeVisible();
    expect(dialog.getByRole('button', { name: 'Take out' })).toHaveClass('bg-danger');
    await userEvent.click(dialog.getByRole('button', { name: 'Take out' }));
    expect(answer).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', 'Kim', { answer: 'taken_out', person: 'Mo' });
    await waitFor(() => expect(title()).toHaveFocus());
  });

  it('after the time is over it has no "Publish", and "not in it" needs a reason', async () => {
    const free = { ...answered, state: 'absent' as const };
    const answer = answers({ ok: true, data: free });
    mount({ ...asked({ requests: [request('Lee', { due_at: '2027-01-05T12:00Z' })] }), state: 'absent' }, free);
    expect(screen.getByText(WORDS.isOver)).toBeInTheDocument();
    expect(buttons()).not.toContain('Publish the replay');
    const dialog = await open('Lee');
    await choose(dialog, 'Nobody: Lee is not in this replay');
    await userEvent.click(dialog.getByRole('button', { name: 'Send the answer' }));
    expect(dialog.getByText(WORDS.sayWhy)).toBeInTheDocument();
    await userEvent.type(dialog.getByRole('textbox'), ' It is Grace {Enter}');
    await userEvent.click(dialog.getByRole('button', { name: 'Send the answer' }));
    expect(answer).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', 'Lee', { answer: 'not_in_it', reason: 'It is Grace' });
    expect(await screen.findByRole('button', { name: 'Publish the replay' })).toBeEnabled();
    expect(showToast).toHaveBeenCalledWith({ severity: 'success', summary: WORDS.done });
  });

  it('begins each answer empty: what the host chose or wrote for one person is not there for the next one', async () => {
    const answer = answers();
    mount(asked({ requests: [request('Kim', { at_ms: 760_000 }), request('Lee')], film: null, video: null }), answered);
    expect(screen.queryByRole('button', { name: 'Play from 12:40' })).toBeNull();
    const kim = await open('Kim');
    await choose(kim, 'Nobody: Kim is not in this replay');
    await userEvent.type(kim.getByRole('textbox'), 'It is Grace');
    await userEvent.click(kim.getByRole('button', { name: 'Cancel' }));
    await userEvent.click(
      within(await screen.findByRole('dialog', { name: 'Discard your text?' })).getByRole('button', { name: 'Discard' }),
    );
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    const lee = await open('Lee');
    expect(lee.queryByRole('textbox')).toBeNull();
    await userEvent.click(lee.getByRole('button', { name: 'Send the answer' }));
    expect(lee.getByText(WORDS.chooseWho)).toBeInTheDocument();
    await waitFor(() => expect(lee.getByRole('button', { name: /^Whose microphone/ })).toHaveFocus());
    await choose(lee, 'Nobody: Lee is not in this replay');
    expect(lee.getByRole('textbox')).toHaveValue('');
    expect(answer).not.toHaveBeenCalled();
  });

  it.each([
    ['two who ask', [request('Kim'), request('Kim', { cuid: 'k2', username: 'other.kim' })], ['Kim (@kim)', 'Kim (@other.kim)'], 'Mo'],
    ['one who asks and one in the film', [request('Mo', { username: 'mo.2' }), request('Lee')], ['Mo (@mo.2)', 'Lee'], 'Mo (@mo)'],
  ])('tells two people with one name apart for everybody, %s', async (_case, requests, names, mo) => {
    mount(asked({ requests }), answered);
    expect(buttons().filter((name) => name?.startsWith('Answer'))).toEqual(names.map((name) => `Answer: ${name}`));
    const dialog = await open(names[0] as string);
    await choose(dialog, `Nobody: ${names[0]} is not in this replay`, mo);
    expect(dialog.getByRole('textbox', { name: `Why is ${names[0]} not in it? They read this` })).toBeInTheDocument();
  });

  it('tells two people with one name in the film apart where one of them is taken out, for good', async () => {
    const twins = ['mo', 'other.mo'].map((username) => ({ cuid: username, name: 'Mo', username, is_out: false }));
    const answer = answers();
    mount(asked({ people: twins, requests: [request('Kim')] }), answered);
    expect(screen.getByText(/Mo \(@mo\).* and .*Mo \(@other\.mo\)/)).toBeInTheDocument();
    await userEvent.click(screen.getByText('Take somebody out'));
    expect(buttons().filter((name) => name?.startsWith('Take out'))).toEqual(['Take out: Mo (@mo)', 'Take out: Mo (@other.mo)']);
    const dialog = await open('Kim');
    await userEvent.click(dialog.getByRole('button', { name: /^Whose microphone/ }));
    await userEvent.click(screen.getByRole('option', { name: 'Mo (@other.mo)' }));
    expect(dialog.getByText(/Mo \(@other\.mo\).* reads that the people who run this event/)).toBeVisible();
    await userEvent.click(dialog.getByRole('button', { name: 'Take out' }));
    expect(answer).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', 'Kim', { answer: 'taken_out', person: 'other.mo' });
  });

  it('asks for another person when the chosen one is out meanwhile', async () => {
    const all = asked({ people: [...people, { cuid: 'Ann', name: 'Ann', username: 'ann', is_out: false }], requests: [request('Kim')] });
    const { come } = mount(all, answered);
    const dialog = await open('Kim');
    await userEvent.click(dialog.getByRole('button', { name: /^Whose microphone/ }));
    await userEvent.click(screen.getByRole('option', { name: 'Ann' }));
    come(asked({ requests: [request('Kim')], version: 'v-3' }));
    await userEvent.click(dialog.getByRole('button', { name: 'Send the answer' }));
    expect(dialog.getByText(WORDS.chooseWho)).toBeInTheDocument();
  });

  it('has no answer while the film is made, also when it goes while the host writes, and keeps what they wrote', async () => {
    const answer = answers();
    const made = (state: 'making' | 'failed') => ({
      ...asked({ state, film: null, people: null, requests: [request('Kim')], version: `v-${state}` }),
      state: 'again' as const,
    });
    const { come } = mount(asked({ requests: [request('Kim')] }), answered);
    const dialog = await open('Kim');
    await choose(dialog, 'Nobody: Kim is not in this replay');
    await userEvent.type(dialog.getByRole('textbox'), 'It is Grace');
    come(made('making'));
    expect(dialog.getByText(WORDS.whenReady)).toBeInTheDocument();
    expect(dialog.queryByRole('textbox')).toBeNull();
    expect(dialog.queryByRole('button', { name: 'Send the answer' })).toBeNull();
    come(asked({ requests: [request('Kim')], version: 'v-5' }));
    await userEvent.click(dialog.getByRole('button', { name: 'Send the answer' }));
    expect(answer).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', 'Kim', { answer: 'not_in_it', reason: 'It is Grace' });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    for (const state of ['making', 'failed'] as const) {
      come(made(state));
      expect(screen.getByText(`${WORDS.staysOffline('11 January, 11:00')} You can answer once its film is there.`)).toBeInTheDocument();
      expect(buttons().filter((name) => name?.startsWith('Answer'))).toEqual([]);
    }
  });

  it('says for a link what the host can do, and that another link is no answer', async () => {
    const link = { source: 'link' as const, url: 'https://example.com/cut', film: null, people: null, can_be_made_again: null };
    mount(asked({ ...link, requests: [request('Kim', { is_changed: true })] }), answered);
    expect(screen.getByText(WORDS.isBeforeLink, { exact: false })).toBeInTheDocument();
    const dialog = await open('Kim');
    expect(dialog.getByText(WORDS.changeLink)).toBeInTheDocument();
    await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await userEvent.click(button('Change the link'));
    expect(screen.getByRole('textbox', { name: 'Replay link' })).toHaveAccessibleDescription(new RegExp(WORDS.linkIsNoAnswer));
  });

  it('shows the replay of now when somebody else answered', async () => {
    answers({ ok: false, status: 409, message: 'Too late.', errors: {}, current: answered });
    mount(asked({ taken_out_at: new Date('2027-01-04T10:30Z'), requests: [request('Lee')] }), answered);
    expect(screen.getByText(WORDS.isKept)).toBeInTheDocument();
    // Nobody knows here whether the members ever had it
    expect(WORDS.isKept).not.toMatch(/any more/);
    const dialog = await open('Lee');
    await choose(dialog, 'Nobody: Lee is not in this replay');
    await userEvent.type(dialog.getByRole('textbox'), 'No');
    await userEvent.click(dialog.getByRole('button', { name: 'Send the answer' }));
    expect(await screen.findByText('Too late.')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByText(/did not agree/)).toBeNull());
  });
});

describe('what is missing in a film that is ready', () => {
  it.each([
    [null, 3_600_000, null],
    [0, 3_600_000, null],
    [9_999, 3_600_000, null],
    [10_000, 3_600_000, 'about 10 seconds'],
    [59_400, 3_600_000, 'about 59 seconds'],
    [59_600, 3_600_000, 'about 1 minute'],
    [185_000, 3_600_000, 'about 3 minutes'],
    [3_900_000, 7_200_000, 'about 1 hour 5 minutes'],
    // More than 2 % of a short film
    [1_201, 60_000, 'about 1 second'],
    [1_200, 60_000, null],
    [5_000, null, null],
  ])('%s ms of a film of %s ms', (missing, length, words) => {
    expect(missingInWords(missing, length)).toBe(words === null ? null : `For ${words}, a voice or a picture is missing in the film.`);
  });

  it('is beside the film', () => {
    stubFilm(3720);
    mount(ready({ missing_ms: 185_000 }));
    expect(screen.getByText('For about 3 minutes, a voice or a picture is missing in the film.')).toBeInTheDocument();
  });
});

describe('what the host can do', () => {
  it('"Try again" asks, and names the replay that the host saw', async () => {
    const send = vi
      .spyOn(knowiiApiClient.communities.events.replay, 'save')
      .mockResolvedValue({ ok: true, message: 'Replay', data: on({ state: 'waiting' }) });
    mount(on({ state: 'failed', reason: 'broken', can_try_again: true }), on({ state: 'waiting' }));

    await userEvent.click(button('Try again'));
    const dialog = await screen.findByRole('dialog', { name: 'Try to make the replay again?' });
    expect(dialog).toHaveAccessibleDescription('We try up to three more times. You do not have to wait here.');
    expect(send).not.toHaveBeenCalled();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Try again' }));

    await waitFor(() => expect(title()).toHaveFocus());
    expect(title()).toHaveAccessibleName('Replay: Waiting');
    expect(send).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { state: 'waiting', expected_version: 'v-failed' });
    expect(showToast).toHaveBeenCalledExactlyOnceWith({ severity: 'success', summary: 'We try again.' });
  });

  it.each<[string, Partial<Team>, string, string]>([
    [
      'waiting',
      { state: 'waiting' },
      'Remove this replay and its recording?',
      'No replay is made. What was recorded at this event goes too, and it cannot come back.',
    ],
    [
      'made',
      { state: 'making', progress: 40 },
      'Remove this replay and its recording?',
      'No replay is made. What was recorded at this event goes too, and it cannot come back.',
    ],
    [
      'broken',
      { state: 'failed', reason: 'broken' },
      'Remove this replay and its recording?',
      'No replay is made. What was recorded at this event goes too, and it cannot come back.',
    ],
    [
      'empty',
      { state: 'failed', reason: 'empty' },
      'Remove this replay?',
      'What is left of the recording goes too, and it cannot come back. Then you can add a link in its place.',
    ],
  ])('"Remove" says that the recording goes too: %s', async (_case, team, question, words) => {
    const nothing = replayFixture({ team: { state: null, url: null, video: null, film: null, version: 'v-nothing', members_told: false } });
    vi.spyOn(knowiiApiClient.communities.events.replay, 'get').mockResolvedValue({ ok: true, message: '', data: nothing });
    const send = vi
      .spyOn(knowiiApiClient.communities.events.replay, 'remove')
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    mount(on(team), nothing);

    await userEvent.click(button('Remove'));
    const dialog = await screen.findByRole('dialog', { name: question });
    expect(dialog).toHaveAccessibleDescription(words);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

    await waitFor(() => expect(title()).toHaveFocus());
    expect(send).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', `v-${team.state}`);
    expect(showToast).toHaveBeenCalledExactlyOnceWith({ severity: 'success', summary: 'The replay and its recording are removed.' });
    // The link has its place now
    expect(screen.getByRole('textbox', { name: 'Replay link' })).toBeInTheDocument();
  });

  it('the question keeps its words when the film comes meanwhile, and the refusal says what is there', async () => {
    stubFilm(3720);
    const words = 'The replay changed meanwhile, and nothing was saved. It is ready to check, and not published.';
    vi.spyOn(knowiiApiClient.communities.events.replay, 'remove').mockResolvedValue({
      ok: false,
      status: 409,
      message: words,
      errors: {},
      current: ready(),
    });
    const { come } = mount(on({ state: 'making', progress: 90 }), ready());

    await userEvent.click(button('Remove'));
    const dialog = await screen.findByRole('dialog', { name: 'Remove this replay and its recording?' });
    come(ready());
    expect(dialog).toHaveAccessibleName('Remove this replay and its recording?');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

    expect(await screen.findByText(words)).toHaveAttribute('role', 'alert');
    await waitFor(() => expect(title()).toHaveFocus());
    expect(screen.getByRole('figure', { name: 'Film: Weekly review' })).toBeInTheDocument();
  });

  it('a delete of the film says that its recording goes with it', async () => {
    stubFilm(3720);
    mount(ready());
    await userEvent.click(button('Delete the replay'));
    expect(await screen.findByRole('dialog', { name: 'Delete this replay?' })).toHaveAccessibleDescription(
      'The film and everything that was recorded at this event go for good (1 h 2 min, 412 MB). Members do not see it now. This cannot be undone.',
    );
  });

  it('before the end of the event there is no "Publish", and the block says from when on', () => {
    stubFilm(3720);
    mount(ready(), ready(), 'You can publish it when the event is over: Wed 18 Nov, 18:00.');
    expect(screen.getByText(/You can publish it when the event is over: Wed 18 Nov, 18:00\./)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Publish the replay' })).toBeNull();
    expect(button('Delete the replay')).toBeInTheDocument();
  });
});
