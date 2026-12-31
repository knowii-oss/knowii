import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { EventReplay, UserRecording } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import RecordingsList from '@/Pages/Profile/Partials/RecordingsList';
import { eventFixture, eventsPagination, ownRecordingFixture, replayFixture } from '@/test-utils/events';
import { stubFilm } from '@/test-utils/film';
import { EVENT_WORDS } from './event-words';
import { EventAfter } from './EventAfter';
import { TakeMeOut } from './TakeMeOut';

/*
 * "Take me out" (#1941, ADR 0104), for the person themselves: what they read before the press, in the question and after it
 */

const page = vi.hoisted(() => ({ props: { auth: { user: { cuid: 'ada' } }, instance: { contactEmail: 'team@example.com' } } }));
vi.mock('@knowii/common', async (original) => ({ ...(await original<object>()), useTypedPage: () => page }));
vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
}));

const WORDS = EVENT_WORDS.takeMeOut;
const { recordings } = knowiiApiClient.users;
const { replay: replays } = knowiiApiClient.communities.events;
const OUT = { taken_out_at: '2026-12-31T10:00:00Z', in_the_replay: false, can_be_made_again: null, replay: 'not_published' };
const fine = <T,>(data: T) => ({ ok: true, message: '', data }) as const;

beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
  page.props.instance.contactEmail = 'team@example.com';
});
afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const mount = (
  changes: Partial<Record<keyof UserRecording, unknown>>,
  look = vi.fn(() => Promise.resolve<UserRecording | null>(null)),
) => ({
  look,
  ...render(
    <main>
      <TakeMeOut own={ownRecordingFixture(changes)} look={look} />
    </main>,
  ),
});
const press = () => screen.queryByRole('button', { name: 'Take me out' });
const UNSEEN = { replay: 'not_published' } as const;
const NO_REPLAY = { replay: 'none', in_the_replay: false, can_be_made_again: null } as const;

describe('before the press', () => {
  // The keys of the words: what stands there, the title of the question, and what follows
  it.each<[string, Partial<UserRecording>, string, string | null, string]>([
    ['a replay that can be made again', {}, WORDS.isIn, WORDS.questionReplay, WORDS.comesBack],
    ['a replay of this person alone does not come back', { is_alone: true }, WORDS.isIn, WORDS.questionReplay, WORDS.isAlone],
    ['one that cannot be made again', { can_be_made_again: false }, WORDS.isIn, WORDS.questionReplay, WORDS.staysOffline(true)],
    [
      'the same one before it is published',
      { ...UNSEEN, can_be_made_again: false },
      WORDS.isInUnseen,
      WORDS.questionReplay,
      WORDS.staysOffline(false),
    ],
    ['a replay that is not published', UNSEEN, WORDS.isInUnseen, WORDS.questionReplay, WORDS.notSeen],
    ['a recording without a replay', NO_REPLAY, WORDS.saidYes, WORDS.questionRecording, WORDS.notSeen],
    ['nothing of them is stored: there is nothing to press', { ...NO_REPLAY, files_deleted: true }, WORDS.nothingStored, null, ''],
  ])('%s', async (_case, changes, says, question, follows) => {
    mount(changes);
    expect(screen.getByText(says)).toBeInTheDocument();
    if (question === null) {
      expect(press()).toBeNull();
      return;
    }
    await userEvent.click(press() as HTMLElement);
    // What nobody can promise is there before the press, each time
    expect(await screen.findByRole('dialog', { name: question })).toHaveAccessibleDescription(follows + WORDS.whatStays);
  });
});

describe('after the press', () => {
  it('says in the same place that it is done, takes the focus, and follows until the files are deleted', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
    const takeOut = vi.spyOn(recordings, 'takeOut').mockResolvedValue(fine(ownRecordingFixture(OUT)));
    const { look, container } = mount({});
    await user.click(press() as HTMLElement);
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Take me out' }));

    const said = await screen.findByText(/You took yourself out on 31 December 2026\./);
    expect(takeOut).toHaveBeenCalledExactlyOnceWith('e1');
    expect(said).toHaveTextContent(
      'You are out. You took yourself out on 31 December 2026. Your voice, your camera and your screen are being deleted. You do not have to do anything. The members cannot watch the replay now. If it comes back, you are not in it.',
    );
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(said).toHaveFocus());
    expect(press()).toBeNull();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations).toEqual(
      [],
    );

    // Our server does not answer, then the files are still there, then they are gone. After that nobody asks again
    look.mockResolvedValueOnce(null).mockResolvedValueOnce(ownRecordingFixture(OUT));
    look.mockResolvedValue(ownRecordingFixture({ ...OUT, files_deleted: true }));
    await act(() => vi.advanceTimersByTimeAsync(7000));
    expect(said).toHaveTextContent('are being deleted');
    await act(() => vi.advanceTimersByTimeAsync(8000));
    expect(said).toHaveTextContent('Your voice, your camera and your screen are deleted.');
    const asked = look.mock.calls.length;
    await act(() => vi.advanceTimersByTimeAsync(120_000));
    expect(look).toHaveBeenCalledTimes(asked);
  });

  it('asks five times at most: the words are true without an answer', async () => {
    vi.useFakeTimers();
    // And never for a page that is gone
    const gone = mount(OUT);
    gone.unmount();
    const { look } = mount(OUT);
    await act(() => vi.advanceTimersByTimeAsync(600_000));
    expect(look).toHaveBeenCalledTimes(5);
    expect(gone.look).not.toHaveBeenCalled();
  });

  it('shows the words of a refusal in the question, and the person is still in it', async () => {
    const message = "Press 'Stop recording me' in the room first.";
    vi.spyOn(recordings, 'takeOut').mockResolvedValue({ ok: false, status: 409, message, errors: {} });
    mount({});
    await userEvent.click(press() as HTMLElement);
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Take me out' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent(message);
    expect(screen.getByText('You are in this replay.')).toBeInTheDocument();
  });

  it.each<[string, Partial<Record<keyof UserRecording, unknown>>, RegExp]>([
    [
      'the new replay is there',
      { replay: 'published', files_deleted: true },
      /are deleted\. You do not have to do anything\. You are not in this replay any more\. Can you still be heard or seen in it\? Tell the host, or write to us\.$/,
    ],
    ['there is no replay', { replay: 'none', files_deleted: true }, /are deleted\. .* There is no replay of this event\.$/],
    [
      'the people who run the event did it',
      { taken_out_by_team: true },
      /^You are out\. The people who run this event took you out on 31 December 2026\./,
    ],
  ])('%s', (_case, changes, words) => {
    const { container } = mount({ ...OUT, ...changes });
    expect(container.querySelector('p')).toHaveTextContent(words);
    expect(press()).toBeNull();
  });

  it('never says that everything is deleted while the people who run the event have the film', () => {
    const { container } = mount({ ...OUT, kept_by_team: true, files_deleted: true });
    expect(container.querySelector('p')).toHaveTextContent(
      /^You are out\. You took yourself out on 31 December 2026\. The members cannot watch this replay any more\. We cannot make it again without you, so the people who run this event still have it\. You can ask them to delete it\.$/,
    );
  });

  it('names no address to write to on an instance without one', () => {
    const { unmount } = mount({ ...OUT, replay: 'published', files_deleted: true });
    expect(screen.getByRole('link', { name: 'write to us' })).toHaveAttribute('href', '/contact');
    unmount();
    page.props.instance.contactEmail = '';
    mount({ ...OUT, replay: 'published', files_deleted: true });
    expect(screen.getByText(/Tell the host\.$/)).toBeInTheDocument();
    expect(screen.queryByRole('link')).toBeNull();
  });
});

describe('under a replay', () => {
  const FILM = { url: '/film?film=f1', duration_ms: 3_720_000 };
  const published = (mine: UserRecording | null) => replayFixture({ state: 'published', source: 'recording', film: FILM, mine });
  const at = (replay: EventReplay, onChanged = vi.fn()) => (
    <AppDataProvider>
      <EventAfter
        communityCuid="c1"
        spaceCuid="s1"
        event={eventFixture('e1', 'Weekly review', { is_past: true, replay })}
        canUpdate={false}
        editHref="/edit"
        isFirst
        now={new Date('2026-11-18T18:00:00Z')}
        onChanged={onChanged}
      />
    </AppDataProvider>
  );
  const film = () => screen.queryByRole('figure', { name: 'Film: Weekly review' });

  it('says nothing to a member who is not in it', () => {
    stubFilm(3720);
    render(at(published(null)));
    expect(film()).not.toBeNull();
    expect(screen.queryByText(/You are in this replay/)).toBeNull();
    expect(press()).toBeNull();
  });

  it('takes the film away with the press, before the page has the state of now, and the words stay', async () => {
    stubFilm(3720);
    const out = ownRecordingFixture({ ...OUT, files_deleted: true });
    vi.spyOn(recordings, 'takeOut').mockResolvedValue(fine(out));
    const onChanged = vi.fn();
    const { rerender } = render(at(published(ownRecordingFixture()), onChanged));
    expect(film()).not.toBeNull();
    await userEvent.click(press() as HTMLElement);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Take me out' }));
    await waitFor(() => expect(film()).toBeNull());
    expect(onChanged).toHaveBeenCalledOnce();
    const said = screen.getByText(/You took yourself out/);
    await waitFor(() => expect(said).toHaveFocus());

    // The page brings the state of now, and the focus stays on the words. No message says that a replay went away
    rerender(at(replayFixture({ state: 'again', source: 'recording', mine: out })));
    expect(screen.getByText('We are making this replay again. You can watch it here when it is ready.')).toBeInTheDocument();
    expect(screen.getByText(/You took yourself out/)).toHaveFocus();
    expect(screen.queryByText('The replay is not here any more.')).toBeNull();
    rerender(at(published(out)));
    expect(film()).not.toBeNull();
  });

  it('asks the replay whether the files are deleted, and stays where there is no replay any more', async () => {
    vi.useFakeTimers();
    const get = vi
      .spyOn(replays, 'get')
      .mockResolvedValue(fine(replayFixture({ mine: ownRecordingFixture({ ...OUT, files_deleted: true }) })));
    render(at(replayFixture({ state: 'absent', mine: ownRecordingFixture({ ...OUT, replay: 'none' }) })));
    expect(screen.getByText(/are being deleted/)).toHaveTextContent('There is no replay of this event.');
    await act(() => vi.advanceTimersByTimeAsync(2000));
    expect(get).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1');
    expect(screen.getByText(/are deleted/)).toBeInTheDocument();
  });

  it('tells a member that the replay is made again, and then that it is back', () => {
    stubFilm(3720);
    const { rerender } = render(at(replayFixture({ state: 'again', source: 'recording' })));
    // Not why, and not who
    expect(screen.getByRole('region').textContent).toBe(
      'After the eventWe are making this replay again. You can watch it here when it is ready.',
    );
    rerender(at(published(null)));
    expect(film()).not.toBeNull();
    expect(screen.getByText('You can watch the replay again.')).toHaveAttribute('role', 'status');
  });
});

describe('"Recordings" in the profile', () => {
  const row = (event: string, title: string, changes: Partial<Record<keyof UserRecording, unknown>> = {}) =>
    ownRecordingFixture({ event, title, ...changes });
  const show = (items: UserRecording[], next: number | null, total: number) =>
    render(<RecordingsList first={{ items, pagination: eventsPagination(next, total) }} />, { wrapper: AppDataProvider });

  it('names each event with its date and community, and says in each button which event it is for', async () => {
    const items = [
      row('e1', 'Weekly review'),
      row('e2', 'Office hours', { community: { cuid: 'c2', name: 'Old place' } }),
      row('e3', 'Talk', OUT),
    ];
    const { container } = show(items, null, 3);
    const rows = within(screen.getByRole('list', { name: 'Your recordings' })).getAllByRole('listitem');
    expect(rows.map((one) => one.textContent)).toEqual([
      'Weekly reviewAtlas Garden, 18 November 2026You are in this replay.Take me out: Weekly review',
      'Office hoursOld place, 18 November 2026You are in this replay.Take me out: Office hours',
      expect.stringMatching(/^TalkAtlas Garden, 18 November 2026You are out\./),
    ]);
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations).toEqual(
      [],
    );
  });

  it('loads the next ones, gives them the focus, and asks for one row to know whether its files are deleted', async () => {
    const list = vi
      .spyOn(recordings, 'list')
      // A new yes moved the rows: the next page has the first one again
      .mockResolvedValueOnce(fine({ items: [row('e1', 'Weekly review'), row('e2', 'Talk')], pagination: eventsPagination(null, 2) }));
    vi.spyOn(recordings, 'takeOut').mockResolvedValue(fine(row('e2', 'Talk', OUT)));
    show([row('e1', 'Weekly review')], 20, 21);
    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(screen.getAllByRole('listitem')[1]).toHaveFocus());
    expect(list).toHaveBeenLastCalledWith(20);
    expect(screen.getByRole('status')).toHaveTextContent('1 more loaded');
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();

    list.mockResolvedValue(fine({ items: [row('e2', 'Talk', { ...OUT, files_deleted: true })], pagination: eventsPagination(null, 2) }));
    await userEvent.click(screen.getByRole('button', { name: 'Take me out: Talk' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Take me out' }));
    expect(await screen.findByText(/are deleted/, undefined, { timeout: 4000 })).toBeInTheDocument();
    expect(list).toHaveBeenLastCalledWith(1, 1);
    // The other event is as it was
    expect(screen.getByRole('button', { name: 'Take me out: Weekly review' })).toBeInTheDocument();
  });

  it('leaves the focus with a person who went to another place while the next ones came', async () => {
    const other = () => screen.getByRole('button', { name: 'Take me out: Weekly review' });
    vi.spyOn(recordings, 'list').mockImplementation(() => {
      other().focus();
      return Promise.resolve(fine({ items: [row('e2', 'Talk')], pagination: eventsPagination(null, 2) }));
    });
    show([row('e1', 'Weekly review')], 20, 21);
    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(2));
    expect(other()).toHaveFocus();
  });
});
