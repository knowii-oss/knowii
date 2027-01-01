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
const reload = vi.hoisted(() => vi.fn());
vi.mock('@knowii/common', async (original) => ({ ...(await original<object>()), useTypedPage: () => page }));
vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: { reload },
  Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
}));

const WORDS = EVENT_WORDS.takeMeOut;
const DISAGREE = EVENT_WORDS.didNotAgree;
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
  isInList = false,
) => ({
  look,
  ...render(
    <main>
      <TakeMeOut own={ownRecordingFixture(changes)} look={look} isInList={isInList} />
    </main>,
  ),
});
const press = () => screen.queryByRole('button', { name: 'Take me out' });
const UNSEEN = { replay: 'not_published' } as const;
const NO_YES = { agreed_at: null, in_the_replay: false, can_be_made_again: null, files_deleted: true, can_ask: true };
const ASKED = { sent_at: '2026-11-18T10:00:00Z', due_at: '2026-11-25T10:00:00Z', answer: null, reason: null };
const TOLD = 'You told the host on 18 November 2026 that you are in this replay and did not agree.';
const NEWER = { in_the_replay: false, in_a_newer_replay: true } as const;
const STAYS = { replay: 'not_published', in_the_replay: false, can_be_made_again: null, stays_in_it: true } as const;
const NO_REPLAY = { replay: 'none', in_the_replay: false, can_be_made_again: null } as const;

describe('before the press', () => {
  // The keys of the words: what stands there, the title of the question, and what follows
  it.each<[string, Partial<UserRecording>, string, string | null, string]>([
    ['a replay that can be made again', {}, WORDS.isIn, WORDS.questionReplay, WORDS.comesBack],
    ['a replay of this person alone does not come back', { is_alone: true }, WORDS.isIn, WORDS.questionReplay, WORDS.isAlone],
    ['the same before it is published', { ...UNSEEN, is_alone: true }, WORDS.isInUnseen, WORDS.questionReplay, WORDS.isAloneUnseen],
    ['while it is made again', STAYS, WORDS.staysInIt(false), WORDS.questionReplay, WORDS.notSeen],
    ['the same of this person alone', { ...STAYS, is_alone: true }, WORDS.staysInIt(false), WORDS.questionReplay, WORDS.isAloneUnseen],
    [
      'one that is made again, and nobody knows if they are in it',
      { ...STAYS, stays_in_it: false },
      WORDS.saidYes,
      WORDS.questionRecording,
      WORDS.notSeen,
    ],
    [
      'a replay that is there, and not them',
      { in_the_replay: false, left_out: true, can_be_made_again: null },
      'You said yes to this recording. You are not in this replay.',
      WORDS.questionRecording,
      WORDS.notSeenThere,
    ],
    [
      'a replay that is deleted',
      { ...NO_REPLAY, replay: 'deleted', files_deleted: true },
      'The replay is deleted. Nothing that was recorded of you is stored any more.',
      null,
      '',
    ],
    [
      'the same, and the files are still there',
      { ...NO_REPLAY, replay: 'deleted' },
      'The replay is deleted. You said yes to this recording.',
      WORDS.questionRecording,
      WORDS.notSeen,
    ],
    [
      'one that cannot be made again',
      { can_be_made_again: false },
      WORDS.isIn,
      WORDS.questionReplay,
      WORDS.staysOffline(true, false, false),
    ],
    [
      'the same of this person alone',
      { can_be_made_again: false, is_alone: true },
      WORDS.isIn,
      WORDS.questionReplay,
      'It goes offline now, and the members cannot watch it any more. We cannot make it again without you, and nobody else is in it. The people who run this event have 7 days at most to delete it. Then we delete it.',
    ],
    [
      'the same one before it is published',
      { ...UNSEEN, can_be_made_again: false },
      WORDS.isInUnseen,
      WORDS.questionReplay,
      WORDS.staysOffline(false, false, false),
    ],
    // The files go after some days, and the film goes on: the way out stays
    [
      'one whose files are gone',
      { can_be_made_again: false, files_deleted: true },
      WORDS.isIn,
      WORDS.questionReplay,
      WORDS.staysOffline(true, false, false),
    ],
    // Null is "nobody knows", and nobody promises then that it comes back
    ['one of which nobody knows it', { can_be_made_again: null }, WORDS.isIn, WORDS.questionReplay, WORDS.staysOffline(true, false, false)],
    ['a replay that is not published', UNSEEN, WORDS.isInUnseen, WORDS.questionReplay, WORDS.notSeen],
    ['only a newer replay', NEWER, WORDS.isInNewer, WORDS.questionReplay, WORDS.newer(true)],
    ['a newer one of this person alone', { ...NEWER, is_alone: true }, WORDS.isInNewer, WORDS.questionReplay, WORDS.newer(false)],
    ['and not again', { ...NEWER, can_be_made_again: false }, WORDS.isInNewer, WORDS.questionReplay, WORDS.newer(false)],
    ['a recording without a replay', NO_REPLAY, WORDS.saidYes, WORDS.questionRecording, WORDS.notSeen],
    [
      'another replay that the team added, and nobody knows who is in it',
      { ...NO_REPLAY, replay: 'other' },
      `${WORDS.saidYesOnly} ${WORDS.isOther} ${WORDS.isOtherTell}, or write to us.`,
      WORDS.questionRecording,
      WORDS.notSeen,
    ],
    [
      'the same without files',
      { ...NO_REPLAY, replay: 'other', files_deleted: true },
      `${WORDS.isOther} ${WORDS.isOtherTell}, or write to us.`,
      null,
      '',
    ],
    [
      'the same with the button that tells the host',
      { ...NO_REPLAY, replay: 'other', files_deleted: true, can_ask: true },
      `${WORDS.isOther} If you are heard or seen in it and the host cannot help you, write to us.`,
      null,
      '',
    ],
    ['nothing of them is stored: there is nothing to press', { ...NO_REPLAY, files_deleted: true }, WORDS.nothingStored, null, ''],
  ])('%s', async (_case, changes, says, question, follows) => {
    const { container } = mount(changes);
    expect(container.querySelector('p')).toHaveTextContent(says);
    expect(container.querySelector('p')?.textContent).toHaveLength(says.length);
    if (question === null) {
      expect(press()).toBeNull();
      return;
    }
    await userEvent.click(press() as HTMLElement);
    // What nobody can promise is there before the press, each time
    expect(await screen.findByRole('dialog', { name: question })).toHaveAccessibleDescription(follows + WORDS.whatStays(false));
  });

  it('says in the list of the profile that a replay is made again: nothing else there says it', () => {
    mount(STAYS, undefined, true);
    expect(screen.getByText('You were in this replay. We are making it again, and you are in the new one too.')).toBeInTheDocument();
  });

  it('says to a person who was there and said no yes that they are not in it, until they told the host', () => {
    const left = { ...NO_YES, left_out: true };
    const { unmount } = mount(left);
    expect(screen.getByText('You are not in this replay.')).toBeInTheDocument();
    expect(screen.getByText(DISAGREE.questionLeftOut, { exact: false })).toBeInTheDocument();
    expect(screen.queryByText(DISAGREE.question, { exact: false })).toBeNull();
    unmount();
    const { unmount: away } = mount({ ...left, can_ask: false, request: ASKED });
    expect(screen.queryByText('You are not in this replay.')).toBeNull();
    away();
    // Nobody knows that they were there
    mount(NO_YES);
    expect(screen.queryByText('You are not in this replay.')).toBeNull();
    expect(screen.getByText(DISAGREE.question, { exact: false })).toBeInTheDocument();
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
    // Nor while the people who run the event keep the film: nothing changes there by itself
    const kept = mount({ ...OUT, kept_by_team: true });
    await act(() => vi.advanceTimersByTimeAsync(600_000));
    expect(kept.look).not.toHaveBeenCalled();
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
      /are deleted\. You do not have to do anything\. You are not in this replay\. If you are heard or seen in it and the host cannot help you, write to us\.$/,
    ],
    [
      'the people who run the event added another replay: nobody says that they are not in it',
      { replay: 'other', files_deleted: true },
      /are deleted\. You do not have to do anything\. The people who run this event added another replay\. We do not know if you are in it\. .* tell the host, or write to us\.$/,
    ],
    ['there is no replay', { replay: 'none', files_deleted: true }, /are deleted\. .* There is no replay of this event\.$/],
    [
      'the people who run the event did it',
      { taken_out_by_team: true },
      /^You are out\. The people who run this event or this site took you out on 31 December 2026\./,
    ],
  ])('%s', (_case, changes, words) => {
    const { container } = mount({ ...OUT, ...changes });
    expect(container.querySelector('p')).toHaveTextContent(words);
    expect(press()).toBeNull();
  });

  // The day of the reader, and the year only when it is another one
  it.each([
    ['2026-12-31T12:00:00Z', '7 January 2027'],
    ['2027-01-02T12:00:00Z', '7 January'],
  ])('says until when the people who run the event have the film, and never that everything is deleted: read on %s', (now, day) => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(now) });
    const { container } = mount({ ...OUT, kept_by_team: true, goes_at: '2027-01-07T10:00:00Z', files_deleted: true });
    expect(container.querySelector('p')).toHaveTextContent(
      `You are out. You took yourself out on 31 December 2026. The members cannot watch this replay. We cannot make it again without you, so it is deleted, at the latest on ${day}. Until then, only the people who run this event can watch it. You do not have to do anything.`,
    );
  });

  // Whoever runs the event asks and tells nobody: they do it themselves
  it.each<[string, Partial<Record<keyof UserRecording, unknown>>, RegExp]>([
    [
      'the film is still there',
      { kept_by_team: true, goes_at: '2027-01-07T10:00:00Z', files_deleted: true },
      /so it is deleted, at the latest on 7 January\. Until then, only the people who run this event can watch it\. You can delete it earlier\.$/,
    ],
    [
      'the new replay is there',
      { replay: 'published', files_deleted: true },
      /You are not in this replay\. Can you still be heard or seen in it\? You can take it back or delete it\.$/,
    ],
    [
      'another replay is there',
      { replay: 'other', files_deleted: true },
      /Another replay was added to this event\. We do not know if you are in it\. .* you can take it back or remove it\.$/,
    ],
  ])('says to a person who runs the event what they can do: %s', (_case, changes, words) => {
    const { container } = mount({ ...OUT, ...changes, can_manage_replay: true });
    expect(container.querySelector('p')).toHaveTextContent(words);
    expect(container.querySelector('p')).not.toHaveTextContent(/host|ask|write to us/i);
  });

  it('says it to them in the question too', async () => {
    mount({ can_be_made_again: false, can_manage_replay: true });
    await userEvent.click(press() as HTMLElement);
    expect(await screen.findByRole('dialog')).toHaveAccessibleDescription(
      'It goes offline now, and the members cannot watch it any more. We cannot make it again without you. You and everybody else who runs this event have 7 days at most to cut you out of it with another tool, or to delete it. Then we delete it.' +
        'What others said or showed of you can stay. Your messages in the chat stay, and you can delete each one on the page of the event while you are a member. A copy that somebody downloaded before stays too. Everybody who runs this event can see that you went out. We cannot put you back.',
    );
  });

  it('names no address to write to on an instance without one', () => {
    const { unmount } = mount({ ...OUT, replay: 'published', files_deleted: true });
    expect(screen.getByRole('link', { name: 'write to us' })).toHaveAttribute('href', '/contact');
    unmount();
    page.props.instance.contactEmail = '';
    mount({ ...OUT, replay: 'published', files_deleted: true }).unmount();
    mount({ ...OUT, replay: 'other', files_deleted: true }).unmount();
    const without = mount({ ...OUT, replay: 'published', files_deleted: true });
    expect(screen.getByText(/You are not in this replay\.$/)).toBeInTheDocument();
    expect(screen.queryByRole('link')).toBeNull();
    without.unmount();
    mount({ ...OUT, replay: 'other', files_deleted: true });
    expect(screen.getByText(/do not want that, tell the host\.$/)).toBeInTheDocument();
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
    expect(screen.getByText('We are making this replay again. You can watch it here when it is published.')).toBeInTheDocument();
    expect(screen.getByText(/You took yourself out/)).toHaveFocus();
    expect(screen.queryByText('The replay is not here any more.')).toBeNull();
    rerender(at(published(out)));
    expect(film()).not.toBeNull();
  });

  describe('while the question is open', () => {
    const ask = async (canBeMadeAgain: boolean) => {
      stubFilm(3720);
      const page = render(at(published(ownRecordingFixture({ can_be_made_again: canBeMadeAgain }))));
      await userEvent.click(press() as HTMLElement);
      return { ...page, dialog: await screen.findByRole('dialog', { name: WORDS.questionReplay }) };
    };
    // For the members there is no such replay any more: the host took it back, or somebody else went out of one that is kept
    const GONE = replayFixture({ state: 'absent' });

    it.each<[string, boolean, string]>([
      ['one that can be made again', true, WORDS.notSeen],
      ['one that cannot', false, WORDS.staysOffline(false, false, false)],
    ])('stays when the replay goes away under it, with what is true now: %s', async (_case, canBeMadeAgain, follows) => {
      const { rerender, dialog } = await ask(canBeMadeAgain);
      rerender(at(GONE));
      expect(dialog).toBeInTheDocument();
      expect(dialog).toHaveAccessibleDescription(follows + WORDS.whatStays(false));

      const out = ownRecordingFixture({ ...OUT, files_deleted: true });
      vi.spyOn(recordings, 'takeOut').mockResolvedValue(fine(out));
      await userEvent.click(within(dialog).getByRole('button', { name: 'Take me out' }));
      const said = await screen.findByText(/You took yourself out/);
      await waitFor(() => expect(said).toHaveFocus());
      // The page brings the state of now, where the words are again
      rerender(at(replayFixture({ state: 'absent', mine: out })));
      expect(screen.getByText(/You took yourself out/)).toHaveFocus();
    });

    it('goes with "Cancel" when nothing is left to press, and the page takes the focus', async () => {
      const { rerender, dialog } = await ask(true);
      // The section stays: the replay is planned again
      rerender(at(replayFixture({ state: 'planned' })));
      await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(press()).toBeNull());
      expect(screen.queryByRole('dialog')).toBeNull();
      await waitFor(() => expect(screen.getByRole('heading', { name: 'After the event' })).toHaveFocus());
    });

    it('keeps the words of the press also when the replay was deleted meanwhile, until another one comes', async () => {
      const { rerender, dialog } = await ask(true);
      rerender(at(GONE));
      const out = ownRecordingFixture({ ...OUT, replay: 'none', files_deleted: true });
      vi.spyOn(recordings, 'takeOut').mockResolvedValue(fine(out));
      await userEvent.click(within(dialog).getByRole('button', { name: 'Take me out' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      rerender(at(replayFixture({ state: 'absent' })));
      expect(screen.getByText(/You took yourself out/)).toHaveTextContent(WORDS.noReplay);
      rerender(at(replayFixture({ state: 'planned' })));
      expect(screen.queryByText(/You took yourself out/)).toBeNull();
    });
  });

  it('does not say that a replay is planned to a person who reads that they are out of it', () => {
    const { rerender } = render(at(replayFixture({ state: 'planned', mine: ownRecordingFixture({ ...OUT, kept_by_team: true }) })));
    expect(screen.getByText(/You took yourself out/)).toBeInTheDocument();
    expect(screen.queryByText(EVENT_WORDS.replayPlanned)).toBeNull();
    rerender(at(replayFixture({ state: 'planned' })));
    expect(screen.getByText(EVENT_WORDS.replayPlanned)).toBeInTheDocument();
  });

  it.each([
    ['before the planned end', 'published', '2026-11-18T16:30:00Z'],
    ['in a cancelled event', 'cancelled', '2026-11-18T18:00:00Z'],
  ])('has the way out also for a host who is in the film, %s', (_case, state, now) => {
    stubFilm(3720);
    const team = {
      state: 'ready',
      source: 'recording',
      film: { ...FILM, download_url: '/film', size_bytes: 1 },
      version: 'v1',
      people: [],
    };
    const mine = ownRecordingFixture({ replay: 'not_published' });
    const event = eventFixture('e1', 'Weekly review', { is_past: true, state, replay: replayFixture({ team, mine }) });
    render(
      <AppDataProvider>
        <EventAfter
          communityCuid="c1"
          spaceCuid="s1"
          event={event}
          canUpdate
          editHref="/edit"
          isFirst
          now={new Date(now)}
          onChanged={vi.fn()}
        />
      </AppDataProvider>,
    );
    expect(screen.getByText(WORDS.isInUnseen)).toBeInTheDocument();
    expect(press()).not.toBeNull();
  });

  it('says to whoever is still in it that they are in the new one too, while it is made again', () => {
    render(at(replayFixture({ state: 'again', mine: ownRecordingFixture(STAYS) })));
    expect(screen.getByText('You were in this replay, and you are in the new one too.')).toBeInTheDocument();
    expect(press()).not.toBeNull();
  });

  it.each(['planned', 'unavailable'] as const)('says that the replay is deleted in place of what the others read: %s', (state) => {
    const { rerender } = render(at(replayFixture({ state, mine: null })));
    const words = state === 'planned' ? EVENT_WORDS.replayPlanned : EVENT_WORDS.replayUnavailable;
    expect(screen.getByText(words)).toBeInTheDocument();
    rerender(at(replayFixture({ state, mine: ownRecordingFixture({ ...NO_REPLAY, replay: 'deleted', files_deleted: true }) })));
    expect(screen.queryByText(words)).toBeNull();
    expect(screen.getByText(/^The replay is deleted\./)).toBeInTheDocument();
    rerender(at(replayFixture({ state, mine: ownRecordingFixture({ ...OUT, replay: 'deleted', files_deleted: true }) })));
    expect(screen.getByText(/You took yourself out/)).toHaveTextContent(
      /are deleted\. You do not have to do anything\. The replay is deleted\.$/,
    );
    expect(screen.queryByText(words)).toBeNull();
    // Nobody knows if there was one
    rerender(at(replayFixture({ state, mine: ownRecordingFixture({ ...OUT, replay: 'none', files_deleted: true }) })));
    expect(screen.getByText(/You took yourself out/)).toHaveTextContent(/There is no replay of this event\.$/);
    expect(screen.queryByText(words)).toBeNull();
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
      'After the eventWe are making this replay again. You can watch it here when it is published.',
    );
    rerender(at(published(null)));
    expect(film()).not.toBeNull();
    expect(screen.getByText('You can watch the replay again.')).toHaveAttribute('role', 'status');
    // A film that a person has to publish first is not back when it is ready
    rerender(at(replayFixture({ state: 'again', source: 'recording' })));
    rerender(at(replayFixture({ state: 'planned' })));
    expect(screen.getByText(EVENT_WORDS.replayPlanned)).toBeInTheDocument();
    expect(screen.queryByText('You can watch the replay again.')).toBeNull();
    // The first time it is published, nothing is "again"
    rerender(at(replayFixture({ state: 'planned' })));
    rerender(at(published(null)));
    expect(screen.queryByText('You can watch the replay again.')).toBeNull();
  });

  it('asks a member who said no yes, takes the place of the player, says before what follows, and then stands there with the day', async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-18T12:00:00Z') });
    const player = stubFilm(3720);
    const ask = vi.spyOn(recordings, 'ask').mockResolvedValueOnce({ ok: false, status: 409, message: 'You sent 10 requests.', errors: {} });
    render(at(published(ownRecordingFixture(NO_YES))));
    expect(press()).toBeNull();
    player.reach(760.4);
    await userEvent.click(screen.getByRole('button', { name: 'Tell the host' }));
    const dialog = await screen.findByRole('dialog', { name: DISAGREE.question });
    expect(dialog).toHaveTextContent([DISAGREE.what, DISAGREE.online, DISAGREE.reads].join(''));
    expect((await axe.run(dialog, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await userEvent.type(within(dialog).getByRole('textbox', { name: DISAGREE.sentence }), ' I walk by Ada ');
    const send = within(dialog).getByRole('button', { name: 'Tell the host' });
    await userEvent.click(send);
    expect(await within(dialog).findByText('You sent 10 requests.')).toBeInTheDocument();

    ask.mockResolvedValue(fine(ownRecordingFixture({ ...NO_YES, can_ask: false, request: ASKED })));
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'I am in it at 12:40, where the player is now' }));
    await userEvent.click(send);
    expect(ask.mock.calls.map(([, input]) => input)).toEqual([
      { at_ms: 760_000, sentence: 'I walk by Ada' },
      { sentence: 'I walk by Ada' },
    ]);
    await waitFor(() => expect(screen.getByText(`${TOLD} ${DISAGREE.goesOffline('25 November')}`)).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Tell the host' })).toBeNull();
  });

  it('sends nothing that the person did not say, keeps typed words, and says in its own words that the event is gone', async () => {
    stubFilm(3720);
    const ask = vi.spyOn(recordings, 'ask').mockResolvedValue({ ok: false, status: 404, message: 'No query results.', errors: {} });
    render(at(published(ownRecordingFixture(NO_YES))));
    const open = async () => {
      await userEvent.click(screen.getByRole('button', { name: 'Tell the host' }));
      return within(await screen.findByRole('dialog', { name: DISAGREE.question }));
    };
    // The film did not start: no place, and no question about one
    const dialog = await open();
    expect(dialog.queryByRole('checkbox')).toBeNull();
    await userEvent.type(dialog.getByRole('textbox'), '  ');
    await userEvent.click(dialog.getByRole('button', { name: 'Tell the host' }));
    expect(ask).toHaveBeenCalledExactlyOnceWith('e1', {});
    expect(await dialog.findByText(DISAGREE.gone)).toBeInTheDocument();
    expect(dialog.queryByText('No query results.')).toBeNull();

    await userEvent.type(dialog.getByRole('textbox'), 'I walk by Ada');
    await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));
    const asks = within(await screen.findByRole('dialog', { name: 'Discard your text?' }));
    await userEvent.click(asks.getByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    // The next time it is empty, without the error of before
    const again = await open();
    expect(again.getByRole('textbox')).toHaveValue('');
    expect(again.queryByText(DISAGREE.gone)).toBeNull();
  });

  it.each<[string, Partial<Record<keyof UserRecording, unknown>>, object, string]>([
    ['while the replay is made again', { replay: 'not_published' }, {}, DISAGREE.staysOffline('25 November')],
    ['after the day', { replay: 'not_published' }, { due_at: '2026-11-18T12:00:00Z' }, DISAGREE.noAnswer],
    ['under a link, which the members watch too', { replay: 'other' }, {}, DISAGREE.goesOffline('25 November')],
    [
      '"not in it", with the reason',
      {},
      { answer: 'not_in_it', reason: 'It is Grace' },
      `${DISAGREE.notInIt('It is Grace')} If you do not agree with this, you can report the event on its page, or write to us.`,
    ],
    [
      '"not in it", after a restore',
      {},
      { answer: 'not_in_it', reason: null },
      'They answered that you are not in it. If you do not agree with this, you can report the event on its page, or write to us.',
    ],
    ['the replay is gone', { replay: 'none' }, { answer: 'gone' }, DISAGREE.isGone],
  ])('says to a member who did not agree what followed: %s', (_case, changes, request, words) => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-18T12:00:00Z') });
    const { container } = mount({ ...NO_YES, can_ask: false, ...changes, request: { ...ASKED, ...request } });
    // And nothing about a yes that they never said
    expect(container.textContent).toBe(`${TOLD} ${words}`);
  });

  it('says to a person who went out and waits for an answer no word against the other one', () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-18T12:00:00Z') });
    const out = { ...OUT, files_deleted: true, can_ask: false };
    // A link that is offline is no replay for everybody else, and this person knows about it
    const waits = mount({ ...out, replay: 'none', request: ASKED });
    expect(waits.container).toHaveTextContent(DISAGREE.staysOffline('25 November'));
    expect(waits.container).not.toHaveTextContent(WORDS.noReplay);
    waits.unmount();
    for (const replay of ['published', 'other']) {
      const { container, unmount } = mount({ ...out, replay, request: { ...ASKED, answer: 'not_in_it', reason: 'It is Grace' } });
      expect(container).toHaveTextContent('If you do not agree with this, you can report the event on its page, or write to us.');
      // One way to us, and not two
      expect(screen.getAllByRole('link', { name: 'write to us' })).toHaveLength(1);
      unmount();
    }
  });

  it('says about a link what the people who run the event can do with a link', async () => {
    mount({ ...OUT, files_deleted: true, replay: 'other', can_ask: true });
    await userEvent.click(screen.getByRole('button', { name: 'Tell the host' }));
    const dialog = await screen.findByRole('dialog', { name: DISAGREE.questionOut });
    expect(dialog).toHaveTextContent([DISAGREE.whatOther, DISAGREE.online, DISAGREE.reads].join(''));
  });

  it('offers after "not in it" only what this person can do', () => {
    const answered = { ...NO_YES, can_ask: false, request: { ...ASKED, answer: 'not_in_it', reason: 'It is Grace' } };
    // In the profile: not everybody can open the event any more
    mount(answered, undefined, true).unmount();
    const inList = mount(answered, undefined, true);
    expect(inList.container).toHaveTextContent(
      /If you do not agree with this, you can report the event on its page, if you can open it, or write to us\.$/,
    );
    expect(screen.getByRole('link', { name: 'write to us' })).toHaveAttribute('href', '/contact');
    inList.unmount();
    page.props.instance.contactEmail = '';
    const { container } = mount(answered);
    expect(container).toHaveTextContent(/If you do not agree with this, you can report the event on its page\.$/);
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('keeps the question and the typed words when the replay goes away under it, and the page takes the focus after it', async () => {
    stubFilm(3720);
    const message = 'There is no replay here that you can ask about.';
    vi.spyOn(recordings, 'ask').mockResolvedValue({ ok: false, status: 409, message, errors: {} });
    const { rerender } = render(at(published(ownRecordingFixture(NO_YES))));
    await userEvent.click(screen.getByRole('button', { name: 'Tell the host' }));
    const dialog = await screen.findByRole('dialog', { name: DISAGREE.question });
    await userEvent.type(within(dialog).getByRole('textbox'), 'I walk by Ada');
    // The host took it back: for a member without a yes there is no such replay
    rerender(at(replayFixture({ state: 'planned' })));
    expect(within(dialog).getByRole('textbox')).toHaveValue('I walk by Ada');
    expect(dialog).toHaveTextContent(DISAGREE.offline);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Tell the host' }));
    expect(await within(dialog).findByText(message)).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await userEvent.click(
      within(await screen.findByRole('dialog', { name: 'Discard your text?' })).getByRole('button', { name: 'Discard' }),
    );
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Tell the host' })).toBeNull());
    await waitFor(() => expect(screen.getByRole('heading', { name: 'After the event' })).toHaveFocus());
  });

  it('asks a person who went out whether they are still in it, and no time without a film to watch', async () => {
    mount({ ...OUT, files_deleted: true, can_ask: true }, undefined, true);
    expect(screen.getByText(/You took yourself out/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /^Tell the host: ./ }));
    const dialog = await screen.findByRole('dialog', { name: DISAGREE.questionOut });
    expect(dialog).toHaveTextContent(DISAGREE.offline);
    expect(within(dialog).queryByRole('checkbox')).toBeNull();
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
    // The other event is as it was, and the question before the end of the account is about the replays of now
    expect(screen.getByRole('button', { name: 'Take me out: Weekly review' })).toBeInTheDocument();
    expect(reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['ownReplays'] }));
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
