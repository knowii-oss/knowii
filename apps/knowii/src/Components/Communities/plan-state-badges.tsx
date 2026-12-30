import type { PlanLimit } from '@knowii/common';
import { FaCircleExclamation } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';

/**
 * The state of a limit of the plan (#1602): the bar changes its color near the limit, and a color never says something alone. A
 * limit with room has no label, and at the limit a sentence says what happens now
 */
export const PLAN_LIMIT_BADGES = {
  nearly_full: { variant: 'warning', icon: <FaCircleExclamation />, children: 'Almost full' },
} satisfies Partial<Record<NonNullable<PlanLimit['state']>, BadgeProps>>;
