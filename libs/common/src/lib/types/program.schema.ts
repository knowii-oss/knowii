import { z } from 'zod';
import {
  MAX_LENGTH_PROGRAM_DESCRIPTION,
  MAX_LENGTH_PROGRAM_OUTCOME,
  MAX_LENGTH_PROGRAM_START_HERE_FOR,
  MAX_LENGTH_PROGRAM_TITLE,
  MIN_LENGTH_PROGRAM_TITLE,
} from '../constants';
import { characterCount } from './space-lock-screen.schema';
import { baseEntitySchema } from './base-entity.schema';
import { eventReplayStateSchema, eventStateSchema } from './event.schema';
import { resourceTypeSchema } from './resource.schema';
import { lockedSpaceSchema, spaceTypeSchema } from './space.schema';

/**
 * The state of a program (#1861, ADR 0085): a draft is for the people who write the programs only. WARNING: aligned with
 * KnowiiProgramState.php
 */
export const programStateSchema = z.enum(['draft', 'published', 'archived']);
export type ProgramState = z.infer<typeof programStateSchema>;

/**
 * What a step of a program points at. WARNING: aligned with KnowiiProgramStepType.php
 */
export const programStepTypeSchema = z.enum(['lesson', 'page', 'link', 'course', 'event', 'resource', 'space']);
export type ProgramStepType = z.infer<typeof programStepTypeSchema>;

/**
 * When an event is, and whether it can still be watched (#1865)
 */
const programEventSchema = z.object({
  starts_at: z.coerce.date(),
  ends_at: z.coerce.date(),
  state: eventStateSchema,
  has_replay: z.boolean(),
  // Without a replay: whether one can still come (#1936)
  replay: eventReplayStateSchema,
});

const targetSpaceSchema = z.object({ cuid: z.string(), slug: z.string() });

/**
 * Where an open step goes: a page, a lesson, an event, a resource, a course or a space with what its address needs, or a web
 * address (use `safeHttpUrl()` before a link)
 */
export const programStepTargetSchema = z.discriminatedUnion('type', [
  // A free lesson of a space that is hidden for the reader has the slug of the space only (#1881, ADR 0086)
  z.object({ type: z.literal('page'), cuid: z.string(), slug: z.string(), space: targetSpaceSchema.partial({ cuid: true }) }),
  z.object({ type: z.literal('link'), url: z.string() }),
  // A whole course (#1865): `lesson` is the one that the person goes on with. Null: the course has no lesson
  z.object({
    type: z.literal('course'),
    cuid: z.string(),
    slug: z.string(),
    lesson: z.object({ slug: z.string(), title: z.string() }).nullable(),
  }),
  z.object({ type: z.literal('event'), cuid: z.string(), slug: z.string(), space: targetSpaceSchema }),
  z.object({ type: z.literal('resource'), cuid: z.string(), slug: z.string(), space: targetSpaceSchema }),
  z.object({ type: z.literal('space'), cuid: z.string(), slug: z.string(), space_type: spaceTypeSchema }),
]);
export type ProgramStepTarget = z.infer<typeof programStepTargetSchema>;

/**
 * What a member who is in no access group gets of the target of a step (#1881, free-preview.md, 10), for the people who write the
 * programs. `free`: only the mark opens it. `locked`: closed, and its space shows itself locked. WARNING: aligned with
 * ProgramPageAccess.php
 */
export const programPageAccessSchema = z.object({
  access: z.enum(['members', 'free', 'locked', 'hidden']),
  // A lesson or a page only
  can_set_free_preview: z.boolean().optional(),
  space_name: z.string().optional(),
});
export type ProgramPageAccess = z.infer<typeof programPageAccessSchema>;

/**
 * One entry of `PATCH /free-previews` (#1881)
 */
export interface FreePreviewChange {
  cuid: string;
  free_preview: boolean;
}

/**
 * A step of a program, as this reader gets it. A closed step (`can_open` is false) has no `target`, and no title when the
 * program gives none. For an API token that cannot read things of its kind, the fields of the target are null: a session never
 * gets that. WARNING: aligned with ProgramStepResource.php
 */
export const programStepSchema = z.object({
  cuid: z.string(),
  type: programStepTypeSchema,
  title: z.string().nullable(),
  minutes: z.number().int().nullable(),
  required: z.boolean(),
  only_if: z.string().nullable(),
  can_open: z.boolean(),
  // An open lesson or page: whether only its free preview opens it for this reader (#1881)
  free_preview: z.boolean().optional(),
  target: programStepTargetSchema.nullish(),
  // A closed step in a space that its managers show locked
  locked_space: lockedSpaceSchema.optional(),
  // For the people who write the programs only: the title as they wrote it, the one of the page (null for a link and for a
  // step that this person cannot open), and whether the target was deleted
  own_title: z.string().nullable().optional(),
  target_title: z.string().nullable().optional(),
  gone: z.boolean().optional(),
  // No key on a step that this person cannot open
  page_access: programPageAccessSchema.optional(),
  // What the reader of the answer did, and whether the step came after their start (#1864)
  done: z.boolean(),
  is_new: z.boolean(),
  // False: an open step that nobody can do now, as a cancelled event. It has no number and the totals leave it out (#1865)
  counts: z.boolean().optional(),
  // When the event is, for an open step (#1865)
  event: programEventSchema.nullish(),
  // The lessons of an open course, and the ones that came after the person did all the others (#1865)
  course: z.object({ lessons: z.number().int(), done: z.number().int(), new_lessons: z.number().int() }).nullish(),
  // The person did lessons in a course that is closed for them now
  did_lessons: z.literal(true).optional(),
  // What an open resource is
  resource_type: resourceTypeSchema.nullish(),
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
  // What the person has at its end
  result: z.string().nullable(),
  // Its required steps, as `counts` of the program, and the ones that this person did
  counts: z.object({ steps: z.number().int(), minutes: z.number().int().nullable(), done: z.number().int() }),
  // This person said that they have the result: nobody else gets it (#1865)
  has_result: z.boolean(),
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
 * What the reader of the answer did in the program (#1864): always their own progress. WARNING: aligned with
 * ProgramProgress.php
 */
export const programProgressSchema = z.object({
  // Null: the person did not start the program
  started_at: z.coerce.date().nullable(),
  completed_at: z.coerce.date().nullable(),
  // The next three are not in a list. The required steps that are done, also before the start
  done: z.number().int().optional(),
  // The cuid of the step that "Continue" opens. Null: nothing is left that the person can open
  next_step: z.string().nullable().optional(),
  // The steps to do that came after the day of completion
  new_steps: z.number().int().optional(),
});
export type ProgramProgress = z.infer<typeof programProgressSchema>;

/**
 * Who can start a program (#1867): every member, or the people of its access groups. WARNING: aligned with KnowiiProgramDoor.php
 */
export const programDoorSchema = z.enum(['members', 'groups']);
export type ProgramDoor = z.infer<typeof programDoorSchema>;

const programDoorGroupSchema = z.object({ cuid: z.string(), name: z.string() });
export type ProgramDoorGroup = z.infer<typeof programDoorGroupSchema>;

/**
 * How a person gets access whom the door of a program does not let in (#1867): the link of the managers, a space that shows
 * itself locked, or the team. WARNING: aligned with ProgramWayIn.php
 */
export const programWayInSchema = z.discriminatedUnion('type', [
  z.object({ type: z.literal('link'), name: z.string(), url: z.string() }),
  z.object({ type: z.literal('locked_space'), space: lockedSpaceSchema }),
  z.object({ type: z.literal('team') }),
]);
export type ProgramWayIn = z.infer<typeof programWayInSchema>;

/**
 * A program that comes after another one (#1868): the words of the managers that say for whom, and what the reader did in it.
 * WARNING: aligned with NextProgramResource.php
 */
export const nextProgramSchema = z.object({
  cuid: z.string(),
  title: z.string(),
  slug: z.string(),
  emoji: z.string(),
  for_whom: z.string(),
  can_start: z.boolean(),
  progress: z.object({ started_at: z.coerce.date().nullable(), completed_at: z.coerce.date().nullable() }),
  // For the people who write the programs only. The members get the published ones only
  state: programStateSchema.optional(),
});
export type NextProgram = z.infer<typeof nextProgramSchema>;

/**
 * The programs that a person can start and did not start, after one for which the team chose nothing: their number, and the only one
 * by its name. WARNING: aligned with NextPrograms::othersInWords
 */
export const otherProgramsSchema = z.object({
  count: z.number().int(),
  program: z.object({ title: z.string(), slug: z.string() }).nullable(),
});
export type OtherPrograms = z.infer<typeof otherProgramsSchema>;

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
  // For whom, in the words of the managers. Not null: the program is in the list "Start here"
  start_here_for: z.string().nullable(),
  counts: programCountsSchema,
  // Not in a list
  stages: z.array(programStageSchema).optional(),
  // Whether this person can start it now
  can_start: z.boolean().optional(),
  // For a person whom the door does not let in and who did not start. Null for everybody else. In a list, the link only
  way_in: programWayInSchema.nullish(),
  progress: programProgressSchema.optional(),
  // Nobody new can start it, and the people who started it go on (#1868)
  archived: z.boolean().optional(),
  // What comes next, in the order of the managers. Not in a list
  next_programs: z.array(nextProgramSchema).optional(),
  // At the end only, when nothing of `next_programs` is left to start
  other_programs: otherProgramsSchema.optional(),
  // The next four are for the people who write the programs only, as the state is
  door: programDoorSchema.optional(),
  // Null for a token that does not read the access groups
  access_groups: z.array(programDoorGroupSchema).nullish(),
  // The link for the people outside the groups: both or none
  way_in_name: z.string().nullish(),
  way_in_url: z.string().nullish(),
  state: programStateSchema.optional(),
  version: z.number().int().optional(),
});
export type Program = z.infer<typeof programSchema>;

/**
 * A line of the check of a program (#1867): what its managers should know before people start. `step` is the cuid of the step that
 * the line leads to. `asks`: the editor asks before the publication. WARNING: aligned with ProgramCheckLineResource.php and
 * KnowiiProgramCheckCode.php
 */
export const programCheckLineSchema = z.object({
  code: z.enum([
    'no_group',
    'nobody_completes',
    'closed',
    'unknown',
    'draft_event',
    'cancelled_event',
    'past_event',
    'empty_course',
    'no_minutes',
    'long_start',
    'nothing_to_try',
    'closed_start',
    'quiz_not_free',
  ]),
  text: z.string(),
  step: z.string().nullable(),
  asks: z.boolean(),
});
export type ProgramCheckLine = z.infer<typeof programCheckLineSchema>;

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
  start_here_for: z.string().refine((text) => characterCount(text) <= MAX_LENGTH_PROGRAM_START_HERE_FOR, 'This text is too long.'),
});
export type ProgramWords = z.infer<typeof programWordsSchema>;

const communityOfProgramSchema = z.object({ cuid: z.string(), name: z.string(), slug: z.string() });

/**
 * A program that the person started (#1864, #1868), on the community home, on the dashboard and in "Your programs". One that the
 * managers took back to draft says nothing of its content. WARNING: aligned with UserProgramResource.php
 */
export const userProgramSchema = z.discriminatedUnion('is_here', [
  z.object({
    is_here: z.literal(true),
    cuid: z.string(),
    title: z.string(),
    slug: z.string(),
    emoji: z.string(),
    community: communityOfProgramSchema,
    steps: z.number().int(),
    done: z.number().int(),
    // An event to come when nothing else is left to do now. Null: nothing is left that the person can do
    next: programStepSchema.nullable(),
    archived: z.boolean(),
    started_at: z.coerce.date(),
    completed_at: z.coerce.date().nullable(),
    new_steps: z.number().int(),
  }),
  z.object({ is_here: z.literal(false), cuid: z.string(), community: communityOfProgramSchema, started_at: z.coerce.date() }),
]);
export type UserProgram = z.infer<typeof userProgramSchema>;

/**
 * A course that a person who writes the programs can make a program from, and how many there are. WARNING: aligned with
 * ProgramTargets::courseForProgram
 */
export interface CourseForProgram {
  count: number;
  name: string;
  slug: string;
}

/**
 * On the community home, when no program runs (#1868): the program that the member completed last, and the first one after it
 * that they can start. Without one, the others that they can start
 */
export interface AfterProgram {
  completed: Pick<Program, 'cuid' | 'title'>;
  next: NextProgram | null;
  other_programs: OtherPrograms | null;
}

/**
 * The fields of a new program: the title is enough
 */
export interface ProgramInput {
  title: string;
  emoji?: string | null;
  outcome?: string | null;
  description?: string | null;
  // For whom. Not null: the program is in the list "Start here"
  start_here_for?: string | null;
  // Who can start it (#1867). With `members`, the groups and the link are cleared
  door?: ProgramDoor;
  // The cuids of all its groups
  access_groups?: string[];
  // The link for the others: both or none
  way_in_name?: string | null;
  way_in_url?: string | null;
  // What comes next: the whole list, in its order (#1868)
  next_programs?: { program: string; for_whom: string }[];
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
  target?: { type: 'page' | 'course' | 'event' | 'resource' | 'space'; cuid: string } | { type: 'link'; url: string };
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
 * A page, a lesson, an event, a resource or a whole space that the person can add to a program (#1863, #1865). `minutes` comes
 * from the text or from the hours of the event: null when nothing says it. WARNING: aligned with ProgramTargetResource.php
 */
export const programTargetSchema = z.object({
  type: z.enum(['lesson', 'page', 'event', 'resource', 'space']),
  cuid: z.string(),
  slug: z.string(),
  title: z.string(),
  minutes: z.number().int().nullable(),
  // For a space, the space itself
  space: z.object({ cuid: z.string(), slug: z.string(), name: z.string() }),
  event: programEventSchema.optional(),
  resource_type: resourceTypeSchema.optional(),
  space_type: spaceTypeSchema.optional(),
  page_access: programPageAccessSchema.optional(),
});
export type ProgramTarget = z.infer<typeof programTargetSchema>;

/**
 * A course that the person can add, whole or by its lessons. The lessons before the first heading are in a section without a title.
 * WARNING: aligned with ProgramTargetCourseResource.php
 */
export const programTargetCourseSchema = z.object({
  cuid: z.string(),
  slug: z.string(),
  name: z.string(),
  emoji: z.string(),
  lessons_count: z.number().int(),
  // The time of its lessons. Null when one says none
  minutes: z.number().int().nullable(),
  page_access: programPageAccessSchema.optional(),
  // Not in a search
  sections: z.array(z.object({ title: z.string().nullable(), lessons: z.array(programTargetSchema) })).optional(),
});
export type ProgramTargetCourse = z.infer<typeof programTargetCourseSchema>;

/**
 * What a search of the picker finds, by kind
 */
export const programTargetsSchema = z.object({
  courses: z.array(programTargetCourseSchema),
  pages: z.array(programTargetSchema),
  events: z.array(programTargetSchema),
  resources: z.array(programTargetSchema),
  spaces: z.array(programTargetSchema),
});
export type ProgramTargets = z.infer<typeof programTargetsSchema>;

/**
 * The slugs of an address of the community: a space, or one page, event or resource in it
 */
export type ProgramTargetAddress = { space: string } & (
  | { page?: string; event?: never; resource?: never }
  | { event: string; page?: never; resource?: never }
  | { resource: string; page?: never; event?: never }
);
