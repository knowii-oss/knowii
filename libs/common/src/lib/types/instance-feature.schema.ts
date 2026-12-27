import { z } from 'zod';

/**
 * The features that an instance can switch off (#1908, ADR 0087). WARNING: aligned with KnowiiFeature.php
 */
export const INSTANCE_FEATURES = [
  'programs',
  'cohorts',
  'payments',
  'plans',
  'community_list',
  'rooms',
  'recordings',
  'custom_domain',
  'branding',
] as const;
export type InstanceFeature = (typeof INSTANCE_FEATURES)[number];

/**
 * The answer of `GET /features`: the names that exist on this instance. A name that this client does not know is left out, so a
 * newer instance still answers
 */
export const instanceFeaturesSchema = z.object({
  features: z.array(z.string()).transform((names) => INSTANCE_FEATURES.filter((name) => names.includes(name))),
});
export type InstanceFeatures = z.infer<typeof instanceFeaturesSchema>;
