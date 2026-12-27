import type { ApiResult, Community, Program, ProgramStep, ToastMessage } from '@knowii/common';
import { HttpStatus, knowiiApiClient, LOGIN_URL, LONG_TOAST_LIFE, PROGRAM_URL, PROGRAMS_URL } from '@knowii/common';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { isTried } from './program-steps';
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
 * It says why nothing changed, and nothing else on the page does: it stays longer than a usual message
 *
 * @param what What did not happen, as a sentence: "Step 1 is not marked as done."
 */
export function refusalToast(refusal: Refusal, what: string): ToastMessage {
  switch (refusal.status) {
    case 0:
      return { severity: 'error', summary: what, detail: refusalText(refusal), life: LONG_TOAST_LIFE };
    case HttpStatus.UNAUTHORIZED:
      return {
        severity: 'error',
        summary: PROGRAM_WORDS.signedOut(what),
        action: signIn(),
        life: LONG_TOAST_LIFE,
      };
    default:
      return { severity: 'error', summary: refusalText(refusal), life: LONG_TOAST_LIFE };
  }
}

/**
 * What a person marked is closed or gone: the mark comes back, and only this message says why. So it stays long enough to read
 */
export function outdatedToast(summary: string): ToastMessage {
  return { severity: 'error', summary, life: LONG_TOAST_LIFE };
}

/**
 * Why the mark of one step did not work. The words of a closed step are about the step, the same for each reader: one that only
 * its free preview opened is not free any more (#1881)
 */
export function markRefusalToast(refusal: Refusal, what: string, step: Pick<ProgramStep, 'type' | 'free_preview'>): ToastMessage {
  switch (refusal.status) {
    case HttpStatus.NOT_FOUND:
      return outdatedToast(PROGRAM_WORDS.stepGone);
    case HttpStatus.FORBIDDEN:
      return outdatedToast(
        step.free_preview ? FREE_PREVIEW_WORDS.notFree(step.type === 'lesson' ? 'lesson' : 'page') : PROGRAM_WORDS.stepClosed,
      );
    default:
      return refusalToast(refusal, what);
  }
}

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
 * Whether the server refused a mark because the whole program is a draft again, or is gone
 */
export async function isProgramClosed(communityCuid: string, programCuid: string, { status }: Refusal): Promise<boolean> {
  if (status !== HttpStatus.NOT_FOUND) {
    return false;
  }
  const now = await knowiiApiClient.communities.programs.get(communityCuid, programCuid);
  return !now.ok && isOutdated(now);
}

/**
 * The way to the page of the program. There, a message needs no link to it
 */
export function programAction(community: Pick<Community, 'slug'>, program: Pick<Program, 'slug'>): Pick<ToastMessage, 'action'> {
  const href = route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug });
  const isHere = new URL(href, window.location.href).pathname === window.location.pathname;
  return isHere ? {} : { action: { label: PROGRAM_WORDS.openProgram, href } };
}

/**
 * The page of the program has "Start this program"
 */
export const leftToast = (community: Pick<Community, 'slug'>, program: Pick<Program, 'slug'>): ToastMessage => ({
  severity: 'info',
  summary: PROGRAM_WORDS.youLeft,
  ...programAction(community, program),
});

/**
 * The program is archived, a draft again, or gone. The catalog has the programs that are open
 */
export const closedToast = (community: Pick<Community, 'slug'>): ToastMessage => ({
  severity: 'info',
  summary: PROGRAM_WORDS.notOpenNow,
  action: { label: PROGRAM_WORDS.openPrograms, href: route(PROGRAMS_URL, { communitySlug: community.slug }) },
});

/**
 * For a person who tried the program and does not any more (#1881): they got the access, the program is archived, or the page is not
 * a step now. The server gives a way in for a published program only
 */
export function triedToast(community: Pick<Community, 'slug'>, program: Program): ToastMessage {
  if (program.can_start) {
    return { severity: 'success', summary: PROGRAM_WORDS.canStartNow(program.title), ...programAction(community, program) };
  }
  return isTried(program) || program.progress?.started_at
    ? { severity: 'info', summary: PROGRAM_WORDS.notAStep, ...programAction(community, program) }
    : closedToast(community);
}

/**
 * The page reads the program again and gets none. The server gives the same answer for each reason, so this asks once more: the
 * person signed out or left the program in another tab, the program is not open now, or this page is not a step of it any more
 *
 * @param wasTried The person tried the program, so they had nothing to leave (#1881)
 */
export async function showWhyGone(
  showToast: (toast: ToastMessage) => void,
  community: Pick<Community, 'cuid' | 'slug'>,
  programCuid: string,
  wasTried = false,
): Promise<void> {
  const now = await knowiiApiClient.communities.programs.get(community.cuid, programCuid);
  if (now.ok) {
    const started: ToastMessage = { severity: 'info', summary: PROGRAM_WORDS.notYourStep };
    const followed = now.data.progress?.started_at ? started : leftToast(community, now.data);
    showToast(wasTried ? triedToast(community, now.data) : followed);
  } else if (now.status === HttpStatus.UNAUTHORIZED) {
    await showRefusal(showToast, now, { severity: 'warn', summary: PROGRAM_WORDS.youAreSignedOut, action: signIn() });
  } else {
    // Without an answer, nobody knows why
    showToast(isOutdated(now) ? closedToast(community) : { severity: 'warn', summary: refusalText(now) });
  }
}
