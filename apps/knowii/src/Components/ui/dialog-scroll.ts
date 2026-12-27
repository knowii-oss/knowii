// The actions of a dialog are sticky: on a small screen they stay over the end of the visible part of a long form. The first
// two functions keep what matters out from under them: the field that gets the focus, and an error that shows. In a very low
// window the actions are at the end of the dialog, and the last function keeps its title in view.

const MARGIN_PX = 12;

const scrollerOf = (element: Element) => element.closest<HTMLElement>('[data-slot="dialog-scroller"]');

/**
 * Tells the style sheet how high the actions are (`--dialog-actions`): where they are sticky, a field that gets the focus then
 * scrolls to a place above them. Gives the function that stops it.
 */
export function reserveFooterSpace(footer: HTMLElement): (() => void) | undefined {
  const scroller = scrollerOf(footer);
  if (!scroller || typeof ResizeObserver === 'undefined') {
    return undefined;
  }
  const observer = new ResizeObserver(() => {
    scroller.style.setProperty('--dialog-actions', `${footer.offsetHeight + MARGIN_PX}px`);
  });
  observer.observe(footer);
  return () => {
    observer.disconnect();
    scroller.style.removeProperty('--dialog-actions');
  };
}

/**
 * The first alert with a text that these changes of the page added or changed
 */
function changedAlert(records: MutationRecord[]): Element | null {
  for (const record of records) {
    const target = record.target instanceof Element ? record.target : record.target.parentElement;
    const added = [...record.addedNodes].filter((node) => node instanceof Element);
    const alerts = [
      target?.closest('[role="alert"]'),
      ...added.map((node) => (node.matches('[role="alert"]') ? node : node.querySelector('[role="alert"]'))),
    ];
    const alert = alerts.find((element) => element?.isConnected && element.textContent !== '');
    if (alert) {
      return alert;
    }
  }
  return null;
}

/**
 * Scrolls an error (`role="alert"`) into the free part of the dialog when it shows: above the sticky actions, and not
 * above the top. An error that is already in view moves nothing. Gives the function that stops it.
 */
export function revealNewErrors(panel: HTMLElement): () => void {
  const observer = new MutationObserver((records) => {
    const alert = changedAlert(records);
    const scroller = scrollerOf(panel);
    const footer = panel.querySelector('[data-slot="dialog-footer"]');
    if (!alert || !scroller || footer?.contains(alert)) {
      return;
    }
    const box = alert.getBoundingClientRect();
    const area = scroller.getBoundingClientRect();
    const top = area.top + MARGIN_PX;
    // In a very low window, the actions are not sticky: they can be under the visible part
    const bottom = Math.min(footer?.getBoundingClientRect().top ?? area.bottom, area.bottom) - MARGIN_PX;
    if (box.top < top) {
      scroller.scrollTop += box.top - top;
    } else if (box.bottom > bottom) {
      // An error that is higher than the free part shows its start
      scroller.scrollTop += Math.min(box.bottom - bottom, box.top - top);
    }
  });
  observer.observe(panel, { childList: true, characterData: true, subtree: true });
  return () => observer.disconnect();
}

/**
 * The windows where the actions are not sticky (Dialog.tsx)
 */
const LOW_WINDOW = '(height < 20rem)';

/**
 * In a very low window, a dialog whose first focus goes to one of its actions opens at its title: the person reads the question
 * before the answers. The action keeps the focus. A field with the first focus stays in view, as in every window. Gives the
 * function that stops it.
 */
export function openAtTitle(panel: HTMLElement): () => void {
  let frame = 0;
  const start = (focused: Element) => {
    panel.removeEventListener('focusin', onFocus);
    const scroller = scrollerOf(panel);
    if (scroller && focused.closest('[data-slot="dialog-footer"]') && window.matchMedia?.(LOW_WINDOW).matches) {
      // The browser scrolls to the element that gets the focus: this comes after it, before the next picture
      frame = requestAnimationFrame(() => {
        scroller.scrollTop = 0;
      });
    }
  };
  const onFocus = (event: FocusEvent) => {
    if (event.target instanceof Element) {
      start(event.target);
    }
  };
  panel.addEventListener('focusin', onFocus);
  // autoFocus comes before the panel is known here
  if (document.activeElement && panel.contains(document.activeElement)) {
    start(document.activeElement);
  }
  return () => {
    cancelAnimationFrame(frame);
    panel.removeEventListener('focusin', onFocus);
  };
}
