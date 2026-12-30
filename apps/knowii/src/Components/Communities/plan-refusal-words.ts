import type { ApiResult, PlanNotice } from '@knowii/common';

/**
 * The words of the notice about the plan of a community (#1910). What the plan does not give, the server says: this is only the way out
 */
export const PLAN_REFUSAL_WORDS = {
  seePlans: 'See the plans',
  inNewTab: '(in a new tab)',
  // Before the words of the plan, when the person changed something else too
  notSaved: 'Your changes are not saved.',
  // In the question before a change that the plan does not take back
  noWayBack: 'You cannot change it back on your plan.',
};

// How the server starts the way to more places. It is the last sentence of a message
const FOR_MORE = ' For more, ';

/**
 * Several limits of one plan in one notice: a way that is the same for all of them stands once, at the end
 */
export function inOneNotice(notices: readonly PlanNotice[]): { messages: string[]; planUrl: string | undefined } {
  const wayOf = (message: string) => (message.includes(FOR_MORE) ? message.slice(message.indexOf(FOR_MORE)) : '');
  const messages = notices.map(({ message }, index) => {
    const way = wayOf(message);
    const isSaidLater = way !== '' && notices.slice(index + 1).some((later) => wayOf(later.message) === way);
    return isSaidLater ? message.slice(0, -way.length) : message;
  });
  return { messages, planUrl: notices.find((notice) => notice.plan_url !== undefined)?.plan_url };
}

/**
 * What a refused call says about the plan of the community. Null: the refusal is about something else
 */
export function planNoticeOf(refusal: Extract<ApiResult<never>, { ok: false }>): PlanNotice | null {
  const { isOfPlan, message, planUrl } = refusal;
  return isOfPlan ? { message, ...(planUrl === undefined ? {} : { plan_url: planUrl }) } : null;
}
