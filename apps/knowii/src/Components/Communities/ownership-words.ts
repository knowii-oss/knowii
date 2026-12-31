import type { ReactNode } from 'react';
import type { EndedOwnershipOffer } from '@knowii/common';
import { sentence } from '@/Components/ui';

/**
 * What the owner of before becomes after a yes (#1910, ADR 0035). The team can get full, or get a place, before the answer: with plans, the
 * owner of a community who asks a plain member reads both.
 */
export const roleAfterTheYes = (canBecomeMember: boolean): string =>
  canBecomeMember ? 'an admin, or a member when the team has no free place at that moment' : 'an admin';

/**
 * The section "Transfer the ownership" of the settings, for a link to it
 */
export const OWNER_SECTION_ID = 'owner';

/**
 * A question that was answered, was taken back or ended
 */
export const QUESTION_OVER = 'This question is over.';

/**
 * How the last question of the owner ended
 */
export const endedQuestion = ({ member, said_no: saidNo }: EndedOwnershipOffer): ReactNode => {
  if (member === null) {
    return saidNo ? 'The member said no to your last question.' : 'Your last question ended without an answer.';
  }
  return saidNo ? sentence`${member} said no to your question.` : sentence`Your question to ${member} ended without an answer.`;
};
