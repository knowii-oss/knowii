import { useEffect } from 'react';

// The application leaves the page, by a full load: no question holds it
let going = false;

/**
 * Let the page go without a question of the browser: the application itself loads the next page in full, after "Log out" (the session is
 * over) or after "Discard". Words that the person writes later on the same page ask again.
 *
 * @returns The page stays after all: the browser asks again
 */
export function letThePageGo(): () => void {
  going = true;
  return () => {
    going = false;
  };
}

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
    going = false;
    const ask = (event: BeforeUnloadEvent) => {
      if (going) {
        return;
      }
      event.preventDefault();
      // The older browsers need a value to ask
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', ask);
    return () => window.removeEventListener('beforeunload', ask);
  }, [when]);
}
