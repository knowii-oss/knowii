// The actions of a dialog are sticky: on a small screen they stay over the end of the visible part of a long form. The first
// two functions keep what matters out from under them: the field that gets the focus, and an error that shows. In a very low
// window the actions are at the end of the dialog, and the last function opens the dialog at its title.

const MARGIN_PX = 12;

const scrollerOf = (element: Element) => element.closest<HTMLElement>('[data-slot="dialog-scroller"]');

/**
 * The messages of the application go above the actions of the dialog on top, on a small screen (styles.css)
 */
function placeMessages(gone?: HTMLElement): void {
  const footers = [...document.querySelectorAll<HTMLElement>('[data-slot="dialog-footer"]')].filter((footer) => footer !== gone);
  document.documentElement.style.setProperty('--dialog-on-top', `${footers.at(-1)?.offsetHeight ?? 0}px`);
}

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
    placeMessages();
  });
  observer.observe(footer);
  return () => {
    observer.disconnect();
    scroller.style.removeProperty('--dialog-actions');
    placeMessages(footer);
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
 * In a very low window, a dialog opens at its title: the person reads what it is about before its fields and its actions. The
 * focus stays where the dialog puts it, also when that place is under the visible part: the first key brings it into view. Gives
 * the function that stops it.
 */
export function openAtTitle(panel: HTMLElement): () => void {
  let frame = 0;
  const onKey = () => {
    panel.removeEventListener('keydown', onKey);
    if (document.activeElement && panel.contains(document.activeElement)) {
      document.activeElement.scrollIntoView({ block: 'nearest' });
    }
  };
  const start = () => {
    panel.removeEventListener('focusin', start);
    const scroller = scrollerOf(panel);
    if (scroller && window.matchMedia?.(LOW_WINDOW).matches) {
      panel.addEventListener('keydown', onKey);
      // The browser scrolls to the element that gets the focus: this comes after it, before the next picture
      frame = requestAnimationFrame(() => {
        scroller.scrollTop = 0;
      });
    }
  };
  panel.addEventListener('focusin', start);
  // autoFocus comes before the panel is known here
  if (document.activeElement && panel.contains(document.activeElement)) {
    start();
  }
  return () => {
    cancelAnimationFrame(frame);
    panel.removeEventListener('focusin', start);
    panel.removeEventListener('keydown', onKey);
  };
}
