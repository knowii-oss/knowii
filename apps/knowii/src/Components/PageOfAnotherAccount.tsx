import type { MouseEvent, ReactNode } from 'react';
import { useEffect } from 'react';
import { router } from '@inertiajs/react';
import { actionWorked, LOGIN_URL, onAccountOfNow, useAppData } from '@knowii/common';
import { sentence } from '@/Components/ui';
import { comeBackHereAfterSignIn } from '@/page-account';

export const PAGE_ACCOUNT_WORDS = {
  // Two accounts of one person can have the same name
  signedInAs: (name: string): ReactNode => sentence`This browser is signed in with another account now: ${name}`,
  signedOut: 'You are signed out in this browser',
  detail: 'Nothing goes out from this page any more. Copy the words that you want to keep, then go on.',
  goOnAs: (name: string): string => `Go on as \u2068${name}\u2069`,
  signIn: 'Sign in',
} as const;

const PAGE_ACCOUNT_ACTION = 'page account';

// The sign-in leads back to this page only for the person who goes to it from here
function signIn(event: MouseEvent): void {
  const isAsked = comeBackHereAfterSignIn();
  // In a new tab or window: the browser opens it, and this page stays
  if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
    return;
  }
  event.preventDefault();
  void isAsked.then(() => router.visit(route(LOGIN_URL)));
}

/**
 * Says that the page belongs to another account than the one of the browser now (ADR 0107), with one way on. The page stays, so that the
 * person can copy what they typed. "Go on" is a visit to the same address: the server answers it with a full load, and a page with words
 * that are not sent asks first (`LeaveGuard`), so the message stays until the page is gone. It goes when the account of the page is
 * signed in again.
 *
 * In `main.tsx`, next to the toaster
 */
export function PageOfAnotherAccount() {
  const { showToast } = useAppData();

  useEffect(
    () =>
      onAccountOfNow((name) => {
        if (name === undefined) {
          actionWorked(PAGE_ACCOUNT_ACTION);
          return;
        }
        showToast({
          severity: 'error',
          summary: name === null ? PAGE_ACCOUNT_WORDS.signedOut : PAGE_ACCOUNT_WORDS.signedInAs(name),
          detail: PAGE_ACCOUNT_WORDS.detail,
          action:
            name === null
              ? { label: PAGE_ACCOUNT_WORDS.signIn, href: route(LOGIN_URL), staysAfterPress: true, onPress: signIn }
              : { label: PAGE_ACCOUNT_WORDS.goOnAs(name), href: window.location.href, staysAfterPress: true },
          failedAction: PAGE_ACCOUNT_ACTION,
        });
      }),
    [showToast],
  );

  return null;
}
