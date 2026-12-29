import { useEffect } from 'react';

/**
 * The browser asks before a reload, a closed tab or an address typed in it loses the words of a form (#1595): some refusals ask the
 * person to load the page again. The browser chooses the words of the question. For a form of a page, `LeaveGuard` also asks before a
 * link of the page.
 *
 * @param when The form holds words that are nowhere else
 */
export function useAskBeforeReload(when: boolean): void {
  useEffect(() => {
    if (!when) {
      return undefined;
    }
    const ask = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      // The older browsers need a value to ask
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', ask);
    return () => window.removeEventListener('beforeunload', ask);
  }, [when]);
}
