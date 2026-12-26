import type { ApiResult, ToastMessage } from '@knowii/common';
import { HttpStatus } from '@knowii/common';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { PROGRAM_WORDS } from './program-words';

export type Refusal = Extract<ApiResult<never>, { ok: false }>;

/**
 * Whether the page is older than the program: a manager took the step out, or closed it for this person (#1864)
 */
export const isOutdated = ({ status }: Refusal): boolean => status === HttpStatus.NOT_FOUND || status === HttpStatus.FORBIDDEN;

/**
 * Without an answer, the message of the call says only what did not work: say what to do, as the rest of the application does
 */
export const refusalToast = ({ status, message }: Refusal): ToastMessage =>
  status === 0 ? { severity: 'error', ...LOST_CONNECTION } : { severity: 'error', summary: message };

/**
 * Why the mark of one step did not work
 */
export const markRefusalToast = (refusal: Refusal): ToastMessage =>
  isOutdated(refusal)
    ? { severity: 'error', summary: refusal.status === HttpStatus.NOT_FOUND ? PROGRAM_WORDS.stepGone : PROGRAM_WORDS.stepClosed }
    : refusalToast(refusal);

/**
 * The same in one text, for the place in a dialog
 */
export const refusalText = ({ status, message }: Refusal): string =>
  status === 0 ? `${LOST_CONNECTION.summary}. ${LOST_CONNECTION.detail}` : message;
