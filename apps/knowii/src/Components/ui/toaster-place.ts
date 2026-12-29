import type { RefObject } from 'react';
import { useEffect, useLayoutEffect, useRef } from 'react';

/** The sides of a rectangle in the window */
export interface Sides {
  top: number;
  bottom: number;
  left: number;
  right: number;
}

// The room between a message and the control beside it, and between a message and the edge of the window
const GAP = 8;

const overlap = (a: Sides, b: Sides): boolean => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;

const around = (sides: Sides[]): Sides => ({
  top: Math.min(...sides.map(({ top }) => top)),
  bottom: Math.max(...sides.map(({ bottom }) => bottom)),
  left: Math.min(...sides.map(({ left }) => left)),
  right: Math.max(...sides.map(({ right }) => right)),
});

/**
 * How far the messages move so that they cover none of the controls: 0 where they cover none, else above them, else under them.
 * When there is no room for that, the last control (the button that sends) counts alone. Without any room, they stay.
 *
 * @param messages Where the messages are without a move
 */
export function moveAwayFrom(messages: Sides, controls: Sides[], windowHeight: number): number {
  for (const covered of [controls, controls.slice(-1)]) {
    if (!covered.some((control) => overlap(messages, control))) {
      return 0;
    }
    const all = around(covered);
    const up = all.top - GAP - messages.bottom;
    if (messages.top + up >= 0) {
      return up;
    }
    const down = all.bottom + GAP - messages.top;
    if (messages.bottom + down <= windowHeight) {
      return down;
    }
  }
  return 0;
}

const sidesOf = (element: Element): Sides | null => {
  const { top, bottom, left, right } = element.getBoundingClientRect();
  return right > left && bottom > top ? { top, bottom, left, right } : null;
};

/**
 * The control that the person used last, and the button that sends its form
 */
function controlsAround(control: Element | null): Element[] {
  if (!control?.isConnected) {
    return [];
  }
  const form = 'form' in control && control.form instanceof HTMLFormElement ? control.form : null;
  // `elements` also has the button of a dialog, which is outside its form
  const send = [...(form?.elements ?? [])].find((element) => element instanceof HTMLButtonElement && element.type === 'submit');
  return send && send !== control ? [control, send] : [control];
}

/**
 * Keeps the messages off the control that the person used last and off the button that sends its form, so that the next try is one
 * press away. The style sheet gives the place of the messages (`--toaster-bottom` and the others); this moves them only when they
 * would cover the control there, also after a scroll.
 *
 * @param isShown Whether there is a message: without one, nothing listens to the page
 * @param messages Changes with the messages
 * @returns The ref of the region of the messages
 */
export function useAwayFromControl(isShown: boolean, messages: unknown): RefObject<HTMLElement | null> {
  const region = useRef<HTMLElement>(null);
  const control = useRef<Element | null>(null);
  const move = useRef(0);

  useEffect(() => {
    const remember = (event: Event) => {
      const target = event.target instanceof Element ? event.target.closest('button, a, input, textarea, select, [contenteditable]') : null;
      if (target && !region.current?.contains(target)) {
        control.current = target;
      }
    };
    // A browser that gives a pressed button no focus still sends the click
    document.addEventListener('click', remember, true);
    // In the capture phase, as `place` below, which must read the control of now
    document.addEventListener('focusin', remember, true);
    return () => {
      document.removeEventListener('click', remember, true);
      document.removeEventListener('focusin', remember, true);
    };
  }, []);

  useLayoutEffect(() => {
    const element = region.current;
    if (!isShown || element === null) {
      return undefined;
    }
    const place = () => {
      const now = [...element.querySelectorAll('li')].map(sidesOf).filter((sides) => sides !== null);
      const covered = controlsAround(control.current)
        .map(sidesOf)
        .filter((sides) => sides !== null);
      const next =
        now.length === 0 || covered.length === 0
          ? 0
          : moveAwayFrom(
              around(now.map((sides) => ({ ...sides, top: sides.top - move.current, bottom: sides.bottom - move.current }))),
              covered,
              window.innerHeight,
            );
      if (Math.abs(next - move.current) >= 1) {
        move.current = next;
        element.style.translate = next === 0 ? '' : `0px ${next}px`;
      }
    };
    place();
    // The end of a movement (a dialog that opens or closes, a message that comes in) changes the places too
    const events = ['scroll', 'focusin', 'click', 'animationend', 'transitionend'];
    events.forEach((name) => document.addEventListener(name, place, { capture: true, passive: true }));
    window.addEventListener('resize', place);
    return () => {
      events.forEach((name) => document.removeEventListener(name, place, { capture: true }));
      window.removeEventListener('resize', place);
    };
  }, [isShown, messages]);

  return region;
}
