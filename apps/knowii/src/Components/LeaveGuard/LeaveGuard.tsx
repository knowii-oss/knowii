import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { ConfirmDialog, letThePageGo, useAskBeforeReload } from '@/Components/ui';

export const LEAVE_GUARD_WORDS = {
  title: 'Discard your changes?',
  description: 'Your changes on this page are not saved yet.',
  keep: 'Keep editing',
  discard: 'Discard',
} as const;

export interface LeaveGuardProps {
  /**
   * The page holds changes that are not saved: give false once they are saved. While they are sent, give false, or true with the
   * address of the save in `comesBack` when the server can refuse them
   */
  when: boolean;
  /**
   * The addresses that change something and come back to the page with its words, as its own save and the other forms next to it:
   * they do not ask. Every link and every other address asks
   */
  comesBack?: readonly string[] | undefined;
  /**
   * "Discard" was the answer: a page that keeps its changes in the tab forgets them
   */
  onDiscard?: (() => void) | undefined;
}

/**
 * The options of a visit of the router, as `router.visit()` takes them
 */
type VisitOptions = NonNullable<Parameters<typeof router.visit>[1]>;

/**
 * A visit that the guard stopped: its address and the options that make it the same visit again
 */
export interface StoppedVisit {
  href: string;
  options: VisitOptions;
}

/**
 * The visit of the router as the "before" event gives it: the address, the method, the data and the options
 */
type PendingVisit = Parameters<Parameters<typeof router.on<'before'>>[1]>[0]['detail']['visit'];

/**
 * The same visit again: its method, its data, its headers and its options (a form post stays a post, "Log out" stays
 * what it was). The callbacks of the link that started it are not part of the visit: an action that must run only when
 * the visit starts listens to the "start" event of the router (as "Log out" does), so it also runs for this visit
 */
export function replayOf(visit: PendingVisit): StoppedVisit {
  return {
    href: visit.url.href,
    options: {
      method: visit.method,
      data: visit.data,
      headers: visit.headers,
      replace: visit.replace,
      preserveState: visit.preserveState,
      preserveScroll: visit.preserveScroll,
      preserveUrl: visit.preserveUrl,
      only: visit.only,
      except: visit.except,
      reset: visit.reset,
      errorBag: visit.errorBag,
      forceFormData: visit.forceFormData,
      queryStringArrayFormat: visit.queryStringArrayFormat,
      async: visit.async,
      showProgress: visit.showProgress,
      fresh: visit.fresh,
    },
  };
}

const pathOf = (address: string) => new URL(address, window.location.origin).pathname;

/**
 * Whether a visit leaves the page that the person edits. Only a partial reload (the navigation of `CommunityShell` after
 * a change of the space tree) keeps the page and its form: it passes. Any other visit, a full visit of the same address
 * too, mounts the page again and loses the changes
 */
export function visitLeavesPage(visit: { only: string[]; except: string[] }): boolean {
  return visit.only.length === 0 && visit.except.length === 0;
}

/**
 * A link to the open page that keeps its state (the tab of the open page, its entry in the user menu): nothing is lost
 */
function keepsThePage(visit: PendingVisit): boolean {
  return visit.method === 'get' && visit.preserveState === true && visit.url.pathname === window.location.pathname;
}

// A visit of leaveWithoutQuestion() starts
let passes = false;

/**
 * Leave a page whose subject is gone (a deleted community), or that the person chose to leave: no guard of the page asks
 */
export function leaveWithoutQuestion(...visit: Parameters<typeof router.visit>): void {
  passes = true;
  try {
    // The router asks the guards ("before") inside this call
    router.visit(...visit);
  } finally {
    passes = false;
  }
}

/**
 * Asks before a page with unsaved changes is left (#1421, design 6.4 point 7). A visit of the router (a link of the page,
 * of the navigation or of the header, "Log out") stops before it starts, and the question "Discard your changes?" opens.
 * "Keep editing" has the focus and keeps the page: nothing of the visit ran ("Log out" did not start, the session stays).
 * "Discard" sends the same visit again, with its method, its data and its options, and the page then leaves with no
 * second question: the full load that follows "Log out" gets no question of the browser. A page with two forms (the
 * settings of a community) asks once for both. A reload, a closed tab and an address typed in the browser get the standard
 * question of the browser (`beforeunload`), whose words a page cannot choose. Without changes, nothing asks.
 *
 * A known limit: the Back and Forward buttons of the browser leave the page without a question. The router changes the
 * page from its history without a "before" event, and the browser sends no `beforeunload` for a step in the history of
 * the same document. The editor of a program keeps its changes in the tab for this case (stored-draft.ts).
 */
export function LeaveGuard({ when, comesBack, onDiscard }: LeaveGuardProps) {
  // The visit that waits for the answer
  const [pending, setPending] = useState<StoppedVisit | null>(null);
  // "Discard": the next visit goes on without a question
  const leaving = useRef(false);
  useAskBeforeReload(when);
  // One text: a new list with the same addresses at each render changes nothing
  const comesBackTo = comesBack?.map(pathOf).join(' ');

  useEffect(() => {
    if (!when) {
      return;
    }
    return router.on('before', (event) => {
      const { visit } = event.detail;
      // Another guard of the page asks already
      if (passes || leaving.current || event.defaultPrevented || !visitLeavesPage(visit) || keepsThePage(visit)) {
        return;
      }
      if (visit.method !== 'get' && comesBackTo?.split(' ').includes(visit.url.pathname)) {
        return;
      }
      event.preventDefault();
      setPending(replayOf(visit));
    });
  }, [when, comesBackTo]);

  const goOn = (visit: StoppedVisit | null, loses: boolean) => {
    if (visit !== null) {
      if (loses) {
        onDiscard?.();
      }
      leaving.current = true;
      // The page goes, also by a full load (the answer of "Log out" loads the next page in full), and the browser asks no second
      // question. A visit that ends without leaving (cancelled, or without an answer) keeps the page and its changes: the question
      // of the browser comes back. Not at its end: the full load that follows "Log out" starts after it
      const stays = letThePageGo();
      leaveWithoutQuestion(visit.href, {
        ...visit.options,
        onCancel: stays,
        onNetworkError: stays,
        onFinish: () => {
          leaving.current = false;
          setPending(null);
        },
      });
    }
  };

  // The save that was on its way worked while the question was open: nothing can be lost any more, so the visit goes on
  const goOnWhenSaved = useEffectEvent(() => goOn(pending, false));
  const isSaved = pending !== null && !when;
  useEffect(() => {
    if (isSaved) {
      goOnWhenSaved();
    }
  }, [isSaved]);

  return (
    <ConfirmDialog
      open={pending !== null && when}
      onClose={() => setPending(null)}
      title={LEAVE_GUARD_WORDS.title}
      description={LEAVE_GUARD_WORDS.description}
      cancelLabel={LEAVE_GUARD_WORDS.keep}
      confirmLabel={LEAVE_GUARD_WORDS.discard}
      onConfirm={() => {
        setPending(null);
        goOn(pending, true);
      }}
    />
  );
}
