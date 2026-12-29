// The actions of a dialog are sticky: on a small screen they stay over the end of the visible part of a long form. The first
// two functions keep what matters out from under them: the field that gets the focus, and an error that shows. In a very low
// window the actions are at the end of the dialog, and the last function opens the dialog at its title. `watchPlaceOfMessages`
// tells the style sheet where the messages of the application cover the least of the dialog on top.

const MARGIN_PX = 12;
/**
 * The top of the window that a message takes: its distance from the edge, a title and two lines
 */
const MESSAGE_PLACE_PX = 112;

const scrollerOf = (element: Element) => element.closest<HTMLElement>('[data-slot="dialog-scroller"]');

/**
 * On a phone, a dialog is at the bottom of the window (styles.css). The messages are at the top, where they cover nothing of a
 * question. A dialog that is as high as the window, or almost, has its title and its close button there: it gets the mark
 * `data-reaches-top`, and the messages go above its actions (`--dialog-on-top` is their height). Only the dialog on top has
 * the mark, and one that closes counts as closed.
 */
function placeMessages(gone?: HTMLElement): void {
  const panels = [...document.querySelectorAll<HTMLElement>('[data-slot="dialog-panel"]')];
  const onTop = panels.findLast((panel) => panel !== gone && !panel.hasAttribute('data-leave'));
  for (const panel of panels) {
    // The scroller has the size of the window
    const room = scrollerOf(panel)?.clientHeight ?? 0;
    panel.toggleAttribute('data-reaches-top', panel === onTop && room > 0 && panel.offsetHeight > room - MESSAGE_PLACE_PX);
  }
  const actions = onTop?.querySelector<HTMLElement>('[data-slot="dialog-footer"]');
  document.documentElement.style.setProperty('--dialog-on-top', `${actions?.offsetHeight ?? 0}px`);
}

/**
 * Places the messages again when the height of the dialog, of its actions or of the window changes, and when the dialog starts
 * to close. Gives the function that stops it.
 *
 * @param area The element around the panel: the panel of Headless UI does not run the function that a ref gives
 */
export function watchPlaceOfMessages(area: HTMLElement): (() => void) | undefined {
  const panel = area.querySelector<HTMLElement>('[data-slot="dialog-panel"]');
  const scroller = scrollerOf(area);
  if (!panel || !scroller || typeof ResizeObserver === 'undefined') {
    return undefined;
  }
  const size = new ResizeObserver(() => placeMessages());
  size.observe(panel);
  size.observe(scroller);
  const closing = new MutationObserver(() => placeMessages());
  closing.observe(panel, { attributeFilter: ['data-leave'] });
  return () => {
    size.disconnect();
    closing.disconnect();
    placeMessages(panel);
  };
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
const LOW_WINDOW = '(height < 17rem)';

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
