import {
  DELETE_USER_URL,
  DESTROY_OTHER_BROWSER_SESSIONS_URL,
  EMAIL_CHANGE_CANCEL_URL,
  EMAIL_CHANGE_RESEND_URL,
  EMAIL_VERIFICATION_URL,
  LOGIN_LINK_CONFIRM_URL,
  OIDC_CONFIRM_DELETION_URL,
  OIDC_CONFIRM_URL,
  OIDC_CONNECT_URL,
  TWO_FACTOR_CONFIRM_URL,
  TWO_FACTOR_DISABLE_URL,
  TWO_FACTOR_ENABLE_URL,
  USER_PROFILE_INFORMATION_UPDATE_URL,
  USER_PROFILE_PASSWORD_UPDATE_URL,
} from '@knowii/common';

/**
 * What the forms of the account settings send (#1580). The page has one long form with words, "Profile Information", and many small ones
 * next to it. The answer to these comes back to the page, so the words of the long form stay and nothing asks about them. A deletion
 * that works leaves the page, and its own dialog asked. `page-requests.spec.ts` holds that each request of the page is in a list.
 */
export const COMES_BACK_TO_THE_ACCOUNT = [
  USER_PROFILE_INFORMATION_UPDATE_URL,
  EMAIL_CHANGE_RESEND_URL,
  EMAIL_CHANGE_CANCEL_URL,
  EMAIL_VERIFICATION_URL,
  USER_PROFILE_PASSWORD_UPDATE_URL,
  TWO_FACTOR_ENABLE_URL,
  TWO_FACTOR_CONFIRM_URL,
  TWO_FACTOR_DISABLE_URL,
  DESTROY_OTHER_BROWSER_SESSIONS_URL,
  LOGIN_LINK_CONFIRM_URL,
  DELETE_USER_URL,
] as const;

/**
 * The page of the sign-in provider opens in the place of the account settings: the words would be lost, so the page asks first
 */
export const LEAVES_THE_ACCOUNT = [OIDC_CONNECT_URL, OIDC_CONFIRM_URL, OIDC_CONFIRM_DELETION_URL] as const;
