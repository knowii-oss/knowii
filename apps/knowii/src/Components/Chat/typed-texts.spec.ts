import { describe, expect, it, vi } from 'vitest';
import { textsOfRoom, typedText } from './typed-texts';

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

describe('textsOfRoom (#1582)', () => {
  it('has one text for the room and one for each thread, for one account', () => {
    textsOfRoom('ada', 'lounge').field(null).set('A message');
    textsOfRoom('ada', 'lounge').field('m1').set('A reply');

    expect(textsOfRoom('ada', 'lounge').field(null).get()).toBe('A message');
    expect(textsOfRoom('ada', 'lounge').field('m1').get()).toBe('A reply');
    expect(textsOfRoom('ada', 'lounge').field('m2').get()).toBe('');
    expect(textsOfRoom('ada', 'plans').field(null).get()).toBe('');
    expect(textsOfRoom('grace', 'lounge').field(null).get()).toBe('');
    expect(textsOfRoom(null, 'lounge').field(null).get()).toBe('');
  });

  it('starts an edit with what the member typed before, or with the text of now when they typed nothing', () => {
    const texts = textsOfRoom('ada', 'lounge');
    texts.startEdit('m1', 'One');
    expect(texts.startEdit('m1', 'One, changed by a save elsewhere').get()).toBe('One, changed by a save elsewhere');

    texts.edit('m1')?.set('Two');
    expect(texts.startEdit('m1', 'One').get()).toBe('Two');
  });

  it('forgets the edit that ended, not a newer edit of the same message', () => {
    const texts = textsOfRoom('ada', 'lounge');
    const old = texts.startEdit('m1', 'One');
    texts.endEdit('m1', old);
    expect(texts.edit('m1')).toBeNull();

    const next = texts.startEdit('m1', 'Two');
    texts.endEdit('m1', old);
    expect(texts.edit('m1')).toBe(next);
  });
});
