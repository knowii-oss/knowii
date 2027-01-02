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
  'cohort_closed',
  'cohort_entry_over',
  'cohort_full',
  'cohort_named',
  'taken_out',
  'program_door',
  'is_host',
  'notice_changed',
  'cohort_spaces',
  'not_in_cohort',
] as const;
export type CohortRefusal = (typeof COHORT_REFUSALS)[number];

// A day of the cohort, without an hour: never a `Date`, which would be another day in another time zone
const daySchema = z.string().regex(/^\d{4}-\d{2}-\d{2}$/);

/**
 * "Who sees what you do" (#2063): the text before a yes. `key` goes back with the yes, and is null when the person said yes to this text already.
 * WARNING: aligned with CohortNotice.php
 */
export const cohortNoticeSchema = z.object({
  version: z.number().int(),
  key: z.string().nullable(),
  title: z.string(),
  // Each line starts with its subject
  lines: z.array(z.object({ subject: z.string(), text: z.string() })),
});
export type CohortNotice = z.infer<typeof cohortNoticeSchema>;

/**
 * The current user and the cohort (#2063): in it, a host of it, a place is kept for them, or none of these. WARNING: aligned with CohortSeat.php
 */
export const cohortSeatSchema = z.object({
  state: z.enum(['none', 'kept', 'in', 'host']),
  // The name of the person who keeps the place. It can be null: `state` says that a place is kept
  kept_by: z.string().nullable(),
  entered_at: z.coerce.date().nullable(),
  notice_at: z.coerce.date().nullable(),
  notice_version: z.number().int().nullable(),
  can_enter: z.boolean(),
  // Why they cannot enter now, in the words for them
  refusal: z.object({ reason: z.enum(COHORT_REFUSALS), message: z.string() }).nullable(),
});
export type CohortSeat = z.infer<typeof cohortSeatSchema>;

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
  places_left: z.number().int().nullable(),
  // How many weeks in all, also before the first day
  weeks: z.number().int(),
  // The week of today. Null before the first day and after the last one
  week: z.object({ number: z.number().int(), of: z.number().int(), starts_on: daySchema, ends_on: daySchema }).nullable(),
  hosts: z.array(authorSchema),
  mine: cohortSeatSchema,
  // For a person who can enter, and for a person who is in it
  notice: cohortNoticeSchema.nullable(),
  // For its people and for who runs it
  people_count: z.number().int().optional(),
  // For its hosts and the people who write the programs only
  state: cohortStateSchema.optional(),
  entry: cohortEntrySchema.optional(),
  opened_at: z.coerce.date().nullish(),
  kept_count: z.number().int().optional(),
});
export type Cohort = z.infer<typeof cohortSchema>;

/**
 * A cohort of the current user with its program and its community, for the cards (#2063). WARNING: aligned with UserCohortResource.php
 */
export const userCohortSchema = cohortSchema.extend({
  program: z.object({ cuid: z.string(), title: z.string(), slug: z.string(), emoji: z.string() }),
  community: z.object({ cuid: z.string(), name: z.string(), slug: z.string() }),
});
export type UserCohort = z.infer<typeof userCohortSchema>;

/**
 * Why a person is not in a cohort any more. WARNING: aligned with KnowiiCohortEnd.php
 */
export const cohortEndSchema = z.enum(['left', 'taken_out']);
export type CohortEnd = z.infer<typeof cohortEndSchema>;

/**
 * A person who is in a cohort, by name only, or who was in it, with the end. WARNING: aligned with CohortMemberResource.php
 */
export const cohortPersonSchema = z.object({
  person: authorSchema,
  ended_at: z.coerce.date().optional(),
  end_reason: cohortEndSchema.optional(),
});
export type CohortPerson = z.infer<typeof cohortPersonSchema>;

/**
 * A kept place, for who runs the cohort. `declined_at`: "No, thank you". WARNING: aligned with CohortPlaceResource.php
 */
export const cohortPlaceSchema = z.object({
  person: authorSchema,
  given_at: z.coerce.date(),
  declined_at: z.coerce.date().nullable(),
});
export type CohortPlace = z.infer<typeof cohortPlaceSchema>;

const checkedStepSchema = z.object({
  cuid: z.string(),
  // As the page of the program numbers it. Null for an optional step
  number: z.number().int().nullable(),
  title: z.string().nullable(),
});
const checkedSpaceSchema = z.object({ cuid: z.string(), slug: z.string(), name: z.string() });

/**
 * The steps that a cohort does not open, and who can open them (#2064). WARNING: aligned with CohortCheckResource.php
 */
export const cohortCheckSchema = z.object({
  // The steps that count
  steps_count: z.number().int(),
  // By space, in the order of the path: "Open <space> for this cohort"
  closed: z.array(z.object({ space: checkedSpaceSchema, steps: z.array(checkedStepSchema) })),
  // Steps to an event that is a draft: no space opens them
  drafts: z.array(checkedStepSchema),
  // Steps that the reader cannot open: nothing else here is about them
  unknown: z.array(z.object({ cuid: z.string(), number: z.number().int() })),
  // Open for this cohort already, among the spaces that the reader can open
  opened_spaces: z.array(checkedSpaceSchema),
  can_open_spaces: z.boolean(),
  // Who can: the owner, then the admins
  openers: z.array(authorSchema),
  // False: the cohort opens a space that the reader cannot open, so they let nobody in (`cohort_spaces`)
  can_let_people_in: z.boolean(),
});
export type CohortCheck = z.infer<typeof cohortCheckSchema>;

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
