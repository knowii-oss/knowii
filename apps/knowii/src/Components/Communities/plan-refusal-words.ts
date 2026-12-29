import type { ApiResult, PlanNotice } from '@knowii/common';

/**
 * The words of the notice about the plan of a community (#1910). What the plan does not give, the server says: this is only the way out
 */
export const PLAN_REFUSAL_WORDS = {
  seePlans: 'See the plans',
  inNewTab: '(in a new tab)',
};

/**
 * What a refused call says about the plan of the community. Null: the refusal is about something else
 */
export function planNoticeOf(refusal: Extract<ApiResult<never>, { ok: false }>): PlanNotice | null {
  const { isOfPlan, message, planUrl } = refusal;
  return isOfPlan ? { message, ...(planUrl === undefined ? {} : { plan_url: planUrl }) } : null;
}
