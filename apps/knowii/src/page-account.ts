import axios from 'axios';
import { http, router } from '@inertiajs/react';
import { BACKGROUND_HEADER, hearPageAccount, pageAccountHeaders } from '@knowii/common';
import { wordsOfFailedRequest } from './refusal-words';

/**
 * The sign-in leads back to the last page that this browser asked for without a session. A page that visitors can read never sends to the
 * sign-in by itself, so this page is asked for once, as a visitor, before the sign-in opens. Only for the person who wants to come back
 * here: the next sign-in of this browser can be the one of somebody else
 */
export const comeBackHereAfterSignIn = (): Promise<unknown> =>
  fetch(window.location.href, { headers: { Accept: 'text/html' } }).catch(() => undefined);

/**
 * Every way from a page to the server names the account of the page (ADR 0107): the visits and the forms of Inertia, and axios, which the
 * password question uses. The client of the API (`send()` of api-result.ts) and the live connection (bootstrap.ts) do it by themselves.
 * `page-account.spec.ts` refuses a request that goes another way. Call it once, before the application starts
 */
export function startPageAccount(): void {
  http.onRequest((config) => ({ ...config, headers: { ...config.headers, ...pageAccountHeaders() } }));
  router.on('before', ({ detail: { visit } }) => {
    if (visit.async) {
      visit.headers = { ...visit.headers, [BACKGROUND_HEADER]: 'true' };
    }
  });

  axios.interceptors.request.use((config) => {
    config.headers.set(pageAccountHeaders());
    return config;
  });
  axios.interceptors.response.use(undefined, (error: unknown) => {
    if (axios.isAxiosError(error)) {
      hearPageAccount(error.response?.data, error.config?.method !== 'get', wordsOfFailedRequest(error, ''));
    }
    return Promise.reject(error);
  });
}
