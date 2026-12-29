/**
 * The texts of the error page (#1574). The status code stays the HTTP status of the answer: the page names the case in
 * words, without the number.
 */

export type ErrorStatus = 403 | 404 | 419 | 429 | 500 | 503;

export interface ErrorTexts {
  /**
   * The heading of the page and the title of the document
   */
  title: string;
  /**
   * What happened, in one line, with `:name` for the name of the instance
   */
  reason: string;
}

/**
 * WARNING: aligned with ErrorPages::TEXTS (App\Support\ErrorPages), which has the page that needs no application
 */
export const ERROR_TEXTS: Record<ErrorStatus, ErrorTexts> = {
  403: { title: 'No access', reason: 'You do not have access to this page.' },
  404: { title: 'Page not found', reason: 'This page does not exist, or it moved.' },
  419: { title: 'Page expired', reason: 'This page was open for too long. Open it again, then try again.' },
  429: { title: 'Too many requests', reason: 'That was too many requests in a short time. Wait a little, then try again.' },
  500: { title: 'Server error', reason: 'Something went wrong on our side. Try again in a minute.' },
  503: { title: 'Under maintenance', reason: ':name is under maintenance. Come back in a few minutes.' },
};

/**
 * The texts of a status. The server renders the page only for the statuses above: any other one gets the texts of 500
 */
export function errorTexts(status: number, instanceName: string): ErrorTexts {
  const texts = status in ERROR_TEXTS ? ERROR_TEXTS[status as ErrorStatus] : ERROR_TEXTS[500];
  // A function: a name can hold `$&`, which has a meaning in a text
  return { ...texts, reason: texts.reason.replace(':name', () => instanceName) };
}

/**
 * The first button of an error that can go away by itself
 */
export const ERROR_TRY_AGAIN = 'Try again';

/**
 * The button for a signed-in person: the start page, where they see their communities (the same target as the page without
 * access, #1561)
 */
export const ERROR_MEMBER_LINK = 'Go to your communities';

/**
 * The button for a visitor
 */
export const ERROR_VISITOR_LINK = 'Go to the home page';
