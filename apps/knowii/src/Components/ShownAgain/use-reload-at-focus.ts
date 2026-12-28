import { useEffect, useRef } from 'react';
import { SHELL_RELOAD_GAP_MS } from '@/Components/Spaces/use-spaced-run';

/**
 * Loads a list again when the person comes back to the tab, for a page without live updates of this list. At most once in 10 seconds,
 * and never in the first 10 seconds of the page
 */
export function useReloadAtFocus(reload: () => void): void {
  const latest = useRef(reload);
  useEffect(() => {
    latest.current = reload;
  }, [reload]);
  useEffect(() => {
    let loadedAt = performance.now();
    const onReturn = () => {
      if (document.visibilityState === 'hidden' || performance.now() - loadedAt < SHELL_RELOAD_GAP_MS) {
        return;
      }
      loadedAt = performance.now();
      latest.current();
    };
    window.addEventListener('focus', onReturn);
    // A phone changes the tab without a focus event
    document.addEventListener('visibilitychange', onReturn);
    return () => {
      window.removeEventListener('focus', onReturn);
      document.removeEventListener('visibilitychange', onReturn);
    };
  }, []);
}
