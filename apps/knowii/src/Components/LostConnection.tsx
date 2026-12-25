import { useEffect } from 'react';
import { router } from '@inertiajs/react';
import { useAppData } from '@knowii/common';

export const LOST_CONNECTION = {
  summary: 'Could not reach the server',
  detail: 'Check your connection, then try again.',
} as const;

/**
 * The message for a visit without an answer: a click on a link or a form that is sent while the connection is lost, or an
 * answer with nothing in it, as a proxy gives when the application behind it does not run.
 *
 * Without it, Inertia says nothing in the first case, and opens its error dialog, an empty white panel, in the second one. A
 * load in the background (a live update) has no message: nobody waits for it, and it never opens the empty panel. The
 * page on the screen stays, so that the person can try again.
 *
 * In `main.tsx`, next to the toaster: the message shows on every page.
 */
export function LostConnection() {
  const { showToast } = useAppData();

  useEffect(() => {
    // The visit that the person waits for: Inertia has one at a time
    let waitedFor: string | null = null;
    const tell = () => {
      if (waitedFor !== null) {
        showToast({ severity: 'error', ...LOST_CONNECTION });
      }
    };
    const stops = [
      router.on('start', ({ detail: { visit } }) => {
        if (!visit.async) {
          waitedFor = visit.id;
        }
      }),
      router.on('finish', ({ detail: { visit } }) => {
        if (visit.id === waitedFor) {
          waitedFor = null;
        }
      }),
      router.on('networkError', (event) => {
        if (waitedFor !== null) {
          event.preventDefault();
          tell();
        }
      }),
      router.on('httpException', (event) => {
        const { data } = event.detail.response;
        if (typeof data === 'string' && data.trim() === '') {
          event.preventDefault();
          tell();
        }
      }),
    ];
    return () => stops.forEach((stop) => stop());
  }, [showToast]);

  return null;
}
