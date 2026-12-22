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
