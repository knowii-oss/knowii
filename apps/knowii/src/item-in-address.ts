import { router } from '@inertiajs/react';
import { COMMENT_QUERY_PARAM, commentHash, MESSAGE_QUERY_PARAM, messageAnchor } from './Components/Notifications/notification-link';

/*
 * The address of an email names a comment or a message twice: after the "#" and in its query (ItemAddress.php). After the
 * sign-in only the query is left, because a browser never sends the part after "#" to the server. Inertia shows the top of a
 * new page when its address has no "#", after the page moved to the comment. So the address gets its "#" back before the page
 * is shown: the comment or the message is in view, as with a link of a signed-in member.
 */

const NAMED_ITEMS: readonly (readonly [string, (cuid: string) => string])[] = [
  [COMMENT_QUERY_PARAM, commentHash],
  [MESSAGE_QUERY_PARAM, messageAnchor],
];

/**
 * The address with the "#" of the comment or of the message that its query names. An address with a "#" does not change
 */
export function withItemHash(address: string): string {
  const url = new URL(address, window.location.origin);
  const named = NAMED_ITEMS.find(([parameter]) => url.searchParams.get(parameter));
  if (url.hash !== '' || !named) {
    return address;
  }
  const [parameter, anchorOf] = named;

  return `${url.pathname}${url.search}#${encodeURIComponent(anchorOf(url.searchParams.get(parameter) ?? ''))}`;
}

/**
 * Whether the browser shows this address already: a page that loads again keeps its address
 */
function isShown(address: string): boolean {
  const url = new URL(address, window.location.origin);

  return url.pathname === window.location.pathname && url.search === window.location.search;
}

/**
 * Watch the address of each page that a visit brings, through the event `beforeUpdate` of Inertia, which fires before the
 * page goes in the history and on the screen. Call it once, before the application starts. It returns the stop
 */
export function startItemsInAddresses(): () => void {
  return router.on('beforeUpdate', (event) => {
    const { page } = event.detail;
    if (!isShown(page.url)) {
      page.url = withItemHash(page.url);
    }
  });
}
