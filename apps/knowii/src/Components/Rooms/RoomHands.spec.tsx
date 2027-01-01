import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import { knowiiApiClient } from '@knowii/common';
import { EVENT_END } from '@/test-utils/events';
import { FalseMediaDevices } from '@/test-utils/false-devices';
import { refused } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { CHAT_IDS, ROOM_TIMES, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import { RoomFrame } from './RoomFrame';

vi.mock('@inertiajs/react', () => ({ router: { on: vi.fn() } }));

let world: RoomWorld;
let stop: () => void;
const { room: calls } = knowiiApiClient.communities.events;
const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const controls = () => within(screen.getByRole('group', { name: 'Your controls' }));
const press = async (button: HTMLElement) => {
  fireEvent.click(button);
  await passes(50);
};
const pressHand = (isUp: boolean) => press(controls().getByRole('button', { name: isUp ? 'Raise hand' : 'Lower hand' }));
const raises = async (...cuids: string[]) => {
  cuids.forEach((cuid) => world.api.hand(cuid, true));
  await passes(50);
};
const said = (words: string | RegExp) => screen.queryAllByRole('status').some((one) => within(one).queryByText(words) !== null);
const picture = (name: string) =>
  within(screen.getByRole('list', { name: 'Who is here' }))
    .getByText(name)
    .closest('li');
const openPeople = async () => {
  await press(screen.getByRole('button', { name: /^\d people/ }));
  return within(screen.getByRole('dialog', { name: /^Who is here/ }));
};
const speaks = async (ms: number) => {
  world.api.connection.is({ speaking: true });
  await passes(ms);
  world.api.connection.is({ speaking: false });
  await passes();
};
const asks = () => screen.queryByText('You spoke, and your hand is still up.');

async function goIn(canModerate = false) {
  world.api.room = { ...world.api.room, can_moderate: canModerate, can_run: canModerate };
  for (const cuid of ['u2', 'u3', 'u4']) {
    await world.api.comesIn(cuid);
  }
  stop = world.session.start(ROOM_TIMES);
  await passes();
  world.session.toDoor();
  await show(
    <RoomFrame
      chatIds={CHAT_IDS}
      session={world.session}
      title="Review of the week"
      when=""
      endsAt={EVENT_END}
      me={me}
      hostName="Ben Host"
    />,
  );
  await press(screen.getByRole('button', { name: 'Join' }));
  await passes(100);
}

beforeEach(() => {
  world = startRoomWorld();
  world.api.openRoom();
});
afterEach(async () => {
  stop();
  await passes();
  endRoomWorld();
});

describe('the raised hand of this person (#1935)', () => {
  it('goes up and down with one press, and everybody sees it when our server did it', async () => {
    await goIn();
    await raises('u3');
    expect(picture('Cem Aksoy')).toHaveTextContent('Cem Aksoy, microphone off, hand raised');
    await pressHand(true);
    expect(said('Your hand is up. You are number 2.')).toBe(true);
    expect(picture('You')).toHaveTextContent('hand raised');
    expect(
      world.api.others
        .get('u2')
        ?.getState()
        .people.filter((one) => one.hand !== null),
    ).toHaveLength(2);

    // The hand of somebody who asked first can come to the page later: the line has the number that the host sees
    world.api.hands.set('u4', 1);
    world.api.hand('u4', true);
    await passes(50);
    expect(said('Your hand is up. You are number 3.')).toBe(true);
    // Not over the line about something else
    act(() => world.session.say('Another thing'));
    world.api.hand('u4', false);
    await passes(50);
    expect(said('Another thing')).toBe(true);

    await pressHand(false);
    expect(said('Your hand is down.')).toBe(true);
    expect(picture('You')).not.toHaveTextContent('hand raised');
    world.api.hand('u3', false);
    await pressHand(true);
    expect(said('Your hand is up. You are the first.')).toBe(true);
  });

  it('says that the team lowered it, and says a refusal', async () => {
    await goIn();
    await pressHand(true);
    world.api.hand('u1', false);
    await passes(50);
    expect(said('The team lowered your hand.')).toBe(true);

    world.api.next.setHand = [refused(503, 'The rooms do not answer at the moment. Try again.')];
    await pressHand(true);
    expect(said('The rooms do not answer at the moment. Try again.')).toBe(true);
    // The name of the button is what a person reads on it
    expect(controls().getByRole('button', { name: 'Raise hand' })).toHaveTextContent('Raise hand');
    // The next change comes from the team again, and not from the press that failed
    await pressHand(true);
    world.api.next.setHand = [refused(503)];
    await pressHand(false);
    world.api.hand('u1', false);
    await passes(50);
    expect(said('The team lowered your hand.')).toBe(true);
  });

  it.each([
    [true, 'You are connected again. Your microphone is off.'],
    [false, 'You are connected again. Your microphone is off. The team lowered your hand.'],
  ])('comes back after a lost connection when it is still up: %s', async (isUp, words) => {
    await goIn();
    await pressHand(true);
    world.api.isOffline = true;
    world.api.connection.end('lost');
    await passes(100);
    expect(picture('You')).toHaveTextContent('hand raised');
    vi.mocked(calls.setHand).mockClear();
    await pressHand(false);
    expect(calls.setHand).not.toHaveBeenCalled();
    if (!isUp) world.api.hands.delete('u1');
    world.api.isOffline = false;
    for (let tries = 0; tries < 20 && !said(words); tries += 1) await passes(250);
    expect(said(words)).toBe(true);
    expect(controls().getByRole('button', { name: isUp ? 'Lower hand' : 'Raise hand' })).toBeVisible();
  });

  it('asks a person who spoke with the hand up, one time and in a pause', async () => {
    await goIn();
    await speaks(9000);
    await pressHand(true);
    // "Yes", four times: with a pause between them it is no speech
    for (let yes = 0; yes < 4; yes += 1) {
      await speaks(2000);
      await passes(4000);
    }
    expect(asks()).toBeNull();
    await speaks(4800);
    await passes(2500);
    await speaks(500);
    expect(asks()).toBeNull();
    await passes(3100);
    expect(asks()).toBeVisible();
    // Nothing takes the hand away, and the question goes by itself. The focus stays in the room
    const [answer] = screen.getAllByRole('button', { name: 'Lower hand' });
    answer?.focus();
    await passes(20_000);
    expect(asks()).toBeNull();
    expect(screen.getByRole('heading', { name: 'Review of the week' })).toHaveFocus();
    await speaks(9000);
    await passes(4000);
    expect(asks()).toBeNull();

    // The next hand is another one
    await pressHand(false);
    await pressHand(true);
    await speaks(6000);
    await passes(3100);
    expect(asks()).toBeVisible();
    await press(screen.getAllByRole('button', { name: 'Lower hand' })[0] as HTMLElement);
    expect(asks()).toBeNull();
    expect(said('Your hand is down.')).toBe(true);
  });
});

describe('the raised hands of the others (#1935)', () => {
  it('stand in their order for the people who moderate, who lower one', async () => {
    await goIn(true);
    await raises('u4', 'u2', 'u3');
    expect(screen.getByRole('button', { name: /^4 people\s*, 3 raised hands$/ })).toBeVisible();
    const people = await openPeople();
    const line = within(people.getByRole('region', { name: '3 raised hands' }));
    expect(line.getAllByRole('listitem').map((one) => one.textContent)).toEqual([
      '1. Dana RuizLower',
      '2. Ben HostLower',
      '3. Cem AksoyLower',
    ]);
    expect(people.getByText(/hand raised, number 3/)).toHaveTextContent('Microphone off, hand raised, number 3');
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);

    const lower = line.getByRole('button', { name: 'Lower the hand of Dana Ruiz' });
    lower.focus();
    await press(lower);
    expect(calls.turnOff).toHaveBeenCalledWith('c1', 's1', 'e1', 'u4', 'hand');
    expect(people.getByText('The hand of Dana Ruiz is down.')).toBeVisible();
    expect(people.getByRole('heading', { name: '2 raised hands' })).toHaveFocus();
  });

  it('go down together, and one that the person did not see yet stays up', async () => {
    await goIn(true);
    await raises('u4', 'u2');
    const people = await openPeople();
    vi.mocked(calls.lowerHands).mockImplementationOnce(async (_community, _space, _event, until) => {
      world.api.hand('u3', true);
      return calls.lowerHands('c1', 's1', 'e1', until);
    });
    const all = people.getByRole('button', { name: 'Lower all hands' });
    all.focus();
    await press(all);
    expect(people.getByRole('region', { name: '1 raised hand' })).toHaveTextContent('1. Cem Aksoy');
    expect(people.getByRole('heading', { name: '1 raised hand' })).toHaveFocus();
    expect(people.queryByRole('button', { name: 'Lower all hands' })).toBeNull();
    const last = people.getByRole('button', { name: 'Lower the hand of Cem Aksoy' });
    last.focus();
    await press(last);
    expect(people.queryByRole('region')).toBeNull();
    expect(people.getByRole('list', { name: 'Who is here' })).toHaveFocus();
  });

  it.each(['Lower the hand of Ada Lovelace (you)', 'Lower all hands'])('can have the own one between them: %s', async (name) => {
    await goIn(true);
    await raises('u4');
    await pressHand(true);
    const people = await openPeople();
    await press(people.getByRole('button', { name }));
    expect(screen.getByText('Your hand is down.')).toBeInTheDocument();
    // The next one is lowered by somebody else
    await raises('u1');
    world.api.hand('u1', false);
    await passes(50);
    expect(screen.getByText('The team lowered your hand.')).toBeInTheDocument();
  });

  it('are in the list of a member too, who lowers none', async () => {
    await goIn();
    await raises('u4', 'u2');
    expect(screen.getByRole('button', { name: '4 people' })).toBeVisible();
    const people = await openPeople();
    expect(people.getByText(/hand raised, number 1/)).toBeVisible();
    expect(people.queryByRole('region')).toBeNull();
    expect(people.queryByRole('button', { name: /^Lower/ })).toBeNull();
  });

  it('are counted for the people whose picture is not shown', async () => {
    await goIn();
    for (const cuid of ['u5', 'u6', 'u7', 'u8']) {
      await world.api.comesIn(cuid);
    }
    await raises('u2', 'u8');
    expect(screen.getByRole('button', { name: 'and 2 more: show the list of the people, 1 raised hand' })).toBeVisible();
  });

  it('are said to a screen reader now and then, by the choice of the person', async () => {
    await goIn();
    await raises('u4');
    await passes(1500);
    expect(said(/raised a hand/)).toBe(false);
    // Two seconds after the first one, also when another one comes meanwhile
    await raises('u2');
    await passes(600);
    expect(said('2 people raised a hand.')).toBe(true);
    // The own one has its own words, and the next one waits
    await pressHand(true);
    await raises('u3');
    await passes(27_000);
    expect(said('Cem Aksoy raised a hand.')).toBe(false);
    await passes(3500);
    expect(said('Cem Aksoy raised a hand.')).toBe(true);

    const choose = async (words: string) => {
      await press(controls().getByRole('button', { name: 'More' }));
      await press(screen.getByRole('button', { name: /^What my screen reader says about new messages and raised hands/ }));
      await press(screen.getByRole('option', { name: words }));
      await press(within(screen.getByRole('dialog', { name: 'Settings' })).getByRole('button', { name: 'Close' }));
      await passes(500);
    };
    await choose('Each of them');
    world.api.hand('u4', false);
    await raises('u4');
    await passes(2100);
    expect(said('Dana Ruiz raised a hand.')).toBe(true);
    await choose('Nothing');
    expect(said(/raised a hand/)).toBe(false);
    world.api.hand('u2', false);
    await raises('u2');
    await passes(40_000);
    expect(said(/raised a hand/)).toBe(false);
  });

  it.each([true, false])('are in the card of a person who shares a screen. They moderate: %s', async (canModerate) => {
    new FalseMediaDevices().install();
    await goIn(canModerate);
    await world.api.comesIn('u5');
    await press(controls().getByRole('button', { name: 'Share screen' }));
    const card = within(screen.getByRole('region', { name: 'You share your screen' }));
    expect(card.queryByText(/raised hand/)).toBeNull();
    await raises('u5', 'u4', 'u3', 'u2');
    const hands = within(card.getByRole('region', { name: '4 raised hands' }));
    expect(hands.getAllByRole('listitem').map((one) => one.textContent)).toEqual(
      ['1. Eli Stone', '2. Dana Ruiz', '3. Cem Aksoy'].map((one) => one + (canModerate ? 'Lower' : '')),
    );
    expect(hands.getByText('and 1 more')).toBeVisible();
    if (canModerate) {
      await press(hands.getByRole('button', { name: 'Lower the hand of Eli Stone' }));
      expect(said('The hand of Eli Stone is down.')).toBe(true);
    }
    expect(hands.queryAllByRole('button', { name: /^Lower/ })).toHaveLength(canModerate ? 4 : 0);
  });
});
