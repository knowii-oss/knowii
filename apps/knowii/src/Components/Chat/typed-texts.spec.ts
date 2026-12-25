import { describe, expect, it, vi } from 'vitest';
import type { RoomPlace } from './typed-texts';
import { forgetTextsOfClosedSpaces, forgetTextsOfCommunity, forgetTypedTexts, textsOfRoom, typedText } from './typed-texts';

describe('typedText (#1582)', () => {
  it('tells its listeners each change, until they stop', () => {
    const text = typedText('Hello');
    const listener = vi.fn();
    const stop = text.subscribe(listener);

    text.set('Hello');
    expect(listener).not.toHaveBeenCalled();
    expect(text.changed()).toBe(false);

    text.set('Hello you');
    expect(listener).toHaveBeenCalledOnce();
    expect(text.get()).toBe('Hello you');
    expect(text.changed()).toBe(true);

    stop();
    text.set('Hello');
    expect(listener).toHaveBeenCalledOnce();
  });
});

const place = (roomCuid: string, communityCuid = 'garden', isSpace = true): RoomPlace => ({
  communityCuid,
  communitySlug: `the-${communityCuid}`,
  roomCuid,
  isSpace,
});

describe('textsOfRoom (#1582)', () => {
  it('has one text for the room and one for each thread, for one account', () => {
    textsOfRoom('ada', place('lounge')).field(null).set('A message');
    textsOfRoom('ada', place('lounge')).field('m1').set('A reply');

    expect(textsOfRoom('ada', place('lounge')).field(null).get()).toBe('A message');
    expect(textsOfRoom('ada', place('lounge')).field('m1').get()).toBe('A reply');
    expect(textsOfRoom('ada', place('lounge')).field('m2').get()).toBe('');
    expect(textsOfRoom('ada', place('plans')).field(null).get()).toBe('');
    expect(textsOfRoom('grace', place('lounge')).field(null).get()).toBe('');
    expect(textsOfRoom(null, place('lounge')).field(null).get()).toBe('');
  });

  it('starts an edit with what the member typed before, or with the text of now when they typed nothing', () => {
    const texts = textsOfRoom('ada', place('lounge'));
    texts.startEdit('m1', 'One');
    expect(texts.startEdit('m1', 'One, changed by a save elsewhere').get()).toBe('One, changed by a save elsewhere');

    texts.edit('m1')?.set('Two');
    expect(texts.startEdit('m1', 'One').get()).toBe('Two');
  });

  it('forgets the edit that ended, not a newer edit of the same message', () => {
    const texts = textsOfRoom('ada', place('lounge'));
    const old = texts.startEdit('m1', 'One');
    texts.endEdit('m1', old);
    expect(texts.edit('m1')).toBeNull();

    const next = texts.startEdit('m1', 'Two');
    texts.endEdit('m1', old);
    expect(texts.edit('m1')).toBe(next);
  });
});

describe('the texts that the tab forgets (#1582)', () => {
  const PLACES = [place('lounge'), place('plans'), place('ada-and-me', 'garden', false), place('books', 'library')];
  const left = () => PLACES.filter((room) => textsOfRoom('me', room).field(null).get() !== '').map((room) => room.roomCuid);

  it('are those of the spaces that closed, not of a conversation or of another community', () => {
    PLACES.forEach((room) => textsOfRoom('me', room).field(null).set('A message'));

    forgetTextsOfClosedSpaces('garden', new Set(['lounge']));

    expect(left()).toEqual(['lounge', 'ada-and-me', 'books']);
  });

  it('are those of a whole community, and all of them', () => {
    PLACES.forEach((room) => textsOfRoom('me', room).field(null).set('A message'));

    forgetTextsOfCommunity('the-garden');
    expect(left()).toEqual(['books']);

    forgetTypedTexts();
    expect(left()).toEqual([]);
  });
});
