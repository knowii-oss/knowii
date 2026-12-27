import { useEffect } from 'react';

const dialogOf = (element: Element | null | undefined) => element?.closest<HTMLElement>('[role="dialog"]') ?? null;

/**
 * Keeps the first focus in a dialog that opens. The menu whose entry opens it gives its button the focus back a moment later,
 * and on a touch screen Headless UI does not take it again. The element of the dialog that had the focus then gets it, or the
 * dialog itself: a dialog that sets its own first focus keeps it. A dialog that opens over this one keeps the focus too.
 *
 * It ends with the first press of the person: from then on, the focus goes where they want.
 */
export function useFirstFocus(open: boolean, content: { readonly current: Element | null }): void {
  useEffect(() => {
    if (!open) {
      return undefined;
    }
    let last: HTMLElement | null = null;
    const isBehind = (element: Element | null) => {
      const dialog = dialogOf(content.current);
      if (!dialog || !element || element === document.body || dialog.contains(element)) {
        return false;
      }
      const other = dialogOf(element);
      return other === null || (dialog.compareDocumentPosition(other) & Node.DOCUMENT_POSITION_PRECEDING) !== 0;
    };
    const onFocus = (event: FocusEvent) => {
      const target = event.target instanceof HTMLElement ? event.target : null;
      const dialog = dialogOf(content.current);
      if (target && dialog?.contains(target)) {
        last = target;
      } else if (isBehind(target)) {
        // After the code that moved the focus
        queueMicrotask(() => {
          if (isBehind(document.activeElement)) {
            (last?.isConnected ? last : dialogOf(content.current))?.focus({ preventScroll: true });
          }
        });
      }
    };
    const stop = () => {
      document.removeEventListener('focusin', onFocus, true);
      document.removeEventListener('keydown', stop, true);
      document.removeEventListener('pointerdown', stop, true);
    };
    document.addEventListener('focusin', onFocus, true);
    document.addEventListener('keydown', stop, true);
    document.addEventListener('pointerdown', stop, true);
    return stop;
  }, [open, content]);
}
