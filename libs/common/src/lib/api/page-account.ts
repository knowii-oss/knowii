/*
 * A page belongs to the account that opened it (ADR 0107). Each request of the page names that account, and the server carries it out for
 * this account only. When the browser has another sign-in meanwhile, the server refuses, and the person reads who is signed in now.
 */

/**
 * WARNING: aligned with AnswerOnlyTheAccountOfThePage::ACCOUNT_HEADER
 */
export const PAGE_ACCOUNT_HEADER = 'X-Knowii-Account';

/**
 * On a load that no person asked for: the open page stays, whatever the answer. WARNING: aligned with
 * AnswerOnlyTheAccountOfThePage::BACKGROUND_HEADER
 */
export const BACKGROUND_HEADER = 'X-Knowii-Background';

/**
 * WARNING: aligned with AnswerOnlyTheAccountOfThePage::SIGNED_IN_AS
 */
const SIGNED_IN_AS = 'signed_in_as';

/**
 * Who is signed in now: the name, or null when nobody is. Undefined: the page is of the account of now
 */
export type AccountOfNow = string | null | undefined;

type Listener = (now: AccountOfNow) => void;

let pageAccount: string | null = null;
let accountOfNow: AccountOfNow;
let wordsOfRefusedActions = new Set<unknown>();
const listeners = new Set<Listener>();

function tell(now: AccountOfNow): void {
  accountOfNow = now;
  wordsOfRefusedActions = new Set();
  listeners.forEach((listener) => listener(now));
}

/**
 * The account of the page that shows from now on: its cuid, or null for a visitor
 */
export function setPageAccount(cuid: string | null): void {
  if (cuid === pageAccount) {
    return;
  }
  pageAccount = cuid;
  pageAccountAnswered();
}

/**
 * What each request of the page sends. A page of a visitor names nobody
 */
export const pageAccountHeaders = (): Record<string, string> => (pageAccount === null ? {} : { [PAGE_ACCOUNT_HEADER]: pageAccount });

/**
 * Who is signed in, from the body of a refusal. Undefined: the refusal is about something else
 */
export function accountOfRefusal(body: unknown): AccountOfNow {
  const metadata = typeof body === 'object' && body !== null && 'metadata' in body ? body.metadata : null;
  if (typeof metadata !== 'object' || metadata === null || !(SIGNED_IN_AS in metadata)) {
    return undefined;
  }
  const name = metadata[SIGNED_IN_AS];
  return typeof name === 'string' ? name : null;
}

/**
 * Hear a refusal. The person reads about it once, and again each time that they press something
 *
 * @param isPress The person asked for it, and not the page by itself
 * @returns Whether the page belongs to another account
 */
export function hearPageAccount(body: unknown, isPress: boolean): boolean {
  const now = accountOfRefusal(body);
  // The answer can come after another page opened
  if (now === undefined || pageAccount === null) {
    return now !== undefined;
  }
  if (isPress || now !== accountOfNow) {
    tell(now);
  }
  return true;
}

/**
 * What a refused action says for itself, in words of its own. Where the page says it beside the field, it stays. As a message it would
 * say a second time what the person reads already (`isSaidByPageAccount`)
 */
export function saysOfPageAccount(words: string): void {
  wordsOfRefusedActions.add(words);
}

export const isSaidByPageAccount = (words: unknown): boolean => wordsOfRefusedActions.has(words);

/**
 * The server answered for the account of the page: what the person read is not true any more
 */
export function pageAccountAnswered(): void {
  if (accountOfNow !== undefined) {
    tell(undefined);
  }
}

/**
 * @returns Stops listening
 */
export function onAccountOfNow(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}
