import { useState } from 'react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, EventReplay as EventReplayData } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { replayFixture } from '@/test-utils/events';
import { EventReplay } from './EventReplay';

const showToast = vi.fn();
vi.mock('@knowii/common', async (original) => ({ ...(await original<object>()), useAppData: () => ({ showToast }) }));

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
const team = (changes: Partial<Team> = {}): Team => ({ state: null, url: null, video: null, members_told: false, ...changes });
const planned = { state: 'planned', planned_until: '2026-11-25T17:00:00.000000Z' } as const;
// The four cases of the block, as the server gives them after the end of an event that promised a replay
const missing = (changes: Partial<Team> = {}) => replayFixture({ ...planned, team: team(changes) });
const unpublished = (changes: Partial<Team> = {}) =>
  replayFixture({ ...planned, team: team({ state: 'ready', url: LINK, members_told: true, ...changes }) });
const published = (url: string = LINK) =>
  replayFixture({
    state: 'published',
    source: 'link',
    url,
    published_at: '2026-11-19T09:00:00.000000Z',
    team: team({ state: 'ready', url, members_told: true }),
  });
const none = () => replayFixture({ state: 'unavailable', team: team({ state: 'none' }) });

const saved = (data: EventReplayData): ApiResult<EventReplayData> => ({ ok: true, message: 'Replay', data });
const refused = (message: string, errors: Record<string, string[]> = {}) => ({ ok: false, status: 400, message, errors }) as const;

/**
 * The block on a page that reads the event again after a change, as Show.tsx does: `after` is what the server then gives
 */
function mount(replay: EventReplayData, after: EventReplayData = replay) {
  const reload = vi.fn();
  function Page() {
    const [shown, setShown] = useState(replay);
    return (
      <main>
        <h2>After the event</h2>
        <EventReplay
          ids={['c1', 's1', 'e1']}
          title="Weekly review"
          replay={shown}
          team={shown.team as Team}
          onChanged={() => {
            reload();
            setShown(after);
          }}
        />
      </main>
    );
  }
  return { ...render(<Page />), reload };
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

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { url: LINK, published: true });
      expect(reload).toHaveBeenCalledOnce();
      await expectState('Published', 'The replay is published.');
    });

    it('"Publish the replay" publishes the link that is there', async () => {
      const call = save().mockResolvedValue(saved(published()));
      mount(unpublished(), published());

      await userEvent.click(button('Publish the replay'));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { published: true });
      await expectState('Published', 'The replay is published.');
    });

    it('"Take back" keeps the link for the team', async () => {
      const call = save().mockResolvedValue(saved(unpublished()));
      mount(published(), unpublished());

      await userEvent.click(button('Take back'));

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { published: false });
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

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1');
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await expectState('No replay yet', 'The replay is removed.');
    });

    it('"There will be no replay", then "Undo"', async () => {
      const call = save().mockResolvedValue(saved(none()));
      const { unmount } = mount(missing(), none());
      await userEvent.click(button('There will be no replay'));
      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { state: 'none' });
      await expectState('No replay', 'Saved. Members read that the replay is not available.');
      unmount();

      showToast.mockClear();
      const undo = remove();
      mount(none(), missing());
      await userEvent.click(button('Undo'));
      expect(undo).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1');
      await expectState('No replay yet', 'Undone. You can add a replay.');
    });

    it.each([
      ['published', published(), 'Members see the new link at once. Nobody is told again.', 'Published', {}],
      // The request says it too: another person can have removed the replay meanwhile, and a new link is published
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

      expect(call).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'e1', { url: `${LINK}/2`, ...extra });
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
      expect(reload).not.toHaveBeenCalled();
      expect(showToast).not.toHaveBeenCalled();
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
});
