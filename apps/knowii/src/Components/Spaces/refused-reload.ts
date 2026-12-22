import { HttpStatus } from '@knowii/common';

/**
 * What the shell says when the page that was open is refused to the member (#1817)
 */
export const LOST_ACCESS_TEXT = 'You no longer have access to this page.';

/**
 * How long the message stays: it explains why the member is on another page, as a message after a redirect
 */
export const LOST_ACCESS_TOAST_LIFE = 8000;

/**
 * What the shell says when the server fails at a reload that nobody asked for: the page stays, with what the person typed
 */
export const NOT_REFRESHED_TEXT = 'This page could not refresh. It stays as it is.';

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
