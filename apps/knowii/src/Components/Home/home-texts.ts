/**
 * The texts of the home page (#1574). The page stays short: it also stands alone on an instance that a person hosts.
 */

/**
 * No name of its own: the tab has the name of the site alone (`documentTitle`). "Home" is the start page of a member (#1580)
 */
export const HOME_TITLE = '';

export const HOME_HEADING = "A place for your community's knowledge, ideas and inspiration";

/**
 * What a person can do, in two lines: only what the product has today
 */
export const HOME_LINES = [
  'Talk in discussion and chat spaces, and in direct messages.',
  'Share and keep resources and pages, and learn with courses.',
] as const;

export const HOME_SIGN_UP = 'Sign up';

/**
 * The first page after a person deleted their account (#1910)
 */
export const HOME_ACCOUNT_DELETED = 'Your account is deleted.';

export const HOME_SIGN_IN = 'Sign in';

/**
 * In place of both, for a signed-in person
 */
export const HOME_MEMBER_LINK = 'Go to your communities';
// A person who did not verify their address: nothing else opens for them (#1580)
export const HOME_UNVERIFIED_LINK = 'Verify your email address';

/**
 * In place of "Sign up", when the instance does not take new accounts
 */
export const HOME_SIGN_UP_CLOSED = 'Sign-up is closed for now.';
