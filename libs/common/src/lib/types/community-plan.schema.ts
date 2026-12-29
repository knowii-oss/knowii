import { z } from 'zod';
import { STORAGE_STATES } from './community-storage.schema';

/**
 * The plan of a community (#1910, ADR 0090), for its owner and its admins
 */

// WARNING: aligned with KnowiiLimit.php
export const PLAN_LIMITS = ['members', 'team', 'spaces', 'storage'] as const;
export type PlanLimitName = (typeof PLAN_LIMITS)[number];

// WARNING: aligned with KnowiiFeature::canBeInAPlan()
export const PLAN_FEATURES = ['programs', 'cohorts', 'payments', 'rooms', 'recordings', 'custom_domain', 'branding'] as const;
export type PlanFeature = (typeof PLAN_FEATURES)[number];

/**
 * The key of an exemption: everything that the instance has. WARNING: aligned with PlansFile::EVERYTHING
 */
export const EVERYTHING_PLAN_KEY = 'all';

/**
 * The name is null for everything, and for a plan that the file of the instance does not have any more
 */
const planNameSchema = z.object({ key: z.string(), name: z.string().nullable() });
export type PlanName = z.infer<typeof planNameSchema>;

const planOfInstanceSchema = z.object({
  key: z.string(),
  name: z.string(),
  // Whether a community can be private or by invitation
  private: z.boolean(),
  features: z.array(z.enum(PLAN_FEATURES)),
  // Null: no limit. The storage is in bytes
  limits: z.object({
    members: z.number().int().nullable(),
    team: z.number().int().nullable(),
    spaces: z.number().int().nullable(),
    storage: z.number().int().nullable(),
  }),
  // In hundredths of the currency, without tax
  prices: z.object({ currency: z.string(), month: z.number().int(), year: z.number().int() }).nullable(),
});
export type PlanOfInstance = z.infer<typeof planOfInstanceSchema>;

const planActSchema = z.object({
  // `changed`: a new last day. `last_day`: the last day is over, so nobody did it and there is no reason
  kind: z.enum(['given', 'changed', 'ended', 'last_day']),
  plan: planNameSchema,
  on: z.string(),
  ends_on: z.string().nullable(),
  reason: z.string().nullable(),
});
export type PlanAct = z.infer<typeof planActSchema>;

const planLimitSchema = z.object({
  limit: z.enum(PLAN_LIMITS),
  used: z.number().int(),
  // What counts for the community. Null: no limit, and then no state
  most: z.number().int().nullable(),
  // The number of its plan: another one while the community keeps a larger plan of before
  of_the_plan: z.number().int().nullable(),
  state: z.enum(STORAGE_STATES).nullable(),
});
export type PlanLimit = z.infer<typeof planLimitSchema>;

/**
 * WARNING: aligned with CommunityPlanResource.php
 */
export const communityPlanSchema = z.object({
  // Null: the community has no plan yet, and can use everything until it gets one
  plan: planNameSchema.nullable(),
  source: z.enum(['first', 'given', 'exemption']).nullable(),
  reason: z.string().nullable(),
  // The last day, in UTC
  ends_on: z.string().nullable(),
  // A larger plan of before, with what the plan of now does not have
  kept_plan: planNameSchema
    .extend({ since: z.string().nullable(), private: z.boolean(), features: z.array(z.enum(PLAN_FEATURES)) })
    .nullable(),
  can_be_private: z.boolean(),
  // The ones that this instance has
  features: z.array(z.object({ feature: z.enum(PLAN_FEATURES), allowed: z.boolean() })),
  limits: z.array(planLimitSchema),
  // From small to large
  plans: z.array(planOfInstanceSchema),
  // What the administrators of the instance did, the newest one first
  acts: z.array(planActSchema),
});
export type CommunityPlan = z.infer<typeof communityPlanSchema>;
