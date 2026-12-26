import { z } from 'zod';
import {
  MAX_LENGTH_PROGRAM_DESCRIPTION,
  MAX_LENGTH_PROGRAM_OUTCOME,
  MAX_LENGTH_PROGRAM_TITLE,
  MIN_LENGTH_PROGRAM_TITLE,
} from '../constants';
import { characterCount } from './space-lock-screen.schema';
import { baseEntitySchema } from './base-entity.schema';
import { lockedSpaceSchema } from './space.schema';

/**
 * The state of a program (#1861, ADR 0085): a draft is for the people who write the programs only. WARNING: aligned with
 * KnowiiProgramState.php
 */
export const programStateSchema = z.enum(['draft', 'published', 'archived']);
export type ProgramState = z.infer<typeof programStateSchema>;

/**
 * What a step of a program points at. WARNING: aligned with KnowiiProgramStepType.php
 */
export const programStepTypeSchema = z.enum(['lesson', 'page', 'link']);
export type ProgramStepType = z.infer<typeof programStepTypeSchema>;

/**
 * Where an open step goes: a page or a lesson with what its address needs, or a web address (use `safeHttpUrl()` before a
 * link)
 */
export const programStepTargetSchema = z.discriminatedUnion('type', [
  z.object({
    type: z.literal('page'),
    cuid: z.string(),
    slug: z.string(),
    space: z.object({ cuid: z.string(), slug: z.string() }),
  }),
  z.object({ type: z.literal('link'), url: z.string() }),
]);
export type ProgramStepTarget = z.infer<typeof programStepTargetSchema>;

/**
 * A step of a program, as this reader gets it. A closed step (`can_open` is false) has no `target`, and no title when the
 * program gives none. WARNING: aligned with ProgramStepResource.php
 */
export const programStepSchema = z.object({
  cuid: z.string(),
  type: programStepTypeSchema,
  title: z.string().nullable(),
  minutes: z.number().int().nullable(),
  required: z.boolean(),
  only_if: z.string().nullable(),
  can_open: z.boolean(),
  target: programStepTargetSchema.optional(),
  // A closed step in a space that its managers show locked
  locked_space: lockedSpaceSchema.optional(),
  // For the people who write the programs only: the title as they wrote it, the one of the page (null for a link and for a
  // step that this person cannot open), and whether the target was deleted
  own_title: z.string().nullable().optional(),
  target_title: z.string().nullable().optional(),
  gone: z.boolean().optional(),
});
export type ProgramStep = z.infer<typeof programStepSchema>;

/**
 * A stage of a program. WARNING: aligned with ProgramStageResource.php
 */
export const programStageSchema = z.object({
  cuid: z.string(),
  // Null while the program has one stage
  title: z.string().nullable(),
  text: z.string().nullable(),
  result: z.string().nullable(),
  steps: z.array(programStepSchema),
});
export type ProgramStage = z.infer<typeof programStageSchema>;

/**
 * The numbers of a program, of its required steps only. WARNING: aligned with ProgramCounts.php
 */
export const programCountsSchema = z.object({
  stages: z.number().int(),
  steps: z.number().int(),
  // Null when a required step gives no time
  minutes: z.number().int().nullable(),
  // The steps that this reader cannot open: with the stages only
  closed: z.number().int().optional(),
});
export type ProgramCounts = z.infer<typeof programCountsSchema>;

/**
 * A program. WARNING: aligned with ProgramResource.php
 */
export const programSchema = baseEntitySchema.extend({
  title: z.string(),
  slug: z.string(),
  emoji: z.string(),
  // Null in a draft only
  outcome: z.string().nullable(),
  description: z.string().nullable(),
  published_at: z.coerce.date().nullable(),
  counts: programCountsSchema,
  // Not in a list
  stages: z.array(programStageSchema).optional(),
  // For the people who write the programs only
  state: programStateSchema.optional(),
  version: z.number().int().optional(),
});
export type Program = z.infer<typeof programSchema>;

/**
 * The words of a program, as a form holds them: an empty text is no text. WARNING: aligned with ProgramInputRules.php
 */
export const programWordsSchema = z.object({
  title: z
    .string()
    .refine((title) => characterCount(title.trim()) >= MIN_LENGTH_PROGRAM_TITLE, 'Write a title.')
    .refine((title) => characterCount(title) <= MAX_LENGTH_PROGRAM_TITLE, 'This title is too long.'),
  emoji: z.string(),
  outcome: z.string().refine((outcome) => characterCount(outcome) <= MAX_LENGTH_PROGRAM_OUTCOME, 'This text is too long.'),
  description: z.string().refine((text) => characterCount(text) <= MAX_LENGTH_PROGRAM_DESCRIPTION, 'This text is too long.'),
});
export type ProgramWords = z.infer<typeof programWordsSchema>;

/**
 * The fields of a new program: the title is enough
 */
export interface ProgramInput {
  title: string;
  emoji?: string | null;
  outcome?: string | null;
  description?: string | null;
  // The path, saved with the words: both or nothing (#1863)
  stages?: ProgramStageInput[];
}

/**
 * A change of the fields: a missing field stays, null clears it. With the version that the client read, a program that
 * another person changed meanwhile is refused (409)
 */
export type ProgramChanges = Partial<ProgramInput> & { expected_version?: number };

/**
 * A step in the body of a path. With its `cuid`, the step keeps its row: a missing field stays, null clears it, and
 * without a `target` it keeps its own. Another page is a new step, with the words of the body only
 */
export interface ProgramStepInput {
  cuid?: string;
  target?: { type: 'page'; cuid: string } | { type: 'link'; url: string };
  title?: string | null;
  minutes?: number | null;
  required?: boolean;
  only_if?: string | null;
}

/**
 * A stage in the body of a path. With its `cuid`, a missing field stays
 */
export interface ProgramStageInput {
  cuid?: string;
  title?: string | null;
  text?: string | null;
  result?: string | null;
  steps: ProgramStepInput[];
}

/**
 * The whole path, in its order: a stage or a step that is not in it goes
 */
export interface ProgramPathInput {
  expected_version?: number;
  stages: ProgramStageInput[];
}

/**
 * A page or a lesson that the person can add to a program (#1863). `minutes` comes from the text: null when the text does
 * not say it. WARNING: aligned with ProgramTargetResource.php
 */
export const programTargetSchema = z.object({
  type: z.enum(['lesson', 'page']),
  cuid: z.string(),
  slug: z.string(),
  title: z.string(),
  minutes: z.number().int().nullable(),
  space: z.object({ cuid: z.string(), slug: z.string(), name: z.string() }),
});
export type ProgramTarget = z.infer<typeof programTargetSchema>;

/**
 * A course whose lessons the person can add. The lessons before the first heading are in a section without a title.
 * WARNING: aligned with ProgramTargetCourseResource.php
 */
export const programTargetCourseSchema = z.object({
  cuid: z.string(),
  name: z.string(),
  emoji: z.string(),
  lessons_count: z.number().int(),
  // Not in a search
  sections: z.array(z.object({ title: z.string().nullable(), lessons: z.array(programTargetSchema) })).optional(),
});
export type ProgramTargetCourse = z.infer<typeof programTargetCourseSchema>;

/**
 * What a search of the picker finds
 */
export const programTargetsSchema = z.object({ courses: z.array(programTargetCourseSchema), pages: z.array(programTargetSchema) });
export type ProgramTargets = z.infer<typeof programTargetsSchema>;
