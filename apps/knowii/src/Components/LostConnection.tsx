import { useEffect } from 'react';
import type { ActiveVisit } from '@inertiajs/core';
import { HttpNetworkError } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { HttpStatus, useAppData } from '@knowii/common';

export const LOST_CONNECTION = {
  summary: 'Could not reach the server',
  detail: 'Check your connection, then try again.',
} as const;

export const EMPTY_ANSWER = {
  summary: 'The server gave an empty answer',
  detail: 'Try again.',
} as const;

// What a proxy answers when the application behind it does not run
const NO_APPLICATION = [502, 503, 504];

const isEmpty = (data: unknown) => typeof data === 'string' && data.trim() === '';

/**
 * The message for a visit without an answer: a click on a link or a form that is sent while the connection is lost, or an
 * answer with nothing in it. Without it, Inertia says nothing in the first case, and opens its error dialog, an empty white
 * panel, in the second one. The page on the screen stays, so that the person can try again.
 *
 * Only the visit that the person started speaks. A load in the background (a live update) says nothing, and opens no empty
 * panel. One that the server limits leaves the page as it is, with what the person typed. An error of the code goes on to the console.
 *
 * In `main.tsx`, next to the toaster: the message shows on every page.
 */
export function LostConnection() {
  const { showToast } = useAppData();

  useEffect(() => {
    // The answers that leave the page as it is
    const ignored = new WeakSet<object>();
    const stops = [
      router.on('start', (event) => {
        // The event gives the visit itself, with its callbacks: the global events of a failure do not say which visit failed
        const visit = event.detail.visit as ActiveVisit;
        const { onNetworkError, onHttpException } = visit;
        if (visit.async) {
          // Nobody asked for this load: the page of a limit (429) does not take the place of the open page
          visit.onHttpException = (response) => {
            if (response.status === HttpStatus.TOO_MANY_REQUESTS) {
              ignored.add(response);
            }
            return onHttpException(response);
          };
          return;
        }
        // Inertia calls onNetworkError for each error of a visit, also for one of the code
        visit.onNetworkError = (error) => {
          const handled = onNetworkError(error);
          if (handled === false || !(error instanceof HttpNetworkError)) {
            return handled;
          }
          showToast({ severity: 'error', ...LOST_CONNECTION });
          return false;
        };
        visit.onHttpException = (response) => {
          const handled = onHttpException(response);
          if (handled === false || !isEmpty(response.data)) {
            return handled;
          }
          showToast({ severity: 'error', ...(NO_APPLICATION.includes(response.status) ? LOST_CONNECTION : EMPTY_ANSWER) });
          return false;
        };
      }),
      router.on('httpException', (event) => {
        if (isEmpty(event.detail.response.data) || ignored.has(event.detail.response)) {
          event.preventDefault();
        }
      }),
    ];
    return () => stops.forEach((stop) => stop());
  }, [showToast]);

  return null;
}
