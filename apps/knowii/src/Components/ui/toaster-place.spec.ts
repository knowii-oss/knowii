import { describe, expect, it } from 'vitest';
import type { Sides } from './toaster-place';
import { moveAwayFrom } from './toaster-place';

// A phone of 360 x 740, with a message of 72 px at its bottom
const MESSAGES: Sides = { top: 652, bottom: 724, left: 16, right: 344 };
const button = (top: number, left = 200): Sides => ({ top, bottom: top + 40, left, right: left + 120 });
const after = (move: number): [number, number] => [MESSAGES.top + move, MESSAGES.bottom + move];

describe('the place of the messages', () => {
  it('stays when they cover no control', () => {
    expect(moveAwayFrom(MESSAGES, [button(100)], 740)).toBe(0);
    // Beside it, on a wide screen
    expect(moveAwayFrom({ ...MESSAGES, left: 800, right: 1200 }, [button(660)], 740)).toBe(0);
  });

  it('is above a control that they would cover', () => {
    expect(after(moveAwayFrom(MESSAGES, [button(660)], 740))).toEqual([580, 652]);
  });

  it('is above the field and the button of its form, when they would cover one of them', () => {
    expect(after(moveAwayFrom(MESSAGES, [button(560), button(660)], 740))).toEqual([480, 552]);
  });

  it('is under the control when there is no room above it', () => {
    const atTheTop: Sides = { top: 12, bottom: 84, left: 16, right: 344 };
    expect(moveAwayFrom(atTheTop, [button(20)], 740)).toBe(56);
  });

  it('is away from the button alone when a long field leaves no room', () => {
    const field: Sides = { top: 10, bottom: 640, left: 16, right: 344 };
    const move = moveAwayFrom(MESSAGES, [field, button(660)], 740);
    expect(after(move)).toEqual([580, 652]);
  });

  it('stays when there is no room at all', () => {
    expect(moveAwayFrom({ ...MESSAGES, top: 20 }, [button(300)], 740)).toBe(0);
  });
});
