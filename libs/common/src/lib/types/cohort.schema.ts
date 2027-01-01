import { z } from 'zod';
import { baseEntitySchema } from './base-entity.schema';
import { authorSchema } from './post.schema';

/**
 * The state that is stored (#2062, ADR 0108). WARNING: aligned with KnowiiCohortState.php
 */
export const cohortStateSchema = z.enum(['draft', 'open', 'closed']);
export type CohortState = z.infer<typeof cohortStateSchema>;

/**
 * Who can enter: the people with a kept place, or also each person who can start the program. WARNING: aligned with KnowiiCohortEntry.php
 */
export const cohortEntrySchema = z.enum(['named', 'door']);
export type CohortEntry = z.infer<typeof cohortEntrySchema>;

/**
 * Where the cohort is today, in its own time zone. WARNING: aligned with KnowiiCohortPhase.php
 */
export const cohortPhaseSchema = z.enum(['coming', 'running', 'ended']);
export type CohortPhase = z.infer<typeof cohortPhaseSchema>;

/**
 * `metadata.reason` of a 409 about a cohort. WARNING: aligned with KnowiiCohortRefusal.php
 */
export const COHORT_REFUSALS = [
  'cohort_group',
  'cohort_ended',
  'cohort_draft',
  'cohort_no_host',
  'cohort_changed',
  'program_not_published',
  'program_has_cohorts',
] as const;
export type CohortRefusal = (typeof COHORT_REFUSALS)[number];

// A day of the cohort, without an hour: never a `Date`, which would be another day in another time zone
const daySchema = z.string().regex(/^\d{4}-\d{2}-\d{2}$/);

/**
 * A cohort: one run of a program with a group of people. WARNING: aligned with CohortResource.php
 */
export const cohortSchema = baseEntitySchema.extend({
  title: z.string(),
  slug: z.string(),
  starts_on: daySchema,
  ends_on: daySchema,
  // Null: the last day of the cohort
  entry_until: daySchema.nullable(),
  time_zone: z.string(),
  phase: cohortPhaseSchema,
  // Null: no limit
  places: z.number().int().nullable(),
  hosts: z.array(authorSchema),
  // For its hosts and the people who write the programs only
  state: cohortStateSchema.optional(),
  entry: cohortEntrySchema.optional(),
  opened_at: z.coerce.date().nullish(),
});
export type Cohort = z.infer<typeof cohortSchema>;

/**
 * The fields of a new cohort: the ones that are absent take their default. `hosts` are cuids of members
 */
export interface CohortInput {
  title: string;
  starts_on: string;
  ends_on: string;
  time_zone?: string;
  entry?: CohortEntry;
  entry_until?: string | null;
  places?: number | null;
  hosts?: string[];
}

/**
 * A change: the absent fields stay. `version_at` is the `updated_at` that the person read
 */
export type CohortChanges = Partial<Omit<CohortInput, 'hosts'>> & { version_at?: Date };
