import type { ApiResult, Community, Program, ToastMessage } from '@knowii/common';
import { HttpStatus, knowiiApiClient, LOGIN_URL, PROGRAM_URL } from '@knowii/common';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { PROGRAM_WORDS } from './program-words';

export type Refusal = Extract<ApiResult<never>, { ok: false }>;

// An expired page (Laravel)
const PAGE_EXPIRED = 419;

/**
 * Whether the page is older than the program: a manager took the step out, or closed it for this person (#1864)
 */
export const isOutdated = ({ status }: Refusal): boolean => status === HttpStatus.NOT_FOUND || status === HttpStatus.FORBIDDEN;

/**
 * What happened, in the words of the application. The text of the server stays only for what the server alone knows: a rule of
 * the program that refuses the change
 */
export function refusalText({ status, message }: Refusal): string {
  if (status >= HttpStatus.INTERNAL_SERVER_ERROR) {
    return PROGRAM_WORDS.didNotWork;
  }
  switch (status) {
    case 0:
      return `${LOST_CONNECTION.summary}. ${LOST_CONNECTION.detail}`;
    case HttpStatus.UNAUTHORIZED:
      return PROGRAM_WORDS.signInFirst;
    case HttpStatus.FORBIDDEN:
      return PROGRAM_WORDS.notAllowed;
    case HttpStatus.NOT_FOUND:
      return PROGRAM_WORDS.programGone;
    case PAGE_EXPIRED:
      return PROGRAM_WORDS.pageTooOld;
    case HttpStatus.TOO_MANY_REQUESTS:
      return PROGRAM_WORDS.tooMany;
    default:
      return message;
  }
}

const signIn = () => ({ label: PROGRAM_WORDS.signIn, href: route(LOGIN_URL) });

/**
 * @param what What did not happen, as a sentence: "Step 1 is not marked as done."
 */
export function refusalToast(refusal: Refusal, what: string): ToastMessage {
  switch (refusal.status) {
    case 0:
      return { severity: 'error', ...LOST_CONNECTION };
    case HttpStatus.UNAUTHORIZED:
      return {
        severity: 'error',
        summary: PROGRAM_WORDS.signedOut(what),
        action: signIn(),
      };
    default:
      return { severity: 'error', summary: refusalText(refusal) };
  }
}

/**
 * Why the mark of one step did not work
 */
export const markRefusalToast = (refusal: Refusal, what: string): ToastMessage =>
  isOutdated(refusal)
    ? { severity: 'error', summary: refusal.status === HttpStatus.NOT_FOUND ? PROGRAM_WORDS.stepGone : PROGRAM_WORDS.stepClosed }
    : refusalToast(refusal, what);

/**
 * Shows the message of a refusal. The sign-in leads back to the last page that this browser asked for without a session. A page
 * that visitors can read never sends to the sign-in by itself, so this page is asked for once before the link shows
 */
export async function showRefusal(showToast: (toast: ToastMessage) => void, { status }: Refusal, toast: ToastMessage): Promise<void> {
  if (status === HttpStatus.UNAUTHORIZED) {
    await fetch(window.location.href, { headers: { Accept: 'text/html' } }).catch(() => undefined);
  }
  showToast(toast);
}

/**
 * The program as it is now, when the server refused a mark because the person left the program in another place. Null: another
 * reason
 */
export async function leftProgram(communityCuid: string, programCuid: string, { status }: Refusal): Promise<Program | null> {
  if (status !== HttpStatus.UNPROCESSABLE_ENTITY) {
    return null;
  }
  const now = await knowiiApiClient.communities.programs.get(communityCuid, programCuid);
  return now.ok && !now.data.progress?.started_at ? now.data : null;
}

/**
 * The page of the program has "Start this program". There, the message needs no link to it
 */
export function leftToast(community: Pick<Community, 'slug'>, program: Pick<Program, 'slug'>): ToastMessage {
  const href = route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug });
  const isHere = new URL(href, window.location.href).pathname === window.location.pathname;
  return {
    severity: 'info',
    summary: PROGRAM_WORDS.youLeft,
    ...(isHere ? {} : { action: { label: PROGRAM_WORDS.openProgram, href } }),
  };
}

/**
 * The page reads the program again and gets none. The server gives the same answer for each reason, so this asks once more: the
 * person signed out or left the program in another tab, or this page is not a step of it any more
 */
export async function showWhyGone(
  showToast: (toast: ToastMessage) => void,
  community: Pick<Community, 'cuid' | 'slug'>,
  programCuid: string,
): Promise<void> {
  const now = await knowiiApiClient.communities.programs.get(community.cuid, programCuid);
  if (now.ok && !now.data.progress?.started_at) {
    showToast(leftToast(community, now.data));
  } else if (!now.ok && now.status === HttpStatus.UNAUTHORIZED) {
    await showRefusal(showToast, now, { severity: 'warn', summary: PROGRAM_WORDS.youAreSignedOut, action: signIn() });
  } else {
    showToast({ severity: 'info', summary: PROGRAM_WORDS.notYourStep });
  }
}
