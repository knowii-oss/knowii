import { useCallback, useEffect, useRef } from 'react';
import { router } from '@inertiajs/react';
import { THREAD_QUERY_PARAM } from '@/Components/Notifications/notification-link';
import { onHistoryMove } from '@/history-moves';

/**
 * The cuid of the thread that the address of the page names (`?thread={cuid}`)
 */
export const threadInAddress = (): string | null => new URLSearchParams(window.location.search).get(THREAD_QUERY_PARAM) || null;

const KEEP_THE_PAGE = { preserveState: true, preserveScroll: true, preserveFlash: true } as const;

/**
 * Gives the entry of the browser history the page of now with the address of now. Inertia keeps the page of each entry: an
 * entry without one, or with the page of another address, would not come back right
 */
const savePageInEntry = () =>
  router.replace({ url: `${window.location.pathname}${window.location.search}${window.location.hash}`, ...KEEP_THE_PAGE });

export interface ThreadAddressOptions {
  /**
   * False for a room without threads: the address of its page has no thread
   */
  enabled: boolean;
  /**
   * The address of the page changed, not by the room: "Back", "Forward", a notification. `isLink`: it may name a message to
   * go to
   */
  onChange: (isLink: boolean) => void;
}

/**
 * The address follows the open thread of a room (#1582): a reload, a shared address and "Back" show the same thread. The
 * returned function writes a thread (its cuid), or none (null), in the address.
 *
 * A thread that opens adds one entry to the browser history, so "Back" closes it. The next threads and a close change that
 * entry: "Back" never walks through every thread that the member read.
 *
 * Between two entries of the page of the room, this hook answers "Back" in place of Inertia (history-moves.ts): the messages,
 * the place in the log and an open form stay. When the history of the tab was cleared, the server
 * is asked for the page, as Inertia does (history-spaces.ts).
 */
export function useThreadAddress({ enabled, onChange }: ThreadAddressOptions): (threadCuid: string | null) => void {
  const latestOnChange = useRef(onChange);
  // The path of the page of the room: the entries with another path are of other pages
  const path = useRef<string | null>(null);
  // The entry of now is the one that a thread added
  const isAddedEntry = useRef(false);
  // The address that the room read last
  const readAddress = useRef<string | null>(null);

  useEffect(() => {
    latestOnChange.current = onChange;
  }, [onChange]);

  useEffect(() => {
    if (!enabled) {
      return undefined;
    }
    path.current = window.location.pathname;
    readAddress.current = window.location.href;
    const isThisPage = () => window.location.pathname === path.current;
    const read = (isLink: boolean) => {
      readAddress.current = window.location.href;
      latestOnChange.current(isLink);
    };

    const stopHistoryMoves = onHistoryMove((event) => {
      if (!isThisPage()) {
        return false;
      }
      // The page that the member asked for before "Back" does not come any more
      router.cancelAll({ async: false });
      isAddedEntry.current = threadInAddress() !== null;
      if (event.state === null) {
        savePageInEntry();
      } else {
        router.decryptHistory().then(
          () => {
            if (isThisPage()) {
              savePageInEntry();
            }
          },
          () => {
            if (isThisPage()) {
              router.visit(window.location.href, { preserveState: true, preserveScroll: true, replace: true });
            }
          },
        );
      }
      read(false);
      return true;
    });
    // A line of the notifications panel: it writes the address itself
    const onHashChange = () => {
      savePageInEntry();
      read(true);
    };
    window.addEventListener('hashchange', onHashChange);
    // A visit of the same page that keeps the room: the link of the space in the navigation
    const stopNavigate = router.on('navigate', () => {
      if (isThisPage() && window.location.href !== readAddress.current) {
        read(true);
      }
    });
    return () => {
      stopHistoryMoves();
      window.removeEventListener('hashchange', onHashChange);
      stopNavigate();
    };
  }, [enabled]);

  return useCallback((threadCuid: string | null) => {
    const url = new URL(window.location.href);
    // The message of a link is read: a reload does not jump to it again
    url.hash = '';
    if (threadCuid === null) {
      url.searchParams.delete(THREAD_QUERY_PARAM);
    } else {
      url.searchParams.set(THREAD_QUERY_PARAM, threadCuid);
    }
    if (url.href === window.location.href) {
      return;
    }
    // At once, with the page of the entry of now; then Inertia writes its page with the new address. Not `router.push`: it
    // says "navigate", and a thread is not a page view (statistics.ts)
    if (threadCuid !== null && threadInAddress() === null && !isAddedEntry.current) {
      window.history.pushState(window.history.state, '', url);
      isAddedEntry.current = true;
    } else {
      window.history.replaceState(window.history.state, '', url);
    }
    readAddress.current = url.href;
    savePageInEntry();
  }, []);
}
