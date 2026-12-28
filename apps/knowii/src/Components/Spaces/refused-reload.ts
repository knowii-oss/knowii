import { router } from '@inertiajs/react';
import type { ToastMessage } from '@knowii/common';
import { COMMUNITY_URL, HttpStatus, LONG_TOAST_LIFE } from '@knowii/common';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { isCurrentUrl } from '@/Components/ui';

/**
 * What the shell says when the page that was open is refused to the member (#1817)
 */
export const LOST_ACCESS_TEXT = 'You no longer have access to this page.';

/**
 * What the shell says when the server fails at a reload that nobody asked for: the page stays, with what the person typed
 */
export const NOT_REFRESHED_TEXT = 'This page could not refresh. It stays as it is.';

/**
 * What the shell says when a post is gone: it was deleted, or its space is gone too. The answer of the server does not say which
 */
export const POST_GONE_TEXT = 'This post is not here any more.';

/**
 * Where the member goes when the open page is gone, and what they read. The page of a program that the managers deleted or took back to
 * draft leads to the catalog, with the words of the program (#1868): the person lost no access. A post leads to the home of the
 * community and not to its space, because the space can be gone with it
 */
function placeAfter(response: RefusedAnswer, path: string, homeHref: string): { href: string; words: string } {
  const program = /^(\/community\/[^/]+)\/program\/[^/]+\/?$/.exec(path);
  if (response.status === HttpStatus.NOT_FOUND) {
    if (program?.[1] !== undefined) {
      return { href: `${program[1]}/programs`, words: PROGRAM_WORDS.programGone };
    }
    if (/^\/community\/[^/]+\/space\/[^/]+\/post\/[^/]+\/?$/.test(path)) {
      return { href: homeHref, words: POST_GONE_TEXT };
    }
  }
  return { href: homeHref, words: LOST_ACCESS_TEXT };
}

/**
 * An answer of the server that the router gives to `onHttpException`
 */
export interface RefusedAnswer {
  status: number;
  data: unknown;
}

/**
 * Whether the server refused the page that is open (403 or 404) with nothing better to show. The answer is then a plain
 * error, or the page `Error` (bootstrap/app.php). Another page is the answer itself, and the router shows it: the lock
 * page of a space (#1421) and the page without access (#1561), which are 403 answers too
 */
export function isPlainRefusal({ status, data }: RefusedAnswer): boolean {
  if (status !== HttpStatus.FORBIDDEN && status !== HttpStatus.NOT_FOUND) {
    return false;
  }
  const component = typeof data === 'object' && data !== null && 'component' in data ? data.component : null;
  return component === null || component === 'Error';
}

/**
 * Whether the server failed (500 or more, for example during a restart). A reload in the background then keeps the page
 */
export function isServerFailure({ status }: RefusedAnswer): boolean {
  return status >= HttpStatus.INTERNAL_SERVER_ERROR;
}

// Every reload of a page of a community shares these two: the shell and the program beside a page can be refused one after the other
let isLeaving = false;
let hasFailed = false;

/**
 * A reload worked, or a page starts: the next refusal and the next failure say it again
 */
export function reloadWorked(): void {
  isLeaving = false;
  hasFailed = false;
}

/**
 * The answer of the server to a reload that nobody asked for, when it is not the page: for `onHttpException`. A refusal says that
 * the access to the open page ended, for example because its space closed. The member then goes to the home of the community and
 * reads why (#1817; `placeAfter` for a program and a post), and the address of the refused page leaves the history. When the server fails, the page stays with what the
 * person typed. The lock page and the page without access show as they are.
 *
 * @param path The path of the page that asked. The member can be on another page when the answer comes
 * @returns False: it is done. Undefined: the router shows the answer
 */
export function handleRefusedReload(
  response: RefusedAnswer,
  { homeHref, path, showToast }: { homeHref: string; path: string; showToast: (toast: ToastMessage) => void },
): false | undefined {
  const isStillHere = window.location.pathname === path;
  if (isServerFailure(response)) {
    if (!hasFailed && isStillHere) {
      hasFailed = true;
      showToast({ severity: 'warn', summary: NOT_REFRESHED_TEXT });
    }
    return false;
  }
  if (!isPlainRefusal(response)) {
    return undefined;
  }
  // The access to the open page ended: the history of the tab keeps no page of before (history-spaces.ts), also when the member
  // keeps this page open to copy what they typed
  router.clearHistory();
  // The home itself is refused: the router shows the answer, there is no better page
  if (isCurrentUrl(homeHref, path)) {
    return undefined;
  }
  // Two reloads can be refused one after the other, and the member may be on another page already: one message
  if (!isLeaving && isStillHere) {
    isLeaving = true;
    const { href, words } = placeAfter(response, path, homeHref);
    showToast({ severity: 'info', summary: words, life: LONG_TOAST_LIFE });
    router.visit(href, {
      replace: true,
      // Also when the visit failed: the next refusal then tries again. A question of the page before the visit ("Keep editing")
      // stops it before it starts, so it gives no second message
      onFinish: () => {
        isLeaving = false;
      },
    });
  }
  return false;
}

/**
 * What a reload that nobody asked for does with its answer, for the options of a reload that starts now
 */
export function answersOfReload(communitySlug: string, showToast: (toast: ToastMessage) => void) {
  const path = window.location.pathname;
  return {
    onSuccess: reloadWorked,
    onHttpException: (response: RefusedAnswer) =>
      handleRefusedReload(response, { homeHref: route(COMMUNITY_URL, { communitySlug }), path, showToast }),
  };
}
