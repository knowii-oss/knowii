import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { ConfirmDialog } from '@/Components/ui';

export const LEAVE_GUARD_WORDS = {
  title: 'Discard your changes?',
  description: 'Your changes on this page are not saved yet.',
  keep: 'Keep editing',
  discard: 'Discard',
} as const;

export interface LeaveGuardProps {
  /**
   * The page holds changes that are not saved: give false while they are sent and once they are saved
   */
  when: boolean;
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

/**
 * Whether a visit leaves the page that the person edits. Only a partial reload (the navigation of `CommunityShell` after
 * a change of the space tree) keeps the page and its form: it passes. Any other visit, a full visit of the same address
 * too, mounts the page again and loses the changes
 */
export function visitLeavesPage(visit: { only: string[]; except: string[] }): boolean {
  return visit.only.length === 0 && visit.except.length === 0;
}

// A visit of leaveWithoutQuestion() starts
let passes = false;

/**
 * Leave a page whose subject is gone (a deleted community): there is nothing to keep, so no guard asks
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
 * second question: the full load that follows "Log out" gets no question of the browser. A reload, a closed tab and an
 * address typed in the browser get the standard question of the browser (`beforeunload`), whose words a page cannot
 * choose. Without changes, nothing asks.
 *
 * A known limit: the Back and Forward buttons of the browser leave the page without a question. The router changes the
 * page from its history without a "before" event, and the browser sends no `beforeunload` for a step in the history of
 * the same document. The editor of a program keeps its changes in the tab for this case (stored-draft.ts).
 */
export function LeaveGuard({ when, onDiscard }: LeaveGuardProps) {
  // The visit that waits for the answer
  const [pending, setPending] = useState<StoppedVisit | null>(null);
  // "Discard": the next visit goes on without a question
  const leaving = useRef(false);
  // "Discard" was the answer: the page goes, also by a full load (the answer of "Log out" loads the next page in full),
  // and the browser asks no second question. New changes after it ask again
  const discarded = useRef(false);

  useEffect(() => {
    if (!when) {
      return;
    }
    discarded.current = false;
    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      if (discarded.current) {
        return;
      }
      event.preventDefault();
      // The older browsers need a value to ask
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', onBeforeUnload);
    const stop = router.on('before', (event) => {
      const { visit } = event.detail;
      if (passes || leaving.current || !visitLeavesPage(visit)) {
        return;
      }
      event.preventDefault();
      setPending(replayOf(visit));
    });

    return () => {
      window.removeEventListener('beforeunload', onBeforeUnload);
      stop();
    };
  }, [when]);

  const discard = () => {
    const visit = pending;
    setPending(null);
    if (visit !== null) {
      onDiscard?.();
      leaving.current = true;
      discarded.current = true;
      // A visit that ends without leaving (cancelled, or without an answer) keeps the page and its changes: the question
      // of the browser comes back. Not at its end: the full load that follows "Log out" starts after it
      const stays = () => {
        discarded.current = false;
      };
      router.visit(visit.href, {
        ...visit.options,
        onCancel: stays,
        onNetworkError: stays,
        onFinish: () => {
          leaving.current = false;
        },
      });
    }
  };

  return (
    <ConfirmDialog
      open={pending !== null}
      onClose={() => setPending(null)}
      title={LEAVE_GUARD_WORDS.title}
      description={LEAVE_GUARD_WORDS.description}
      cancelLabel={LEAVE_GUARD_WORDS.keep}
      confirmLabel={LEAVE_GUARD_WORDS.discard}
      onConfirm={discard}
    />
  );
}
