import type { ComponentProps } from 'react';
import { useEffect } from 'react';
import { Dialog as HeadlessDialog } from '@headlessui/react';

/**
 * The dialog of Headless UI for every window of the toolkit, inside a `Transition`. When a window leaves the page, Headless UI gives the
 * focus to its opener, whatever has it then. The rule here: the opener gets a focus that is lost, and no other one. The focus stays in
 * the next window (a press in a drawer that opens a question), and where the page put it at the end of the window (`onAfterClose`).
 */
export function PanelRoot(props: ComponentProps<typeof HeadlessDialog>) {
  useEffect(
    () => () => {
      // React runs the cleanup of a parent first, so this microtask is before the one in which Headless UI moves the focus, and after
      // all that the page does in this turn
      queueMicrotask(() => {
        const kept = document.activeElement;
        if (!(kept instanceof HTMLElement) || kept === document.body) {
          return;
        }
        queueMicrotask(() => {
          if (kept.isConnected && document.activeElement !== kept) {
            kept.focus({ preventScroll: true });
          }
        });
      });
    },
    [],
  );
  return <HeadlessDialog {...props} />;
}
