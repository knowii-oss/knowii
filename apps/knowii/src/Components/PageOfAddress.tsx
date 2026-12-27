import type { ReactNode } from 'react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { focusNewPage } from '../page-title';
import { isLockedMeanwhile, isSamePage, keepsShell } from '../same-page';
import { ContentKeyContext } from './content-key';

/**
 * Starts the component of the page again when the address shows another space or another item. Inertia keeps the component
 * between two pages of one kind when the visit preserves the state: a link of the navigation, and "Back" after the history
 * was cleared (history-spaces.ts). A list, a form or an open dialog would then stay from the page before. The same page
 * (isSamePage) is never started again: what the person typed stays.
 *
 * Between two spaces (keepsShell), the layout and `CommunityShell` stay, and the shell starts its content again with the
 * key of the content.
 *
 * Each change of page also moves the focus to the title of the new page (focusNewPage), and only here: not a reload, a change of
 * a filter or a form that stays on its page. The first page of the document leaves the focus to the browser. The page keeps its
 * place, except when the lock page takes the place of an open page (isLockedMeanwhile): it is short, and starts at its top.
 *
 * Rendered once, around every page (main.tsx): a page needs no key of its own.
 */
export function PageOfAddress({ children }: { children: ReactNode }) {
  const page = usePage();
  const [shown, setShown] = useState({ page, pageKey: 0, contentKey: 0, locks: 0 });
  // During the render, so that the component of the page before never renders with the props of this one
  if (shown.page !== page) {
    const same = isSamePage(shown.page, page);
    setShown({
      page,
      pageKey: same || keepsShell(shown.page, page) ? shown.pageKey : shown.pageKey + 1,
      contentKey: same ? shown.contentKey : shown.contentKey + 1,
      locks: isLockedMeanwhile(shown.page, page) ? shown.locks + 1 : shown.locks,
    });
  }

  // Before the focus, so that a person sees the title that gets it
  useEffect(() => {
    if (shown.locks > 0) {
      window.scrollTo(0, 0);
    }
  }, [shown.locks]);

  const focused = useRef(shown.contentKey);
  // After the effects of the new page, which can give the focus to a place of their own
  useEffect(() => {
    if (focused.current === shown.contentKey) {
      return undefined;
    }
    focused.current = shown.contentKey;
    return focusNewPage();
  }, [shown.contentKey]);

  return (
    <ContentKeyContext value={shown.contentKey}>
      <Fragment key={shown.pageKey}>{children}</Fragment>
    </ContentKeyContext>
  );
}
