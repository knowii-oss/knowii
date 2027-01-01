import { useState } from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { EventReplay as EventReplayData } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider } from '@/Components/ui';
import { replayFixture } from '@/test-utils/events';
import { stubFilm } from '@/test-utils/film';
import { EventReplay } from './EventReplay';

const showToast = vi.fn();
vi.mock('@knowii/common', async (original) => ({
  ...(await original<object>()),
  useAppData: () => ({ showToast }),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'host' } } } }),
}));

Element.prototype.scrollIntoView = vi.fn();
beforeEach(() => {
  vi.restoreAllMocks();
  showToast.mockClear();
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-05T12:00:00Z') });
});

type Team = NonNullable<EventReplayData['team']>;
type Next = NonNullable<Team['next']>;

const client = knowiiApiClient.communities.events.replay;
const IDS = ['c1', 's1', 'e1'] as const;
const none = (...keys: string[]) => Object.fromEntries(keys.map((key) => [key, null]));
const film = (name: string, minutes: number) => {
  const url = `/film?film=${name}`;
  return { url, download_url: `${url}&download=1`, duration_ms: minutes * 60_000, size_bytes: 50_000_000 };
};
const person = (cuid: string) => ({ cuid, name: `${cuid[0]?.toUpperCase()}${cuid.slice(1)}`, is_out: false });
const PARTS = [
  { started_at: '2027-01-04T13:00:00Z', from_ms: null, is_new: false },
  { started_at: '2027-01-04T15:30:00Z', from_ms: null, is_new: true },
];
const THERE = { can_be_made_again: true, people: [person('ada'), person('bob')] };
const NOT_THERE = none(...'state progress reason recording_until missing_ms can_be_made_again people film url video'.split(' '));
const TEAM = { ...NOT_THERE, ...THERE, state: 'ready', source: 'recording', film: film('f1', 62), version: 'v1', members_told: true };
const NEXT = { ...NOT_THERE, can_be_made: true, parts: PARTS, left_out: [], deleted_people: 0, version: 'n1' };
const on = (next: Partial<Record<keyof Next, unknown>> | null, team: Partial<Team> = {}, state = 'published'): EventReplayData =>
  replayFixture({ state, team: { ...TEAM, ...team, next: next === null ? null : { ...NEXT, ...next } } });
const MAKING = { state: 'making', progress: 40, can_be_made: false };
const READY = {
  ...{ ...THERE, state: 'ready', can_be_made: false, film: film('f2', 90), missing_ms: 0, people: [person('bob'), person('cleo')] },
  parts: PARTS.map((part, at) => ({ ...part, from_ms: at * 3_721_000 })),
};

function mount(replay: EventReplayData, after: EventReplayData = replay, notYet: string | null = null) {
  let come: (now: EventReplayData) => void = () => undefined;
  function Page() {
    const [shown, setShown] = useState(replay);
    come = setShown;
    const given = { ids: IDS, title: 'Weekly review', notYet, replay: shown, team: shown.team as Team };
    return <EventReplay {...given} onChanged={() => setShown(after)} />;
  }
  const view = render(<Page />, {
    wrapper: ({ children }) => <AccountTimeZoneProvider value="Europe/Brussels">{children}</AccountTimeZoneProvider>,
  });
  return { ...view, come: (now: EventReplayData) => act(() => come(now)) };
}

const title = () => screen.getAllByRole('heading', { level: 4 }).at(-1) as HTMLElement;
const block = () => title().parentElement as HTMLElement;
const texts = (one: HTMLElement) => one.textContent;
const buttons = () => within(block()).queryAllByRole('button').map(texts);
const said = () => screen.getAllByRole('status').map(texts);
const press = (name: string) => userEvent.click(within(block()).getByRole('button', { name }));
const ok = (data: EventReplayData) => ({ ok: true, message: '', data }) as const;

it('says before the team asks for it what the new replay has and has not, and who watches what until then', async () => {
  const make = vi.spyOn(client, 'makeNext').mockResolvedValue(ok(on({ ...MAKING, state: 'waiting' })));
  mount(on({ left_out: ['2027-01-01T09:00:00Z', '2027-01-02T09:00:00Z'], deleted_people: 2 }), on({ ...MAKING, state: 'waiting' }));

  expect(title()).toHaveTextContent('A recording is not in this replay');
  expect(block()).toHaveTextContent('You look at it first. Members keep this replay until you publish the new one.');
  expect(within(block()).getAllByRole('listitem').map(texts)).toEqual(['Mon 4 Jan, 14:00', 'Mon 4 Jan, 16:30 (new)']);
  expect(block()).toHaveTextContent(
    /we cannot use the recording any more: Fri 1 Jan, 10:00 and Sat 2 Jan, 10:00\.2 people in this replay deleted/,
  );
  await press('Make a new replay');
  expect(make).toHaveBeenCalledExactlyOnceWith(...IDS, 'n1');
  expect(showToast).toHaveBeenCalledWith({ severity: 'success', summary: 'We make a new replay.' });
  await waitFor(() => expect(screen.getByRole('heading', { level: 3 })).toHaveFocus());
  expect(title()).toHaveTextContent('A new replay is on its way');
});

it('says in one sentence that a later session cannot get in when this replay has the most parts', () => {
  mount(on(null, { is_full: true }));
  const words = 'Another session was recorded, and it cannot get in: this replay has as many parts as a replay can have.';
  expect(screen.getByText(new RegExp(`${words}$`))).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Make a new replay' })).toBeNull();
});

it('tells two people with one name apart when each one is in another film', () => {
  const ada = (username: string) => ({ cuid: username, name: 'Ada', username, is_out: false });
  mount(on({ ...READY, people: [ada('ada.2')] }, { people: [ada('ada')] }));
  expect(block()).toHaveTextContent(/In the new replay: .*Ada \(@ada\.2\)/);
  expect(screen.getByText(/^In this replay: .*Ada \(@ada\)/)).toBeInTheDocument();
});

it('says it for a replay that members do not watch', () => {
  mount(on({ parts: [...PARTS, { ...PARTS[1], started_at: '2027-01-04T16:00:00Z' }] }, {}, 'absent'));
  expect(title()).toHaveTextContent('2 recordings are not in this replay');
  expect(block()).toHaveTextContent('Members see it only after you publish it.');
});

it('says why when somebody was faster, and can be stopped while it is made: then this replay stays', async () => {
  const words = 'There is a new replay already. Publish it or delete it first.';
  vi.spyOn(client, 'makeNext').mockResolvedValue({ ok: false, status: 422, message: words, errors: {} });
  mount(on({}), on(MAKING));
  await press('Make a new replay');
  expect(showToast).toHaveBeenCalledExactlyOnceWith({ severity: 'error', summary: words });
  expect(block()).toHaveTextContent('The replay is being made: 40 %. You do not have to wait here. Members keep this replay');

  const stop = vi.spyOn(client, 'removeNext').mockResolvedValue({ ok: true, message: '', data: undefined });
  vi.spyOn(client, 'get').mockResolvedValue(ok(on({})));
  await press('Stop, and keep this replay');
  expect(stop).toHaveBeenCalledExactlyOnceWith(...IDS, 'n1');
  expect(showToast).toHaveBeenLastCalledWith({ severity: 'success', summary: 'This replay stays.' });
});

it.each([
  ['broken', true, 'The new replay could not be made.', ['Try again', 'Keep this replay']],
  ['empty', false, 'The recordings have no picture and no sound that we can use.', ['Keep this replay']],
  ['expired', false, 'A recording stays for a limited time, and this time is over.', ['Keep this replay']],
  ['taken_out', true, 'we could not make it again without them. So we deleted it.', ['Try again', 'Keep this replay']],
])('says why there is none: %s', async (reason, canBeMade, words, offers) => {
  const { come } = mount(on(MAKING));
  come(on({ state: 'failed', reason, can_be_made: canBeMade }));
  expect(block()).toHaveTextContent(`${words} This replay stays as it is.`);
  expect(buttons()).toEqual(offers);
  expect(said()).toContain('There is no new replay');
  vi.spyOn(client, 'get').mockReturnValue(new Promise(() => undefined));
  vi.spyOn(client, 'removeNext').mockResolvedValue({ ok: true, message: '', data: undefined });
  await press('Keep this replay');
  expect(within(block()).getByRole('button', { busy: true })).toHaveTextContent('Keep this replay');
});

it('shows a film that is ready under the one of now, plays each part in it, and says it to a screen reader', async () => {
  const { play } = stubFilm(5400);
  const { come, container } = mount(on(MAKING));
  const parts = [...READY.parts, { started_at: '2027-01-04T16:00:00Z', from_ms: null, is_new: true }];
  come(on({ ...READY, missing_ms: 600_000, parts }));

  expect(said()).toContain('The new replay is ready to check');
  expect(within(block()).getByRole('figure', { name: /New replay: .?Weekly review/ })).toBeInTheDocument();
  expect(block()).toHaveTextContent(/In the new replay: .?Bob.? and .?Cleo.?\./);
  expect(block()).toHaveTextContent(/10 minutes.+Mon 4 Jan, 17:00 \(new\), nothing of it could be used/);
  const films = [...container.querySelectorAll<HTMLVideoElement>('figure video')];
  await press('Play from 1:02:01: Mon 4 Jan, 16:30');
  expect(films.map((one) => one.currentTime)).toEqual([0, 3721]);
  expect(play).toHaveBeenCalledOnce();
  expect((await axe.run(container)).violations).toEqual([]);
});

it('asks before it publishes, and names what goes for good', async () => {
  const publish = vi.spyOn(client, 'publishNext').mockResolvedValue(ok(on(null, { film: film('f2', 90), version: 'v2' })));
  mount(on({ ...READY, left_out: ['2027-01-03T09:00:00Z'], deleted_people: 1 }), on(null, { film: film('f2', 90), version: 'v2' }));
  await press('Publish the new replay');
  const dialog = await screen.findByRole('dialog', { name: 'Publish the new replay?' });
  expect(dialog).toHaveTextContent(/which is deleted for good \(1 h 2 min, .+\)\. This cannot be undone\./);
  expect(dialog).toHaveTextContent('Only in this replay, because we cannot use the recording any more: Sun 3 Jan, 10:00.');
  expect(dialog).toHaveTextContent('A person in this replay deleted their account. They are not in the new one.');
  expect(dialog).toHaveTextContent('When you publish it, members see it at once. They were told before, and nobody is told again.');
  await userEvent.click(within(dialog).getByRole('button', { name: 'Publish the new replay' }));
  expect(publish).toHaveBeenCalledExactlyOnceWith(...IDS, 'n1');
  await waitFor(() => expect(screen.getByRole('heading', { level: 3 })).toHaveFocus());
  expect(screen.queryByRole('heading', { level: 4 })).toBeNull();
});

it('asks before it deletes it, and sends the version that the person saw', async () => {
  const other = on({ ...READY, version: 'n2' });
  const refusal = { ok: false, status: 409, message: 'Look at both again.', errors: {}, current: other } as const;
  const remove = vi.spyOn(client, 'removeNext').mockResolvedValue(refusal);
  const { come } = mount(on(READY), other);
  await press('Delete the new replay');
  const dialog = await screen.findByRole('dialog', { name: 'Delete the new replay?' });
  expect(dialog).toHaveTextContent('this replay stays as it is');
  come(other);
  await userEvent.click(within(dialog).getByRole('button', { name: 'Delete the new replay' }));
  expect(remove).toHaveBeenCalledExactlyOnceWith(...IDS, 'n1');
  expect(await screen.findByText('Look at both again.')).toBeInTheDocument();
});

const NOT_AGAIN = { can_be_made_again: false };
it.each([
  ['Bob', {}, {}, 'this', 'published again by itself. Everybody else stays in it. We make the new replay again without Bob.'],
  ['Bob', NOT_AGAIN, {}, 'this', 'Everybody else stays in it. We cannot make the new replay again without Bob, so we delete it.'],
  ['Cleo', {}, NOT_AGAIN, 'the new', 'a person back into a replay.We make the new replay again without Cleo.Cleo reads'],
  ['Cleo', { people: [person('cleo')] }, {}, 'the new', 'We cannot make the new replay again without Cleo, so we delete it.'],
])('says what happens with both when %s is taken out', async (name, next, team, which, words) => {
  mount(on({ ...READY, ...next }, team), undefined, 'Later.');
  await userEvent.click(within(block()).getByText('Take somebody out'));
  await press(`Take out: ${name}`);
  expect(await screen.findByRole('dialog', { name: `Take ${name} out of ${which} replay?` })).toHaveTextContent(words);
});

it('keeps the place of the keyboard when somebody else deletes it, and is not published before a person who waits has their answer', async () => {
  const request = { cuid: 'r1', name: 'Dan', at_ms: null, sentence: null, sent_at: '2026-12-20T09:00:00Z', due_at: '2026-12-27T09:00:00Z' };
  const { come } = mount(on(READY, { requests: [request] } as never));
  expect(buttons()).not.toContain('Publish the new replay');
  expect(block()).toHaveTextContent('Nobody can publish it before you answer.');
  within(block()).getByRole('button', { name: 'Delete the new replay' }).focus();
  come(on(null));
  expect(screen.getByRole('heading', { level: 3 })).toHaveFocus();
  // The same for the offer, when a session begins
  come(on({}));
  within(block()).getByRole('button', { name: 'Make a new replay' }).focus();
  come(on(null));
  expect(screen.getByRole('heading', { level: 3 })).toHaveFocus();
});

it('cannot be published before the event is over, and goes with the replay of now', async () => {
  mount(on(READY), undefined, 'You can publish it when the event is over.');
  expect(buttons()).not.toContain('Publish the new replay');
  expect(block()).toHaveTextContent('You can publish it when the event is over.');
  await userEvent.click(screen.getByRole('button', { name: 'Delete the replay' }));
  expect(await screen.findByRole('dialog', { name: 'Delete this replay?' })).toHaveTextContent('The new replay goes too.');
});

const DAN = { cuid: 'r1', name: 'Dan', at_ms: null, sentence: null, sent_at: '2026-12-30T09:00:00Z' };

it('says until when the recording is safe while the new replay waits, and is a group with its name', () => {
  mount(on({ ...MAKING, state: 'waiting', reason: 'no_space', recording_until: '2027-01-30T12:00:00Z' }));
  const group = screen.getByRole('group', { name: 'A new replay is on its way' });
  expect(group).toHaveTextContent('The recording is safe until 29 January.');
});

it('can be published while a person who waits for an answer still has time', () => {
  mount(on(READY, { requests: [{ ...DAN, due_at: '2027-01-12T09:00:00Z' }] } as never));
  expect(buttons()).toContain('Publish the new replay');
});

it.each([
  ['the members have the replay of now', {}],
  ['the replay of now is only for the team, because somebody else went out', { taken_out_at: new Date('2027-01-04T10:30Z') }],
])('says after it that a person of the new replay alone is out of the new one: %s', async (_case, team) => {
  vi.spyOn(client, 'takeOut').mockResolvedValue(ok(on(MAKING, team)));
  mount(on(READY, team), on(MAKING, team));
  await userEvent.click(within(block()).getByText('Take somebody out'));
  await press('Take out: Cleo');
  await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Take out' }));
  await waitFor(() => expect(showToast).toHaveBeenCalledOnce());
  expect(showToast.mock.calls[0]?.[0].summary).toMatch(/Cleo.? is out of the new replay\./);
});

it('does not say that a new replay goes too when there is only the offer of one', async () => {
  mount(on({}));
  await userEvent.click(screen.getByRole('button', { name: 'Delete the replay' }));
  expect(await screen.findByRole('dialog', { name: 'Delete this replay?' })).not.toHaveTextContent('The new replay goes too.');
});

it('says before a link is removed that the recordings go with the new replay', async () => {
  mount(on(READY, { source: 'link', film: null, url: 'https://video.example.com/cut' }));
  await userEvent.click(screen.getByRole('button', { name: 'Remove' }));
  expect(await screen.findByRole('dialog', { name: 'Remove this replay?' })).toHaveTextContent(
    'The new replay goes too, and what was recorded at this event. It cannot come back.',
  );
});

it('keeps the player of the new replay when its film did not load for a moment', async () => {
  stubFilm(5400);
  const get = vi.spyOn(client, 'get').mockResolvedValue(ok(on(READY)));
  const { container } = mount(on(READY), on(null));
  const newer = container.querySelectorAll('figure video')[1] as HTMLVideoElement;
  fireEvent.error(newer);
  await userEvent.click(within(block()).getByRole('button', { name: 'Try again' }));
  expect(get).toHaveBeenCalledOnce();
  expect(title()).toHaveTextContent('The new replay is ready to check');
});

it('stops the other film when one of the two begins to play', () => {
  stubFilm(5400);
  const stopped: EventTarget[] = [];
  vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(function (this: HTMLMediaElement) {
    stopped.push(this);
  });
  const { container } = mount(on(READY));
  const [now, newer] = container.querySelectorAll('figure video');
  fireEvent.play(newer as HTMLVideoElement);
  expect(stopped).toEqual([now]);
});

it.each([
  [
    'a session begins and "Try again" goes',
    'Try again',
    { state: 'failed', reason: 'broken', can_be_made: true },
    on({ state: 'failed', reason: 'broken', can_be_made: false }),
  ],
  [
    'the time of a person who waits is over and "Publish" goes',
    'Publish the new replay',
    READY,
    on(READY, { requests: [{ ...DAN, due_at: '2027-01-02T09:00:00Z' }] } as never),
  ],
])('keeps the place of the keyboard when %s', (_, button, next, after) => {
  const { come } = mount(on(next));
  within(block()).getByRole('button', { name: button }).focus();
  come(after);
  expect(screen.getByRole('heading', { level: 3 })).toHaveFocus();
});
