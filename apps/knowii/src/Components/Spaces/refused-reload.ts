import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import type { ToastMessage } from '@knowii/common';
import { COMMUNITY_URL, HttpStatus, LONG_TOAST_LIFE } from '@knowii/common';
import { COHORT_WORDS } from '@/Components/Programs/cohort-words';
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
 * What the page of a post says when the live message of its delete comes: its space is still there
 */
export const POST_DELETED_TEXT = 'This post was deleted';

/**
 * What the shell says when a post is gone: it was deleted, or its space is gone too. The answer of the server does not say which
 */
export const POST_GONE_TEXT = 'This post is not here any more.';

/**
 * What the shell says when an event is gone, for the same reason
 */
export const EVENT_GONE_TEXT = 'This event is not here any more.';

/**
 * What the shell says when a page or a lesson is gone, for the same reason: both have the address of a page
 */
export const PAGE_GONE_TEXT = 'This page is not here any more.';

/**
 * The items of a space whose page can be gone, by their word in the address
 */
const GONE_TEXTS = { post: POST_GONE_TEXT, event: EVENT_GONE_TEXT, page: PAGE_GONE_TEXT } as const;

/**
 * Where the member goes when the open page is gone, and what they read. The page of a program that the managers deleted or took back to
 * draft leads to the catalog, with the words of the program (#1868): the person lost no access. A post, an event and a page lead to the
 * home of the community and not to their space, because the space can be gone with them
 */
function placeAfter(response: RefusedAnswer, path: string, homeHref: string): { href: string; words: string } {
  const program = /^(\/community\/[^/]+)\/program\/[^/]+(?:\/cohorts\/new)?\/?$/.exec(path);
  if (response.status === HttpStatus.NOT_FOUND) {
    // A place that was taken back, or a cohort that was deleted: its program is still there (#2063)
    const programOfCohort = /^(\/community\/[^/]+\/program\/[^/]+)\/cohort\/[^/]+(?:\/(?:edit|host))?\/?$/.exec(path)?.[1];
    if (programOfCohort !== undefined) {
      return { href: programOfCohort, words: COHORT_WORDS.gone };
    }
    if (program?.[1] !== undefined) {
      return { href: `${program[1]}/programs`, words: PROGRAM_WORDS.programGone };
    }
    const item = /^\/community\/[^/]+\/space\/[^/]+\/(post|event|page)\/[^/]+\/?$/.exec(path)?.[1];
    if (item !== undefined) {
      return { href: homeHref, words: GONE_TEXTS[item as keyof typeof GONE_TEXTS] };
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

// Every way out of a page of a community shares these two: the shell, the program beside a page and the live message of a delete can come
// one after the other
let isLeaving = false;
let hasFailed = false;

/**
 * A reload worked, or a page starts: the next refusal and the next failure say it again
 */
export function reloadWorked(): void {
  isLeaving = false;
  hasFailed = false;
}

interface GonePage {
  href: string;
  words: string;
  showToast: (toast: ToastMessage) => void;
  visit?: VisitOptions;
}

/**
 * The one way out of a page that is gone: the first one that knows it says why and leaves, and the ones after it do nothing. A second
 * visit would stop the first one, and the person would read two messages. The address of the page leaves the history. Also for a person
 * whose own act takes the page away (#2063): its live event can come before the next page
 */
export function leaveGonePage({ href, words, showToast, visit }: GonePage): void {
  if (isLeaving) {
    return;
  }
  isLeaving = true;
  showToast({ severity: 'info', summary: words, life: LONG_TOAST_LIFE });
  router.visit(href, {
    ...visit,
    replace: true,
    // Also when the visit failed: the next refusal then tries again. A question of the page before the visit ("Keep editing")
    // stops it before it starts, so it gives no second message
    onFinish: () => {
      isLeaving = false;
    },
  });
}

/**
 * The answer of the server to a reload that nobody asked for, when it is not the page: for `onHttpException`. A refusal says that
 * the access to the open page ended, for example because its space closed. The member then goes to the home of the community and
 * reads why (#1817; `placeAfter` for a program, a post, an event and a page), and the address of the refused page leaves the history. When the
 * server fails, the page stays with what the person typed. The lock page and the page without access show as they are.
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
  if (isStillHere) {
    leaveGonePage({ ...placeAfter(response, path, homeHref), showToast });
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
