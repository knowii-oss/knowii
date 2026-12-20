import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Button, Dialog } from '@/Components/ui';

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
}

/**
 * Whether a visit leaves the page that the person edits. A partial reload (the navigation of `CommunityShell` after a
 * change of the space tree) and a reload of the same address keep the page and its form: they pass
 */
export function visitLeavesPage(visit: { method: string; url: URL; only: string[]; except: string[] }, current: Location): boolean {
  if (visit.only.length > 0 || visit.except.length > 0) {
    return false;
  }
  return visit.method !== 'get' || visit.url.pathname !== current.pathname || visit.url.search !== current.search;
}

/**
 * Asks before a page with unsaved changes is left (#1421, design 6.4 point 7): a link of the page, of the navigation or
 * of the header (an Inertia visit) opens the question "Discard your changes?". "Keep editing" has the focus and keeps the
 * page; "Discard" goes on with the visit. A reload, a closed tab and an address typed in the browser get the standard
 * question of the browser (`beforeunload`), whose words a page cannot choose. Without changes, nothing asks.
 */
export function LeaveGuard({ when }: LeaveGuardProps) {
  // The address of the visit that waits for the answer
  const [pending, setPending] = useState<string | null>(null);
  // "Discard": the next visit goes on without a question
  const leaving = useRef(false);

  useEffect(() => {
    if (!when) {
      return;
    }
    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      // The older browsers need a value to ask
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', onBeforeUnload);
    const stop = router.on('before', (event) => {
      const { visit } = event.detail;
      if (leaving.current || !visitLeavesPage(visit, window.location)) {
        return;
      }
      event.preventDefault();
      setPending(visit.url.href);
    });

    return () => {
      window.removeEventListener('beforeunload', onBeforeUnload);
      stop();
    };
  }, [when]);

  const discard = () => {
    const url = pending;
    setPending(null);
    if (url !== null) {
      leaving.current = true;
      router.visit(url, {
        onFinish: () => {
          leaving.current = false;
        },
      });
    }
  };

  return (
    <Dialog
      open={pending !== null}
      onClose={() => setPending(null)}
      size="sm"
      title={LEAVE_GUARD_WORDS.title}
      description={LEAVE_GUARD_WORDS.description}
      footer={
        <>
          <Button variant="secondary" autoFocus onClick={() => setPending(null)}>
            {LEAVE_GUARD_WORDS.keep}
          </Button>
          <Button variant="danger" onClick={discard}>
            {LEAVE_GUARD_WORDS.discard}
          </Button>
        </>
      }
    />
  );
}
