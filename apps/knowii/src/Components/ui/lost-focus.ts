/*
 * Whether the element that had the focus went away with a part of the page. The browser then gives the focus to the body, as
 * it does for a person who only reads: the two need another answer
 */
let last: Element | null = null;

if (typeof document !== 'undefined') {
  document.addEventListener(
    'focusin',
    ({ target }) => {
      last = target instanceof Element ? target : null;
    },
    true,
  );
  document.addEventListener(
    'focusout',
    ({ target }) => {
      // A press on a text takes the focus from an element that stays. After this turn, an element that went away is not in the
      // document any more. A window that is not the active one keeps its element
      queueMicrotask(() => {
        if (last === target && last?.isConnected && document.activeElement !== last) {
          last = null;
        }
      });
    },
    true,
  );
}

/**
 * The element with the focus is gone from the page, and nothing has the focus since
 */
export function focusWentAway(): boolean {
  return last !== null && !last.isConnected && (document.activeElement === null || document.activeElement === document.body);
}
