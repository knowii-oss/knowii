import { focusOnce, SPACE_CONTENT_ID } from '@/Components/SkipLink';
import { RETURN_DELAY_MS } from '@/Components/ui/use-return-focus';

/**
 * The title of the page, for the focus when the element that had it goes away: the start of the content. A title is not
 * focusable by itself: it gets tabIndex -1, like the titles that the pages focus after a delete (#1565).
 */
export function pageTitle(): HTMLElement | null {
  const title = document.querySelector<HTMLElement>('main h1') ?? document.querySelector<HTMLElement>('h1');
  if (title && !title.hasAttribute('tabindex')) {
    title.tabIndex = -1;
  }
  return title;
}

/**
 * The title of the part of the page that the address names ("/about#team-title"), or null
 */
function titleOfPlace(): HTMLElement | null {
  const id = window.location.hash.slice(1);
  const title = (id === '' ? null : document.getElementById(id))?.closest<HTMLElement>('main :is(h2, h3, h4)') ?? null;
  if (title && !title.hasAttribute('tabindex')) {
    title.tabIndex = -1;
  }
  return title;
}

/**
 * After a change of page, the focus goes to the title of the part that the address names, else to the title of the new page, or to its content when it has no title: a screen reader
 * says where the person is, one time, and the next Tab is in the content. The page does not move: the router chooses its place.
 *
 * A place that the new page chose keeps the focus: a field with autoFocus, the comment that the address names, a dialog.
 * Returns the stop.
 */
export function focusNewPage(): () => void {
  const main = document.querySelector<HTMLElement>('main');
  // On a page of a community, the navigation of the spaces is in `main` and can stay from the page before, with its focus
  const content = document.getElementById(SPACE_CONTENT_ID) ?? main;
  const move = () => {
    if (content?.contains(document.activeElement)) {
      return;
    }
    const title = titleOfPlace() ?? pageTitle();
    if (title) {
      title.focus({ preventScroll: true });
    } else if (main) {
      focusOnce(main);
    }
  };
  // A menu that closes is still in the document during its transition, also when the page is not inert any more
  if (!main?.closest('[inert]') && !document.querySelector('[role="dialog"]')) {
    move();
    return () => undefined;
  }
  // The menu that the person used closes, and gives the focus back to its button: after that. A dialog that is still open then
  // is one of the new page
  const timer = setTimeout(() => {
    if (!main?.closest('[inert]')) {
      move();
    }
  }, RETURN_DELAY_MS + 50);
  return () => clearTimeout(timer);
}
