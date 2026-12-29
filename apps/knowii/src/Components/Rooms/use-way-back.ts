import { useEffect, useRef } from 'react';
import { onHistoryMove } from '@/history-moves';

/**
 * "Back" of the browser, or of a phone, while the door or the room covers the page of the event (#1933): it calls `onBack` in place of
 * leaving the page. The history gets one entry with the same address, which goes when the cover goes
 */
export function useWayBack(isCovered: boolean, onBack: () => void): void {
  const latest = useRef(onBack);
  useEffect(() => {
    latest.current = onBack;
  });

  useEffect(() => {
    if (!isCovered) {
      return;
    }
    const { href } = window.location;
    // The state of Inertia stays with it: the page of the two entries is the same
    const addEntry = () => window.history.pushState(window.history.state, '', href);
    addEntry();
    const stop = onHistoryMove(() => {
      if (window.location.href !== href) {
        // Several steps back at once: another page
        return false;
      }
      addEntry();
      latest.current();
      return true;
    });
    return () => {
      stop();
      if (window.location.href !== href) {
        // Another page is there already
        return;
      }
      const stopLast = onHistoryMove(() => {
        stopLast();
        return window.location.href === href;
      });
      window.history.back();
    };
  }, [isCovered]);
}
