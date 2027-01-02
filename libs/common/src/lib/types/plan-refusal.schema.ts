import { z } from 'zod';
import { LIMIT_REACHED_REASON, NOT_AVAILABLE_REASON, PLAN_REQUIRED_REASON } from '../constants';

/**
 * What a page can say about the plan of a community before a person presses something (#1910). WARNING: aligned with KnowiiPlanGate.php
 */
export const PLAN_GATES = ['programs', 'steps', 'spaces', 'members', 'team', 'rooms', 'cohorts', 'private', 'invitation'] as const;
export type PlanGate = (typeof PLAN_GATES)[number];

/**
 * What the plan does not give, in the words of the server for this person
 */
export const planNoticeSchema = z.object({
  message: z.string(),
  // The page "Plan", for the owner and the admins only
  plan_url: z.string().optional(),
  // For the team only: it has more people than places, so a role that somebody takes away cannot come back
  is_over: z.literal(true).optional(),
});
export type PlanNotice = z.infer<typeof planNoticeSchema>;

/**
 * The prop `closed_gates` of a page: null when nothing is closed for this person. An instance without plans has no such prop.
 * WARNING: aligned with PlanGate::closed()
 */
export type ClosedGates = Partial<Record<PlanGate, PlanNotice>> | null;

/**
 * The metadata of a 403 about the plan of the community. WARNING: aligned with PlanRefusalException.php
 */
export const planRefusalSchema = z.object({
  reason: z.enum([PLAN_REQUIRED_REASON, NOT_AVAILABLE_REASON, LIMIT_REACHED_REASON]),
  plan_url: z.string().optional(),
});
