import { useState } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, EventReplay as EventReplayData } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { replayFixture } from '@/test-utils/events';
import { badgesWith } from '@/test-utils/badges';
import { stubFilm } from '@/test-utils/film';
import { EventReplay } from './EventReplay';

const showToast = vi.fn();
vi.mock('@knowii/common', async (original) => ({
  ...(await original<object>()),
  useAppData: () => ({ showToast }),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'ada' } } } }),
}));

beforeAll(() => {
  // jsdom has no scrollIntoView: the title of the block takes the focus after an act
  Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
  vi.restoreAllMocks();
  showToast.mockClear();
});

const LINK = 'https://example.com/replay';
const PLAYER = {
  provider: 'youtube',
  id: 'dQw4w9WgXcQ',
  url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
  embed_url: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
} as const;

type Team = NonNullable<EventReplayData['team']>;
// Without a film of a recording: replayFixture adds the rest
const team = (changes: Partial<Team> = {}): Partial<Team> => ({
  state: null,
  url: null,
  video: null,
  film: null,
  version: 'v-nothing',
  members_told: false,
  ...changes,
});
const planned = { state: 'planned', planned_until: '2026-11-25T17:00:00.000000Z' } as const;
// The four cases of the block, as the server gives them after the end of an event that promised a replay
const missing = (changes: Partial<Team> = {}) => replayFixture({ ...planned, team: team(changes) });
const unpublished = (changes: Partial<Team> = {}) =>
  replayFixture({ ...planned, team: team({ state: 'ready', url: LINK, version: 'v-hidden', members_told: true, ...changes }) });
const published = (url: string = LINK) =>
  replayFixture({
    state: 'published',
    source: 'link',
    url,
    published_at: '2026-11-19T09:00:00.000000Z',
    team: team({ state: 'ready', url, version: `v-published ${url}`, members_told: true }),
  });
const none = () => replayFixture({ state: 'unavailable', team: team({ state: 'none', version: 'v-none' }) });

// A film of this server (#1937)
const FILM = { url: '/film?film=f1', download_url: '/film?film=f1&download=1', duration_ms: 3_720_000, size_bytes: 432_013_312 };
const film = (isPublished: boolean, changes: Partial<Team> = {}) =>
  replayFixture({
    ...(isPublished ? { state: 'published', source: 'recording', film: { url: FILM.url, duration_ms: FILM.duration_ms } } : planned),
    team: team({ state: 'ready', film: FILM, version: `v-film ${isPublished}`, members_told: true, ...changes }),
  });

const saved = (data: EventReplayData): ApiResult<EventReplayData> => ({ ok: true, message: 'Replay', data });
const refused = (message: string, errors: Record<string, string[]> = {}) => ({ ok: false, status: 400, message, errors }) as const;

/**
 * The block on a page that reads the event again after a change, as Show.tsx does: `after` is what the server then gives
 */
function mount(replay: EventReplayData, after: EventReplayData = replay, notYet: string | null = null) {
  const reload = vi.fn();
  // Another person changes the replay, and the live update brings it
  let changeElsewhere: (now: EventReplayData) => void = () => undefined;
  function Page() {
    const [shown, setShown] = useState(replay);
    changeElsewhere = setShown;
    return (
      <main>
        <h2>After the event</h2>
        <EventReplay
          ids={['c1', 's1', 'e1']}
          title="Weekly review"
          replay={shown}
          team={shown.team as Team}
          notYet={notYet}
          onChanged={() => {
            reload();
            setShown(after);
          }}
        />
      </main>
    );
  }
  return { ...render(<Page />), reload, changeElsewhere: (now: EventReplayData) => act(() => changeElsewhere(now)) };
}

const save = () => vi.spyOn(knowiiApiClient.communities.events.replay, 'save');
// A delete answers nothing: the block asks for the state of now
const remove = (now: EventReplayData = missing()) => {
  vi.spyOn(knowiiApiClient.communities.events.replay, 'get').mockResolvedValue(saved(now));
  return vi.spyOn(knowiiApiClient.communities.events.replay, 'remove').mockResolvedValue({ ok: true, message: '', data: undefined });
};
const button = (name: string) => screen.getByRole('button', { name });
const buttons = () => screen.getAllByRole('button').map((one) => one.textContent);
const title = () => screen.getByRole('heading', { level: 3 });
const field = () => screen.getByRole<HTMLInputElement>('textbox', { name: 'Replay link' });

/**
 * What a person who does not see the page gets after an act: the focus is in the block, on its title, which says the new state,
 * and a message says what happened
 */
const expectState = async (state: string, message: string) => {
  await waitFor(() => expect(title()).toHaveFocus());
  expect(title()).toHaveAccessibleName(`Replay: ${state}`);
  expect(showToast).toHaveBeenCalledExactlyOnceWith({ severity: 'success', summary: message });
};
const noViolation = async (container: Element) => {
  const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
  expect(results.violations.map((violation) => violation.id)).toEqual([]);
};

describe('the replay for the people who run the event (#1936)', () => {
  describe('what each case says and offers', () => {
    it.each([
      ['nothing yet', missing(), 'No replay yet', ['Publish the replay', 'There will be no replay']],
      ['nothing yet, and no promise', replayFixture({ team: team() }), 'No replay yet', ['Publish the replay']],
      ['a replay that is not published', unpublished(), 'Not published', ['Publish the replay', 'Change the link', 'Remove']],
      ['a published replay', published(), 'Published', ['Take back', 'Change the link', 'Remove']],
      ['no replay', none(), 'No replay', ['Undo']],
    ])('%s', async (_case, replay, state, acts) => {
      const { container } = mount(replay);

      expect(title()).toHaveAccessibleName(`Replay: ${state}`);
      // What the eyes read beside the title is what a screen reader says
      expect(badgesWith(state)).toHaveLength(1);
      expect(buttons()).toEqual(acts);
      await noViolation(container);
    });

    it('says what the members read, as long as they do not have the replay', () => {
      const { unmount } = mount(missing());
      expect(screen.getByText(/Members read: “The host plans a replay\./)).toHaveTextContent(
        'From 25 November on, they read that it is not available.',
      );
      unmount();
      const { unmount: again } = mount(replayFixture({ team: team() }));
      expect(screen.getByText(/Members read nothing about a replay\./)).toBeInTheDocument();
      again();
      const { unmount: last } = mount(none());
      expect(screen.getByText(/Members read: “The replay is not available for this session\.”/)).toBeInTheDocument();
      last();
      const { unmount: made } = mount(replayFixture({ state: 'again', team: team({ state: 'making', source: 'recording' }) }));
      expect(screen.getByText(/Members read: “We are making this replay again\./)).toBeInTheDocument();
      made();
      mount(published());
      expect(screen.getByText('Members who can see this event see it. Visitors do not.')).toBeInTheDocument();
      expect(screen.queryByText(/Members read/)).toBeNull();
    });

    it('says before a publication who sees it and who is told, once', () => {
      const { unmount } = mount(missing());
      const words = 'When you publish it, members see it at once. The members who answered Yes or Replay only are told, one time.';
      expect(screen.getByText(words)).toBeInTheDocument();
      expect(field()).toHaveAccessibleDescription(`Before you add a recording, make sure the people in it agreed. ${words}`);
      unmount();
      mount(unpublished());
      expect(button('Publish the replay')).toHaveAccessibleDescription(
        'When you publish it, members see it at once. They were told before, and nobody is told again.',
      );
      expect(screen.getByText(/Only the people who run this event see it\./)).toBeInTheDocument();
    });

    it('shows the replay that is not published to the team: a link, and the player of a video host', () => {
      const { unmount } = mount(unpublished());
      expect(screen.getByRole('link', { name: /Watch the replay/ })).toHaveAttribute('href', LINK);
      unmount();
      mount(unpublished({ url: PLAYER.url, video: PLAYER }));
      expect(button('Play the video: Weekly review')).toBeInTheDocument();
    });
  });

  describe('each act: one call, the focus on the title, and the new state announced', () => {
    it('"Publish the replay" publishes a new link', async () => {
      const call = save().mockResolvedValue(saved(published()));
      const { reload } = mount(missing(), published());

      await userEvent.type(field(), ` ${LINK} `);
      await userEvent.click(button('Publish the replay'));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { url: LINK, published: true, expected_version: 'v-nothing' });
      expect(reload).toHaveBeenCalledOnce();
      await expectState('Published', 'The replay is published.');
    });

    it('"Publish the replay" publishes the link that is there', async () => {
      const call = save().mockResolvedValue(saved(published()));
      mount(unpublished(), published());

      await userEvent.click(button('Publish the replay'));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { published: true, expected_version: 'v-hidden' });
      await expectState('Published', 'The replay is published.');
    });

    it('"Take back" keeps the link for the team', async () => {
      const call = save().mockResolvedValue(saved(unpublished()));
      mount(published(), unpublished());

      await userEvent.click(button('Take back'));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { published: false, expected_version: `v-published ${LINK}` });
      await expectState('Not published', 'Members do not see the replay any more. Its link stays here.');
      expect(screen.getByRole('link', { name: /Watch the replay/ })).toBeInTheDocument();
    });

    it('"Remove" asks first, and says that "Take back" keeps the link', async () => {
      const call = remove(missing({ members_told: true }));
      mount(published(), missing({ members_told: true }));

      await userEvent.click(button('Remove'));
      const dialog = await screen.findByRole('dialog', { name: 'Remove this replay?' });
      expect(within(dialog).getByText('The link goes. To hide the replay and keep its link, use “Take back”.')).toBeInTheDocument();
      expect(call).not.toHaveBeenCalled();
      await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', `v-published ${LINK}`);
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await expectState('No replay yet', 'The replay is removed.');
    });

    it('"There will be no replay", then "Undo"', async () => {
      const call = save().mockResolvedValue(saved(none()));
      const { unmount } = mount(missing(), none());
      await userEvent.click(button('There will be no replay'));
      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { state: 'none', expected_version: 'v-nothing' });
      await expectState('No replay', 'Saved. Members read that the replay is not available.');
      unmount();

      showToast.mockClear();
      const undo = remove();
      mount(none(), missing());
      await userEvent.click(button('Undo'));
      expect(undo).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', 'v-none');
      await expectState('No replay yet', 'Undone. You can add a replay.');
    });

    it.each([
      ['published', published(), 'Members see the new link at once. Nobody is told again.', 'Published', {}],
      // The request says it too: this person can have read that another one removed the replay, and a new link is published
      ['not published', unpublished(), 'Members see it only after you publish it.', 'Not published', { published: false }],
    ])('"Change the link" of a replay that is %s keeps it as it is', async (_case, replay, hint, state, extra) => {
      const call = save().mockResolvedValue(saved(replay));
      mount(replay);

      await userEvent.click(button('Change the link'));
      await waitFor(() => expect(field()).toHaveFocus());
      expect(field()).toHaveValue(LINK);
      expect(screen.getByText(hint)).toBeInTheDocument();
      expect(buttons()).toEqual(['Save the link', 'Cancel']);
      await userEvent.clear(field());
      await userEvent.type(field(), `${LINK}/2`);
      await userEvent.click(button('Save the link'));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', {
        url: `${LINK}/2`,
        ...extra,
        expected_version: replay.team?.version,
      });
      await expectState(state, 'The link is saved.');
    });

    it('"Cancel" of a change goes back to the block, and sends nothing', async () => {
      const call = save();
      mount(published());

      await userEvent.click(button('Change the link'));
      await userEvent.click(button('Cancel'));

      await waitFor(() => expect(title()).toHaveFocus());
      expect(buttons()).toEqual(['Take back', 'Change the link', 'Remove']);
      expect(call).not.toHaveBeenCalled();
      expect(showToast).not.toHaveBeenCalled();
    });
  });

  describe('the page brings the event later than the answer, or never', () => {
    // The page keeps the event of before: only the answer of the server says the new state
    const act = async (replay: EventReplayData, press: () => Promise<void>) => {
      const { reload } = mount(replay);
      await press();
      await waitFor(() => expect(title()).toHaveFocus());
      expect(reload).toHaveBeenCalledOnce();
    };

    it('the title says the new state when it takes the focus: a publication', async () => {
      save().mockResolvedValue(saved(published()));
      await act(missing(), async () => {
        await userEvent.type(field(), LINK);
        await userEvent.click(button('Publish the replay'));
      });
      expect(title()).toHaveAccessibleName('Replay: Published');
      expect(buttons()).toEqual(['Take back', 'Change the link', 'Remove']);
    });

    it('the title says the new state when it takes the focus: "Take back"', async () => {
      save().mockResolvedValue(saved(unpublished()));
      await act(published(), () => userEvent.click(button('Take back')));
      expect(title()).toHaveAccessibleName('Replay: Not published');
    });

    it('the title says the new state when it takes the focus: "Remove"', async () => {
      remove();
      await act(published(), async () => {
        await userEvent.click(button('Remove'));
        await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      });
      expect(title()).toHaveAccessibleName('Replay: No replay yet');
    });

    it('the event of the page counts again once it comes', async () => {
      save().mockResolvedValue(saved(unpublished()));
      // Another person published it again between the answer and the load
      mount(published(), published(`${LINK}/2`));
      await userEvent.click(button('Take back'));
      await waitFor(() => expect(title()).toHaveFocus());
      expect(title()).toHaveAccessibleName('Replay: Published');
      expect(screen.getByRole('link', { name: /Watch the replay/ })).toHaveAttribute('href', `${LINK}/2`);
    });
  });

  describe('a refusal', () => {
    it.each([
      ['no address', '', 'Paste the address of the replay'],
      ['another scheme', 'ftp://example.com/replay', 'Use an address that starts with http:// or https://'],
    ])('says it under the field before it sends anything: %s', async (_case, value, words) => {
      const call = save();
      const { container } = mount(missing());

      if (value !== '') {
        await userEvent.type(field(), value);
      }
      await userEvent.click(button('Publish the replay'));

      expect(screen.getByRole('alert')).toHaveTextContent(words);
      expect(field()).toHaveFocus();
      expect(field()).toBeInvalid();
      expect(field().getAttribute('aria-describedby')).toContain('replay-error');
      expect(call).not.toHaveBeenCalled();
      await noViolation(container);
    });

    it.each([
      ['of the field', refused('The provided data is invalid', { url: ['This address is not good.'] }), 'This address is not good.'],
      ['of the act', refused('Remove the replay first.'), 'Remove the replay first.'],
    ])('keeps the link and says the words of the server: %s', async (_case, result, words) => {
      save().mockResolvedValue(result);
      const { reload } = mount(missing());

      await userEvent.type(field(), LINK);
      await userEvent.click(button('Publish the replay'));

      expect(await screen.findByText(words)).toHaveAttribute('role', 'alert');
      expect(field()).toHaveValue(LINK);
      expect(field()).toHaveFocus();
      // The refusal can be about the event, which another person cancelled or moved: the page reads it again
      expect(reload).toHaveBeenCalledOnce();
      expect(showToast).not.toHaveBeenCalled();
    });

    it.each([400, 403, 404, 409, 422])('with the status %i can be about an old page: the page reads the event again', async (status) => {
      save().mockResolvedValue({ ok: false, status, message: 'Not now.', errors: {} });
      const { reload, unmount } = mount(published(), published());

      await userEvent.click(button('Take back'));

      expect(await screen.findByText('Not now.')).toHaveAttribute('role', 'alert');
      expect(reload).toHaveBeenCalledOnce();
      // The words are in the block, so the person does not read them again on the next page
      unmount();
      expect(showToast).not.toHaveBeenCalled();
    });

    it('without an answer of the server changes nothing on the page', async () => {
      save().mockResolvedValue({ ok: false, status: 0, message: 'Failed to save the replay.', errors: {} });
      const { reload } = mount(published());

      await userEvent.click(button('Take back'));

      expect(await screen.findByText('Failed to save the replay.')).toHaveAttribute('role', 'alert');
      expect(button('Take back')).toHaveFocus();
      expect(reload).not.toHaveBeenCalled();
    });

    it('that takes the block away with the event is a message of the page', async () => {
      save().mockResolvedValue(
        refused('The provided data is invalid', { published: ['Add the replay once the event is published and over.'] }),
      );
      function Page() {
        const [isThere, setIsThere] = useState(true);
        const replay = unpublished();
        return isThere ? (
          <EventReplay ids={['c1', 's1', 'e1']} title="A" replay={replay} team={replay.team as Team} onChanged={() => setIsThere(false)} />
        ) : null;
      }
      const { container } = render(<Page />);

      await userEvent.click(button('Publish the replay'));

      await waitFor(() => expect(container).toBeEmptyDOMElement());
      expect(showToast).toHaveBeenCalledExactlyOnceWith({
        severity: 'error',
        summary: 'Add the replay once the event is published and over.',
      });
    });

    it('of "Take back" stays in the block, with the words of the server and the focus on the button', async () => {
      save().mockResolvedValue(
        refused('The provided data is invalid', { published: ['Add the replay once the event is published and over.'] }),
      );
      mount(published());

      await userEvent.click(button('Take back'));

      expect(await screen.findByText('Add the replay once the event is published and over.')).toHaveAttribute('role', 'alert');
      expect(button('Take back')).toHaveFocus();
    });

    it('of "There will be no replay" is not an error of the field, and the focus stays on the button', async () => {
      save().mockResolvedValue(refused('Remove the replay first.'));
      const { container } = mount(missing());

      await userEvent.click(button('There will be no replay'));

      expect(await screen.findByText('Remove the replay first.')).toHaveAttribute('role', 'alert');
      expect(field()).toBeValid();
      expect(field().getAttribute('aria-describedby')).not.toContain('replay-error');
      expect(button('There will be no replay')).toHaveFocus();
      await noViolation(container);
    });

    it('of "Remove" stays in the dialog', async () => {
      vi.spyOn(knowiiApiClient.communities.events.replay, 'remove').mockResolvedValue(refused('Failed to remove the replay.'));
      mount(published());

      await userEvent.click(button('Remove'));
      const dialog = await screen.findByRole('dialog');
      await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

      expect(await within(dialog).findByText('Failed to remove the replay.')).toBeInTheDocument();
      expect(showToast).not.toHaveBeenCalled();
    });
  });

  describe('another person changed the replay', () => {
    const WORDS = 'The replay was changed in another place, and nothing was saved.';
    const NOTE = 'The replay was changed in another place. This is how it is now.';
    // The server answers with the replay of now (409)
    const conflict = (current: EventReplayData) => ({ ok: false, status: 409, message: WORDS, errors: {}, current }) as const;
    const note = () => screen.getAllByRole('status').map((one) => one.textContent);

    it.each([
      ['"Undo"', none(), 'Undo', published(), 'Published', ['Take back', 'Change the link', 'Remove']],
      ['"Take back"', published(), 'Take back', missing(), 'No replay yet', ['Publish the replay', 'There will be no replay']],
      [
        '"There will be no replay"',
        missing(),
        'There will be no replay',
        published(),
        'Published',
        ['Take back', 'Change the link', 'Remove'],
      ],
      ['"Publish the replay"', unpublished(), 'Publish the replay', none(), 'No replay', ['Undo']],
    ])('%s on an old page is refused, and the block shows the replay of now', async (_case, seen, press, now, state, acts) => {
      save().mockResolvedValue(conflict(now));
      const undo = vi.spyOn(knowiiApiClient.communities.events.replay, 'remove').mockResolvedValue(conflict(now));
      // The page keeps the event of before: the answer is enough
      const { container, reload } = mount(seen);

      await userEvent.click(button(press));

      expect(await screen.findByText(WORDS)).toHaveAttribute('role', 'alert');
      expect(title()).toHaveAccessibleName(`Replay: ${state}`);
      // What the eyes read beside the title is what a screen reader says
      expect(badgesWith(state)).toHaveLength(1);
      expect(buttons()).toEqual(acts);
      // The button is gone: the title has the focus, and never the page
      await waitFor(() => expect(title()).toHaveFocus());
      expect(reload).toHaveBeenCalledOnce();
      expect(showToast).not.toHaveBeenCalled();
      expect(undo).toHaveBeenCalledTimes(press === 'Undo' ? 1 : 0);
      // Said once
      expect(note()).toEqual(['']);
      await noViolation(container);
    });

    it('a film that comes by itself was not changed in another place, and one that somebody takes away was (#1939)', () => {
      const { changeElsewhere } = mount(missing(), missing());
      const on = (state: 'waiting' | 'making' | 'failed') => missing({ state, version: `v-${state}` });
      // A film that is there, and one that will not come, are said once (#1940). The rest is quiet
      for (const [now, said] of [
        [on('waiting'), ''],
        [on('making'), ''],
        [on('waiting'), ''],
        [on('failed'), 'The replay could not be made.'],
        [on('making'), ''],
        [film(false), 'The replay is ready to check.'],
      ] as const) {
        changeElsewhere(now);
        expect(note()).toEqual([said]);
      }
      expect(title()).toHaveAccessibleName('Replay: Not published');
      changeElsewhere(film(true));
      expect(note()).toEqual([NOTE]);

      changeElsewhere(on('waiting'));
      expect(note()).toEqual(['']);
      changeElsewhere(missing());
      expect(note()).toEqual([NOTE]);
    });

    it('the next act names the replay that the refusal showed', async () => {
      const call = save().mockResolvedValueOnce(conflict(unpublished())).mockResolvedValueOnce(saved(published()));
      mount(missing(), unpublished());

      await userEvent.type(field(), `${LINK}/mine`);
      await userEvent.click(button('Publish the replay'));
      await screen.findByText(WORDS);
      await userEvent.click(button('Publish the replay'));

      await waitFor(() => expect(call).toHaveBeenLastCalledWith('c1', 's1', 'e1', { published: true, expected_version: 'v-hidden' }));
    });

    it('the question "Remove this replay?" is about the replay of the moment it opened', async () => {
      const call = vi.spyOn(knowiiApiClient.communities.events.replay, 'remove').mockResolvedValue(conflict(published(`${LINK}/2`)));
      const { changeElsewhere } = mount(published(), published(`${LINK}/2`));

      await userEvent.click(button('Remove'));
      const dialog = await screen.findByRole('dialog');
      changeElsewhere(published(`${LINK}/2`));
      await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', `v-published ${LINK}`);
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(screen.getByText(WORDS)).toHaveAttribute('role', 'alert');
      await waitFor(() => expect(title()).toHaveFocus());
      expect(screen.getByRole('link', { name: /Watch the replay/ })).toHaveAttribute('href', `${LINK}/2`);
    });

    it.each([
      ['a publication', published(), 'Published'],
      ['"There will be no replay"', none(), 'No replay'],
    ])(
      'while this person types a link: %s takes the form away, the title takes the focus, and the link stays',
      async (_case, now, state) => {
        const { changeElsewhere } = mount(missing());
        expect(note()).toEqual(['']);
        await userEvent.type(field(), `${LINK}/mine`);

        changeElsewhere(now);

        expect(title()).toHaveFocus();
        expect(title()).toHaveAccessibleName(`Replay: ${state}`);
        expect(note()).toEqual([NOTE]);

        changeElsewhere(missing());
        expect(field()).toHaveValue(`${LINK}/mine`);
      },
    );

    it('"Change the link" then offers the link that this person typed', async () => {
      const { changeElsewhere } = mount(missing());
      await userEvent.type(field(), `${LINK}/mine`);
      changeElsewhere(published());

      await userEvent.click(button('Change the link'));

      expect(field()).toHaveValue(`${LINK}/mine`);
      // "Cancel" forgets it
      await userEvent.click(button('Cancel'));
      await userEvent.click(button('Change the link'));
      expect(field()).toHaveValue(LINK);
    });

    it('"Undo" of "There will be no replay" keeps the link that this person typed before', async () => {
      const { changeElsewhere } = mount(missing(), missing());
      await userEvent.type(field(), `${LINK}/mine`);
      changeElsewhere(none());
      remove();

      await userEvent.click(button('Undo'));

      await expectState('No replay yet', 'Undone. You can add a replay.');
      expect(field()).toHaveValue(`${LINK}/mine`);
    });

    it('the own "There will be no replay" and its "Undo" keep the typed link too', async () => {
      save().mockResolvedValue(saved(none()));
      const { changeElsewhere } = mount(missing(), none());
      await userEvent.type(field(), `${LINK}/mine`);
      await userEvent.click(button('There will be no replay'));
      await waitFor(() => expect(title()).toHaveAccessibleName('Replay: No replay'));
      remove();

      await userEvent.click(button('Undo'));
      changeElsewhere(missing());

      expect(field()).toHaveValue(`${LINK}/mine`);
    });

    it('a link that was sent leaves the field: the next form starts empty', async () => {
      save().mockResolvedValue(saved(published(`${LINK}/mine`)));
      const { changeElsewhere } = mount(missing(), published(`${LINK}/mine`));
      await userEvent.type(field(), `${LINK}/mine`);
      await userEvent.click(button('Publish the replay'));
      await waitFor(() => expect(title()).toHaveAccessibleName('Replay: Published'));

      changeElsewhere(missing());

      expect(field()).toHaveValue('');
    });

    it('does not move the focus of a person who is somewhere else, or whose control stays', async () => {
      const { changeElsewhere } = mount(missing());
      changeElsewhere(unpublished());
      expect(document.body).toHaveFocus();
      expect(note()).toEqual([NOTE]);

      button('Remove').focus();
      changeElsewhere(published());
      expect(button('Remove')).toHaveFocus();
    });

    it('one sentence at a time: a refusal takes the place of the note, and the next change takes the refusal away', async () => {
      save().mockResolvedValue(conflict(unpublished()));
      const { changeElsewhere } = mount(published(), unpublished());

      changeElsewhere(published(`${LINK}/2`));
      expect(note()).toEqual([NOTE]);
      await userEvent.click(button('Take back'));
      expect(await screen.findByText(WORDS)).toHaveAttribute('role', 'alert');
      expect(note()).toEqual(['']);

      changeElsewhere(none());
      expect(screen.queryByText(WORDS)).toBeNull();
      expect(note()).toEqual([NOTE]);
    });

    it('an own act takes the note away', async () => {
      save().mockResolvedValue(saved(published()));
      const { changeElsewhere } = mount(missing(), published());
      changeElsewhere(unpublished());
      expect(note()).toEqual([NOTE]);

      await userEvent.click(button('Publish the replay'));

      await expectState('Published', 'The replay is published.');
      expect(note()).toEqual(['']);
    });

    it('says nothing after an act of this person, also when nobody could say what is there now', async () => {
      vi.spyOn(knowiiApiClient.communities.events.replay, 'get').mockResolvedValue(refused('Failed to load the replay.'));
      vi.spyOn(knowiiApiClient.communities.events.replay, 'remove').mockResolvedValue({ ok: true, message: '', data: undefined });
      const { changeElsewhere } = mount(none(), missing());

      await userEvent.click(button('Undo'));

      await expectState('No replay yet', 'Undone. You can add a replay.');
      expect(note()).toEqual(['']);
      // The next change is of another person again
      changeElsewhere(published());
      expect(note()).toEqual([NOTE]);
    });
  });

  it('sends one call for two presses', async () => {
    let answer: (result: ApiResult<EventReplayData>) => void = () => undefined;
    const call = save().mockImplementation(() => new Promise((resolve) => (answer = resolve)));
    mount(published(), unpublished());

    await userEvent.click(button('Take back'));
    await userEvent.click(screen.getByRole('button', { name: /Take back/ }));
    expect(call).toHaveBeenCalledOnce();
    await act(async () => answer(saved(unpublished())));

    await expectState('Not published', 'Members do not see the replay any more. Its link stays here.');
  });

  describe('a film of this server (#1937)', () => {
    beforeEach(() => {
      stubFilm(3720);
    });

    it('is checked by the people who run the event before the members have it, with its length, its size and its file', async () => {
      const { container } = mount(film(false));

      expect(title()).toHaveAccessibleName('Replay: Not published');
      // Who reads what is said once: by what the members read
      expect(screen.getByText(/^The replay is ready to check\. Members read/)).toBeInTheDocument();
      expect(screen.getByRole('figure', { name: 'Film: Weekly review' })).toBeInTheDocument();
      expect(screen.getByText('Film, 1 h 2 min, 412 MB')).toBeInTheDocument();
      const download = screen.getByRole('link', { name: 'Download the film' });
      expect(download).toHaveAttribute('href', FILM.download_url);
      expect(download).toHaveAttribute('download');
      expect(button('Publish the replay')).toBeInTheDocument();
      expect(button('Delete the replay')).toBeInTheDocument();
      // A link does not take the place of a film
      expect(screen.queryByRole('button', { name: 'Change the link' })).toBeNull();
      await noViolation(container);
    });

    it('is published and taken back, and stays there', async () => {
      const send = save().mockResolvedValue(saved(film(true)));
      const { unmount } = mount(film(false), film(true));
      await userEvent.click(button('Publish the replay'));
      await expectState('Published', 'The replay is published.');
      expect(send).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { published: true, expected_version: 'v-film false' });
      unmount();

      showToast.mockClear();
      send.mockResolvedValue(saved(film(false)));
      mount(film(true), film(false));
      await userEvent.click(button('Take back'));
      await expectState('Not published', 'Members do not see the replay any more. The film stays here.');
      expect(screen.getByRole('figure', { name: 'Film: Weekly review' })).toBeInTheDocument();
    });

    it.each([
      [
        true,
        'The film goes for good (1 h 2 min, 412 MB), and members can no longer watch it. This cannot be undone. To hide it and keep the film, use “Take back”.',
      ],
      [false, 'The film goes for good (1 h 2 min, 412 MB). Members do not see it now. This cannot be undone.'],
    ])('is deleted after a question that says what goes (published: %s)', async (isPublished, words) => {
      const send = remove();
      mount(film(isPublished), missing());
      await userEvent.click(button('Delete the replay'));
      const dialog = await screen.findByRole('dialog', { name: 'Delete this replay?' });
      expect(dialog).toHaveAccessibleDescription(words);
      expect(send).not.toHaveBeenCalled();

      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete the replay' }));
      await expectState('No replay yet', 'The replay is deleted.');
      expect(send).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', `v-film ${isPublished}`);
    });

    it('says its size alone when nobody knows its length', () => {
      mount(film(false, { film: { ...FILM, duration_ms: null } }));

      expect(screen.getByText('Film, 412 MB')).toBeInTheDocument();
    });

    it('an upload says so, and what the members read', async () => {
      const { container } = mount(missing({ state: 'uploading' }));

      expect(title()).toHaveAccessibleName('Replay: Uploading');
      expect(screen.getByText('The film of the replay is being uploaded.')).toBeInTheDocument();
      expect(screen.getByText(/^Members read:/)).toBeInTheDocument();
      expect(screen.queryByRole('button')).toBeNull();
      expect(screen.queryByRole('figure')).toBeNull();
      await noViolation(container);
    });

    it.each([
      ['another film is there', saved(film(false, { film: { ...FILM, url: '/film?film=f2' } })), true],
      ['the person lost the access', { ok: false, status: 403, message: 'Forbidden', errors: {} } as const, true],
      ['the event closed to this person', { ok: false, status: 404, message: 'Not found', errors: {} } as const, true],
      ['the server does not answer', { ok: false, status: 0, message: 'offline', errors: {} } as const, false],
      ['the film is there', saved(film(false)), false],
    ])('"Try again" asks for the replay of now: %s', async (_case, now, isGone) => {
      const player = stubFilm(3720);
      vi.spyOn(knowiiApiClient.communities.events.replay, 'get').mockResolvedValue(now);
      const { reload } = mount(film(false));
      fireEvent.error(player.video());
      await userEvent.click(button('Try again'));

      await waitFor(() => expect(isGone ? reload : player.load).toHaveBeenCalledOnce());
      expect(isGone ? player.load : reload).not.toHaveBeenCalled();
    });
  });
});
