import type { ReactNode } from 'react';
import { Fragment, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { isSamePage } from '../same-page';

/**
 * Starts the component of the page again when the address shows another space or another item. Inertia keeps the component
 * between two pages of one kind when the visit preserves the state: a link of the navigation, and "Back" after the history
 * was cleared (history-spaces.ts). A list, a form or an open dialog would then stay from the page before. The same page
 * (isSamePage) is never started again: what the person typed stays.
 *
 * Rendered once, around every page (main.tsx): a page needs no key of its own.
 */
export function PageOfAddress({ children }: { children: ReactNode }) {
  const page = usePage();
  const [shown, setShown] = useState({ page, key: 0 });
  // During the render, so that the component of the page before never renders with the props of this one
  if (shown.page !== page) {
    setShown({ page, key: isSamePage(shown.page, page) ? shown.key : shown.key + 1 });
  }

  return <Fragment key={shown.key}>{children}</Fragment>;
}
