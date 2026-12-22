import { z } from 'zod';
import { spaceTypeSchema, spaceVisibilitySchema } from './space.schema';

/**
 * The setting "New members" of a community (#1398, ADR 0083): the access groups that every new member gets and the space
 * where they land (null: the community home). WARNING: aligned with OnboardingResource.php
 */
export const onboardingSchema = z.object({
  // The marked groups, by name. `fed_by_rule` is always false: a group that an entitlement rule feeds loses its mark
  access_groups: z.array(z.object({ cuid: z.string(), name: z.string(), fed_by_rule: z.boolean() })),
  landing_space: z
    .object({
      cuid: z.string(),
      name: z.string(),
      slug: z.string(),
      type: spaceTypeSchema,
      visibility: spaceVisibilitySchema,
    })
    .nullable(),
});
export type Onboarding = z.infer<typeof onboardingSchema>;

/**
 * What the API takes: the cuids of the groups and of the space. Both replace the stored values
 */
export interface OnboardingInput {
  access_groups: string[];
  landing_space: string | null;
  /**
   * The setting that the client read before the change: the API answers 409 when the stored one is no longer the same
   */
  expected?: { access_groups: string[]; landing_space: string | null };
}
