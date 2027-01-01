import { useEffect } from 'react';
import type { ActiveVisit, Page } from '@inertiajs/core';
import { HttpNetworkError } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import {
  actionKey,
  actionWorked,
  couldNot,
  hearPageAccount,
  HttpStatus,
  pageAccountAnswered,
  useAppData,
  wordsOfRefusal,
} from '@knowii/common';
import { isServerFailure } from '@/Components/Spaces/refused-reload';
import { leavesThePage, wordsOfVisit } from '@/visit-action';

export const LOST_CONNECTION = {
  summary: 'Could not reach the server',
  detail: 'Check your connection, then try again.',
} as const;

export const EMPTY_ANSWER = {
  summary: 'The server gave an empty answer',
  detail: 'Try again.',
} as const;

/**
 * The server took the form, and the open page did not come back: nobody knows here what is saved
 */
export const PAGE_NOT_BACK = {
  summary: 'We could not load this page again',
  detail: 'Reload it to see what is saved.',
} as const;

export const notYet = (action: string): string => `We did not ${action} yet. Confirm your password, then try again.`;

/**
 * WARNING: aligned with ErrorPages::EXPIRED_FORM_ERROR (App\Support\ErrorPages)
 */
export const EXPIRED_FORM_ERROR = 'expired_form';

// What a proxy answers when the application behind it does not run
const NO_APPLICATION = [502, 503, 504];

// The page that asks for the password (`password.confirm`). This page is not the answer of the form
const ASKS_FIRST = 'Auth/ConfirmPassword';

// A page that the person opens has no name of its own: the next page that opens ends the message
const OPEN_A_PAGE = 'open a page';

const isEmpty = (data: unknown) => typeof data === 'string' && data.trim() === '';

const componentOf = (data: unknown): unknown => (typeof data === 'object' && data !== null && 'component' in data ? data.component : null);

const pathOf = (address: string): string => new URL(address, window.location.href).pathname;

// The page of an error that came in the place of the page that a form leads to (`isOfForm` of App\Support\ErrorPages): its path
const pathAfterForm = (data: unknown): string | null => {
  const { url, props } = data as { url?: unknown; props?: { isOfForm?: unknown } };
  return typeof url === 'string' && props?.isOfForm === false ? pathOf(url) : null;
};

/**
 * What the application says about a visit that did not work, in one place for every page and every form.
 *
 * 1. A form (a visit with another method than GET) hears of a success only when the server gave one. The page of an error,
 *    and another page than the open one, are no success (`leavesThePage` for a form that leaves). A refusal without words of the server
 *    gives "We could not save the post. Try again." (`inWords()`), and the open page stays, with what the person typed. When the server
 *    took the form and the page after it fails, the message never says that the form did not work: the error of another page shows
 *    (a sign-in that leads to a page that is gone), and the open page stays when it is the one that did not come back.
 * 2. No answer: a click on a link or a form that is sent while the connection is lost, or an answer with nothing in it. Without the
 *    message, Inertia says nothing in the first case, and opens its error dialog, an empty white panel, in the second one. The page
 *    on the screen stays, so that the person can try again.
 * 3. A form that came too late (419) comes back as an error of the form: the message shows here, also on the pages of the sign-in.
 * 4. The page belongs to another account than the one of now (ADR 0107): `PageOfAnotherAccount` says it, and the page stays.
 *
 * Each message goes when the same action works. One about a form also goes when another page opens: its form is gone. Only the visit that the person started speaks. A load in the background (a live
 * update) says nothing, and opens no empty panel. One that the server limits or cannot answer (a restart, a maintenance) leaves the
 * page as it is, with what the person typed. An error of the code goes on to the console.
 *
 * In `main.tsx`, next to the toaster: the message shows on every page.
 */
export function LostConnection() {
  const { showToast } = useAppData();

  useEffect(() => {
    // The answers that leave the page as it is
    const ignored = new WeakSet<object>();
    // The page on the screen, and the page of each form that a message is about
    let shownPath = window.location.pathname;
    const pathOfForm = new Map<string, string>();
    const onPage = ({ detail: { page } }: { detail: { page: Page } }) => {
      shownPath = pathOf(page.url);
      // After the password, the page of the form comes back
      if (page.component === ASKS_FIRST) {
        return;
      }
      for (const [action, path] of [...pathOfForm]) {
        if (path !== shownPath) {
          pathOfForm.delete(action);
          // Its form is gone: the message ends as if it worked
          actionWorked(action);
        }
      }
    };
    const stops = [
      router.on('start', (event) => {
        // The event gives the visit itself, with its callbacks: the global events of a failure do not say which visit failed
        const visit = event.detail.visit as ActiveVisit;
        const { onNetworkError, onHttpException, onSuccess, onError } = visit;
        const isForm = visit.method !== 'get';
        const openPath = window.location.pathname;
        const action = isForm ? actionKey(visit.method, visit.url.href) : OPEN_A_PAGE;
        const say = (message: { summary: string; detail?: string }, path = shownPath) => {
          if (isForm) {
            pathOfForm.set(action, path);
          }
          showToast({ severity: 'error', ...message, failedAction: action });
        };

        visit.onError = (errors) => {
          const expired = errors[EXPIRED_FORM_ERROR];
          if (typeof expired === 'string') {
            say({ summary: expired });
          }
          return onError(errors);
        };
        if (visit.async && !isForm) {
          visit.onSuccess = (page) => {
            pageAccountAnswered();
            return onSuccess(page);
          };
          // Without a network there is nothing to say, and nothing for the console: the next live update loads it again
          visit.onNetworkError = (error) => (onNetworkError(error) === false || error instanceof HttpNetworkError ? false : undefined);
          // Nobody asked for this load: the page of a limit (429) or of a failure does not take the place of the open page
          visit.onHttpException = (response) => {
            if (hearPageAccount(response.data, false)) {
              return false;
            }
            if (response.status === HttpStatus.TOO_MANY_REQUESTS || isServerFailure(response)) {
              ignored.add(response);
            }
            return onHttpException(response);
          };
          return;
        }

        let isRefused = false;
        visit.onSuccess = (page) => {
          if (isForm && isRefused) {
            return undefined;
          }
          pageAccountAnswered();
          if (isForm && page.component === ASKS_FIRST) {
            say({ summary: notYet(wordsOfVisit(visit)) }, openPath);
            return undefined;
          }
          actionWorked(action);
          return isForm && !leavesThePage(visit) && pathOf(page.url) !== openPath ? undefined : onSuccess(page);
        };
        // Inertia calls onNetworkError for each error of a visit, also for one of the code
        visit.onNetworkError = (error) => {
          const handled = onNetworkError(error);
          if (handled === false || !(error instanceof HttpNetworkError)) {
            return handled;
          }
          say(LOST_CONNECTION);
          return false;
        };
        visit.onHttpException = (response) => {
          isRefused = true;
          if (hearPageAccount(response.data, true)) {
            return false;
          }
          const handled = onHttpException(response);
          if (handled === false) {
            return false;
          }
          const hasNothing = isEmpty(response.data);
          if (hasNothing && NO_APPLICATION.includes(response.status)) {
            say(LOST_CONNECTION);
            return false;
          }
          if (isForm) {
            const component = componentOf(response.data);
            if (component !== null && component !== 'Error') {
              // A page of its own (a page without access) is the answer itself
              return handled;
            }
            const pathAfter = component === null ? null : pathAfterForm(response.data);
            if (pathAfter !== null) {
              actionWorked(action);
              if (pathAfter !== openPath) {
                return handled;
              }
              say(PAGE_NOT_BACK);
              return false;
            }
            say({ summary: wordsOfRefusal(response.status, response.data, couldNot(wordsOfVisit(visit))).message });
            return false;
          }
          if (!hasNothing) {
            return handled;
          }
          say(EMPTY_ANSWER);
          return false;
        };
      }),
      // Each new page, and a step back in the history
      router.on('beforeUpdate', onPage),
      router.on('navigate', onPage),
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
