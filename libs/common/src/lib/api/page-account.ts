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
// What the refused requests say in words of their own, and whether the person read about the account since then
let wordsOfRefusedRequests = new Map<unknown, boolean>();
let waiting = new Set<() => void>();
const listeners = new Set<Listener>();

function tell(now: AccountOfNow): void {
  accountOfNow = now;
  wordsOfRefusedRequests = new Map();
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
  // What waits for an answer waits for the account of the page before
  waiting = new Set();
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
 * @param words What the refused request says for itself. Where the page says it beside a field, it stays. As a message it would say a
 *   second time what the person reads already (`isSaidByPageAccount()`)
 * @returns Whether the page belongs to another account
 */
export function hearPageAccount(body: unknown, isPress: boolean, words?: string): boolean {
  const now = accountOfRefusal(body);
  // The answer can come after another page opened
  if (now === undefined || pageAccount === null) {
    return now !== undefined;
  }
  const tells = isPress || now !== accountOfNow;
  if (tells) {
    tell(now);
  }
  if (words !== undefined) {
    wordsOfRefusedRequests.set(words, tells);
  }
  return true;
}

export const isSaidByPageAccount = (words: unknown): boolean => wordsOfRefusedRequests.has(words);

/**
 * A message with these words does not show. A load can be a press too ("Show older messages"), and its message says so: when nobody read
 * about the account since that load, the person reads about it again
 */
export function sayPageAccountInstead(words: unknown): void {
  if (wordsOfRefusedRequests.get(words) === false) {
    wordsOfRefusedRequests.set(words, true);
    listeners.forEach((listener) => listener(accountOfNow));
  }
}

/**
 * The server answered for the account of the page: what the person read is not true any more
 */
export function pageAccountAnswered(): void {
  if (accountOfNow !== undefined) {
    tell(undefined);
  }
  const callbacks = waiting;
  waiting = new Set();
  callbacks.forEach((callback) => callback());
}

/**
 * Call back one time, at the next answer for the account of the page
 */
export function atNextAnswerForPageAccount(callback: () => void): void {
  waiting.add(callback);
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
