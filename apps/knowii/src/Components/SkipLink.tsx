import type { MouseEvent } from 'react';

/**
 * The start of the content of a page
 */
export const MAIN_CONTENT_ID = 'main-content';
/**
 * On a page of a community, the start of the content after the navigation of the spaces
 */
export const SPACE_CONTENT_ID = 'space-content';

/**
 * Gives the focus to a part of the page that no person can reach with the keyboard, for this one time: with a lasting tabindex,
 * a click on any text in it would give it the focus. The page does not move.
 */
export function focusOnce(element: HTMLElement): void {
  element.tabIndex = -1;
  element.addEventListener('blur', () => element.removeAttribute('tabindex'), { once: true });
  element.focus({ preventScroll: true });
}

/**
 * "Skip to content" (#1598, WCAG 2.4.1): the first stop of the keyboard on a page, visible only while it has the focus. It
 * gives the focus to the content, after the bars and the navigation of the spaces: the next Tab is the first control there.
 */
export function SkipLink() {
  const skip = (event: MouseEvent) => {
    const content = document.getElementById(SPACE_CONTENT_ID) ?? document.getElementById(MAIN_CONTENT_ID);
    if (!content) {
      return;
    }
    // The address stays as it is: its part after "#" names a comment or a message
    event.preventDefault();
    focusOnce(content);
    content.scrollIntoView({ block: 'start' });
  };

  return (
    <a
      href={`#${MAIN_CONTENT_ID}`}
      onClick={skip}
      className="fixed top-2 left-2 z-50 flex min-h-11 -translate-y-20 items-center rounded-lg border border-border-strong bg-surface-elevated px-4 font-bold text-primary shadow-xl focus:translate-y-0"
    >
      Skip to content
    </a>
  );
}
