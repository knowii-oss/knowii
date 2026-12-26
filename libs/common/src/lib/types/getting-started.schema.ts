import { z } from 'zod';
import { spaceTypeSchema } from './space.schema';

export const GETTING_STARTED_STATES = ['open', 'hidden', 'done'] as const;
export type GettingStartedState = (typeof GETTING_STARTED_STATES)[number];

/**
 * A step of the "Getting started" card. The step `landing_space` has its space; `can_contribute`: the member may write there.
 * The step `first_post` has the space that takes a post of the member, when there is one. The step `program`
 * (#1864) says how many programs are marked "Start here", and names the program when there is one and the member did not start
 * another one instead
 */
export const gettingStartedStepSchema = z.object({
  key: z.enum(['profile', 'landing_space', 'program', 'first_post']),
  done: z.boolean(),
  space: z.object({ cuid: z.string(), name: z.string(), slug: z.string(), type: spaceTypeSchema, can_contribute: z.boolean() }).optional(),
  programs: z.number().int().optional(),
  program: z.object({ cuid: z.string(), title: z.string(), slug: z.string() }).optional(),
});
export type GettingStartedStep = z.infer<typeof gettingStartedStepSchema>;

/**
 * The "Getting started" card of the current member in a community (#1398, ADR 0083). The steps and the counts tell the data
 * of now; `state` alone tells that the card is finished. `community` is there when the card shows outside its community.
 * In the list of the account, only the first card has its steps. WARNING: aligned with GettingStartedResource.php
 */
export const gettingStartedSchema = z.object({
  state: z.enum(GETTING_STARTED_STATES),
  community: z.object({ cuid: z.string(), name: z.string(), slug: z.string() }).optional(),
  steps: z.array(gettingStartedStepSchema).optional(),
  done_count: z.number().optional(),
  total: z.number().optional(),
  all_done: z.boolean().optional(),
});
export type GettingStarted = z.infer<typeof gettingStartedSchema>;
