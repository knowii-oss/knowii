import { describe, expect, it, vi } from 'vitest';
import type { TextPlace } from './typed-texts';
import { forgetTextsOfClosedSpaces, forgetTextsOfCommunity, forgetTypedTexts, textsOf, typedText } from './typed-texts';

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

  it('goes back to its start', () => {
    const text = typedText('@ada ');
    const listener = vi.fn();
    text.set('@ada I agree');
    text.subscribe(listener);
    text.reset();
    expect(text.get()).toBe('@ada ');
    expect(text.changed()).toBe(false);
    expect(listener).toHaveBeenCalledOnce();
  });

  it.each([
    ['a field that is empty again', '', ' '],
    ['a reply with the name only', '@ada ', '@ada'],
  ])('has another key after %s, and keeps it when a word changes or when the words are on their way (#1981)', (_name, start, empty) => {
    const text = typedText(start);
    const { key } = text;
    text.set(`${start}yes`);
    text.set(`${start}yes, and more`);
    text.reset();
    expect(text.key).toBe(key);

    text.set(empty);
    expect(text.key).not.toBe(key);
  });
});

const place = (cuid: string, communityCuid = 'garden', spaceCuid: string | null = cuid): TextPlace => ({
  communityCuid,
  communitySlug: `the-${communityCuid}`,
  cuid,
  spaceCuid,
});

describe('textsOf (#1582)', () => {
  it('has one text for the room and one for each thread, for one account', () => {
    textsOf('ada', place('lounge')).field(null).set('A message');
    textsOf('ada', place('lounge')).field('m1').set('A reply');

    expect(textsOf('ada', place('lounge')).field(null).get()).toBe('A message');
    expect(textsOf('ada', place('lounge')).field('m1').get()).toBe('A reply');
    expect(textsOf('ada', place('lounge')).field('m2').get()).toBe('');
    expect(textsOf('ada', place('plans')).field(null).get()).toBe('');
    expect(textsOf('grace', place('lounge')).field(null).get()).toBe('');
    expect(textsOf(null, place('lounge')).field(null).get()).toBe('');
  });

  it('starts an edit with what the member typed before, or with the text of now when they typed nothing', () => {
    const texts = textsOf('ada', place('lounge'));
    texts.startEdit('m1', 'One');
    expect(texts.startEdit('m1', 'One, changed by a save elsewhere').get()).toBe('One, changed by a save elsewhere');

    texts.edit('m1')?.set('Two');
    expect(texts.startEdit('m1', 'One').get()).toBe('Two');
  });

  it('forgets the edit that ended, not a newer edit of the same message', () => {
    const texts = textsOf('ada', place('lounge'));
    const old = texts.startEdit('m1', 'One');
    texts.endEdit('m1', old);
    expect(texts.edit('m1')).toBeNull();

    const next = texts.startEdit('m1', 'Two');
    texts.endEdit('m1', old);
    expect(texts.edit('m1')).toBe(next);
  });

  it('keeps one text while its start is the same: words that come back after a refusal find the field that is open again (#1589)', () => {
    const texts = textsOf('ada', place('post', 'garden', 'lounge'));
    const first = texts.startReply('c1', '@ada ');
    expect(texts.startReply('c1', '@ada ')).toBe(first);
    first.set('@ada Yes');
    expect(texts.startReply('c1', '@ada ')).toBe(first);
    expect(texts.reply('c2')).toBeNull();
    // An edit of the same comment is another text
    expect(texts.edit('c1')).toBeNull();
    texts.endReply('c1', first);
    expect(texts.reply('c1')).toBeNull();
  });
});

describe('the texts that the tab forgets (#1582)', () => {
  const PLACES = [place('lounge'), place('plans'), place('ada-and-me', 'garden', null), place('books', 'library')];
  const left = () => PLACES.filter((room) => textsOf('me', room).field(null).get() !== '').map((room) => room.cuid);

  it('are those of the spaces that closed, not of a conversation or of another community', () => {
    PLACES.forEach((room) => textsOf('me', room).field(null).set('A message'));

    forgetTextsOfClosedSpaces('garden', new Set(['lounge']));

    expect(left()).toEqual(['lounge', 'ada-and-me', 'books']);
  });

  it('are those of the comments in a space that closed (#1589)', () => {
    const post = place('post', 'garden', 'lounge');
    textsOf('me', post).field(null).set('A comment');
    forgetTextsOfClosedSpaces('garden', new Set(['lounge']));
    expect(textsOf('me', post).field(null).get()).toBe('A comment');
    forgetTextsOfClosedSpaces('garden', new Set(['plans']));
    expect(textsOf('me', post).field(null).get()).toBe('');
  });

  it('are those of a whole community, and all of them', () => {
    PLACES.forEach((room) => textsOf('me', room).field(null).set('A message'));

    forgetTextsOfCommunity('the-garden');
    expect(left()).toEqual(['books']);

    forgetTypedTexts();
    expect(left()).toEqual([]);
  });
});
