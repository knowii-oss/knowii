import type { ComponentProps } from 'react';
import { useEffect, useEffectEvent, useRef } from 'react';
import { Dialog as HeadlessDialog } from '@headlessui/react';

/**
 * The dialog of Headless UI for every window of the toolkit, inside a `Transition`. When a window leaves the page, Headless UI gives the
 * focus to its opener, whatever has it then. The rule here: the opener gets a focus that is lost, and no other one. The focus stays in
 * the next window (a press in a drawer that opens a question), and where the page put it at the end of the window (`onAfterClose`).
 *
 * `onGone` runs after all of that: the window is out of the page, and the focus is back where it belongs.
 */
export function PanelRoot({ onGone, ...props }: ComponentProps<typeof HeadlessDialog> & { onGone?: (() => void) | undefined }) {
  const isGone = useEffectEvent(() => onGone?.());
  // In development, React runs each cleanup once at the start too: the window is still there then
  const isThere = useRef(false);
  useEffect(() => {
    isThere.current = true;
    return () => {
      isThere.current = false;
      // React runs the cleanup of a parent first, so this microtask is before the one in which Headless UI moves the focus, and after
      // all that the page does in this turn
      queueMicrotask(() => {
        const kept = document.activeElement;
        queueMicrotask(() => {
          if (kept instanceof HTMLElement && kept !== document.body && kept.isConnected && document.activeElement !== kept) {
            kept.focus({ preventScroll: true });
          }
          if (!isThere.current) {
            isGone();
          }
        });
      });
    };
  }, []);
  return <HeadlessDialog {...props} />;
}
