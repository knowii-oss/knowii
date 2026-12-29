import type { RefObject } from 'react';
import { useEffect, useLayoutEffect, useRef } from 'react';
import { focusWentAway } from './lost-focus';

// The leave transition of the dialogs and drawers takes 200 ms
export const RETURN_DELAY_MS = 250;
// How long a list can take to load again after a dialog closed
const WATCH_MS = 5000;
// The page is inert until the dialog is gone, and a focus does not arrive then
const RETRY_MS = 50;

// The element that had the focus last, outside every dialog: the trigger of the next dialog that opens
let lastFocusOutsideDialogs: HTMLElement | null = null;

if (typeof document !== 'undefined') {
  document.addEventListener(
    'focusin',
    (event) => {
      const target = event.target;
      if (target instanceof HTMLElement && !target.closest('[role="dialog"]')) {
        lastFocusOutsideDialogs = target;
      }
    },
    true,
  );
}

/**
 * Give the focus back to the element that opened a dialog or a drawer once it closes (#1301). Headless UI should do
 * it, but with our transitions the focus stays on the body of the page, and keyboard users lose their place. Does
 * nothing when the focus already went somewhere else.
 *
 * The first action of an empty list is in its box, and the box leaves when the first item is there. A list with
 * `data-focus-place` and `tabIndex={-1}` says where the focus goes then: to the first link of its first `data-list-item`,
 * or to the list itself.
 */
export function useReturnFocus(open: boolean): void {
  const trigger = useRef<HTMLElement | null>(null);
  const place = useRef<HTMLElement | null>(null);

  useEffect(() => {
    if (open) {
      trigger.current = lastFocusOutsideDialogs;
      place.current = lastFocusOutsideDialogs?.closest<HTMLElement>('[data-focus-place]') ?? null;
      return;
    }
    const element = trigger.current;
    trigger.current = null;
    if (!element) {
      return;
    }
    return place.current ? watchPlace(element, place.current) : returnOnce(element);
  }, [open]);
}

const isFocusLost = () => document.activeElement === null || document.activeElement === document.body;

function returnOnce(element: HTMLElement): () => void {
  const timer = window.setTimeout(() => {
    if (element.isConnected && isFocusLost()) {
      element.focus();
    }
  }, RETURN_DELAY_MS);
  return () => window.clearTimeout(timer);
}

/**
 * The opener can leave after the dialog (the list loads again), and Headless UI can give the focus to the last control that it
 * knew, somewhere else on the page. So this looks again until the person does something.
 */
function watchPlace(element: HTMLElement, place: HTMLElement): () => void {
  const timers: number[] = [];
  let nextLook: number | undefined;
  const lookAgain = () => {
    window.clearTimeout(nextLook);
    nextLook = window.setTimeout(settle, RETRY_MS);
  };

  const settle = () => {
    // The dialog can fade for longer than the first look waits, and nothing tells when it is gone
    if (document.activeElement?.closest('[role="dialog"]')) {
      lookAgain();
      return;
    }
    if (element.isConnected) {
      if (isFocusLost()) {
        element.focus();
      }
      return;
    }
    if (!place.isConnected || place.contains(document.activeElement)) {
      return;
    }
    const target = place.querySelector<HTMLElement>('[data-list-item] a[href]') ?? place;
    target.focus();
    if (document.activeElement !== target) {
      lookAgain();
    }
  };

  const observer = new MutationObserver(settle);
  const stop = () => {
    observer.disconnect();
    document.removeEventListener('focusin', settle);
    document.removeEventListener('keydown', stop, true);
    document.removeEventListener('pointerdown', stop, true);
    timers.forEach((timer) => window.clearTimeout(timer));
    window.clearTimeout(nextLook);
  };

  timers.push(window.setTimeout(settle, RETURN_DELAY_MS), window.setTimeout(stop, WATCH_MS));
  observer.observe(place, { childList: true, subtree: true });
  document.addEventListener('focusin', settle);
  document.addEventListener('keydown', stop, true);
  document.addEventListener('pointerdown', stop, true);
  return stop;
}

/**
 * The box of an empty list can leave without a dialog: a live update brings the first item. When the focus was on its button,
 * the list gets it (`tabIndex={-1}`).
 */
export function useFocusAfterEmptyBox(list: RefObject<HTMLElement | null>, isEmpty: boolean): void {
  const wasEmpty = useRef(isEmpty);

  useLayoutEffect(() => {
    const boxLeft = wasEmpty.current && !isEmpty;
    wasEmpty.current = isEmpty;
    if (boxLeft && focusWentAway()) {
      list.current?.focus({ preventScroll: true });
    }
  }, [list, isEmpty]);
}

/**
 * Put it in a panel that can close while another dialog opens: a press in a drawer that opens a question. When the transition
 * of the panel ends, Headless UI gives the focus to the opener of the panel, whatever has it then. The focus stays in the
 * dialog that is open.
 */
export function KeepFocusInNextDialog(): null {
  useEffect(
    () => () => {
      const active = document.activeElement;
      if (!(active instanceof HTMLElement) || !active.closest('[role="dialog"]')) {
        return;
      }
      // Headless UI moves the focus in a microtask of the same turn: the second one here comes after it
      queueMicrotask(() =>
        queueMicrotask(() => {
          if (active.isConnected && document.activeElement !== active) {
            active.focus({ preventScroll: true });
          }
        }),
      );
    },
    [],
  );
  return null;
}
