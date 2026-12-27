import type {
  Community,
  NextProgram,
  Program,
  ProgramCounts,
  ProgramProgress,
  ProgramStage,
  ProgramStep,
  UserProgram,
} from '@knowii/common';

export const PROGRAM_COMMUNITY = { cuid: 'c1', name: 'Tests', slug: 'tests', visibility: 'private', is_member: true } as Community;

/**
 * An open lesson, as the server gives it to a member
 */
export const programStepOf = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep => ({
  cuid,
  type: 'lesson',
  title: `Step ${cuid}`,
  minutes: 10,
  required: true,
  only_if: null,
  can_open: true,
  done: false,
  is_new: false,
  target: { type: 'page', cuid: `page-${cuid}`, slug: `page-${cuid}`, space: { cuid: 'course', slug: 'course' } },
  ...changes,
});

/**
 * A closed step: no target
 */
export const closedStepOf = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep => {
  const { target: _target, ...step } = programStepOf(cuid);
  return { ...step, title: null, minutes: null, can_open: false, ...changes };
};

const countingOf = (steps: ProgramStep[]) => steps.filter((step) => step.required && step.gone !== true && step.counts !== false);

const countsOf = (steps: ProgramStep[]): Pick<ProgramCounts, 'steps' | 'minutes'> => {
  const minutes = countingOf(steps).map((step) => step.minutes);
  return {
    steps: minutes.length,
    minutes: minutes.length === 0 || minutes.includes(null) ? null : minutes.reduce<number>((sum, time) => sum + (time ?? 0), 0),
  };
};

/**
 * A stage, as the server gives it. Its numbers are those of the steps
 */
export const programStageOf = (cuid: string, steps: ProgramStep[], changes: Partial<ProgramStage> = {}): ProgramStage => ({
  cuid,
  title: null,
  text: null,
  result: 'Ten notes',
  counts: { ...countsOf(steps), done: countingOf(steps).filter((step) => step.done).length },
  has_result: false,
  steps,
  ...changes,
});

/**
 * A program with one stage, as the server gives it to a member. Its numbers are those of the steps
 */
export const programOf = (steps: ProgramStep[], changes: Partial<Program> = {}, text: string | null = null): Program => {
  return {
    cuid: 'p1',
    title: 'Notes that work',
    slug: 'notes-that-work',
    emoji: '🌱',
    outcome: 'a small set of notes that you use each day',
    description: null,
    published_at: new Date('2026-12-20T10:00:00Z'),
    start_here_for: null,
    created_at: new Date('2026-12-20T10:00:00Z'),
    updated_at: new Date('2026-12-20T10:00:00Z'),
    counts: {
      stages: 1,
      ...countsOf(steps),
      closed: countingOf(steps).filter((step) => !step.can_open).length,
    },
    stages: [programStageOf('s1', steps, { text })],
    ...changes,
  };
};

/**
 * A program with several stages
 */
export const stagedOf = (stages: ProgramStage[], changes: Partial<Program> = {}): Program => {
  const program = programOf(stages.flatMap((stage) => stage.steps));
  return { ...program, counts: { ...program.counts, stages: stages.length }, stages, ...changes };
};

/**
 * The same program for a person who started it, or who can. Its numbers are those of the marks, as the server counts them
 */
export const followedOf = (program: Program, progress: Partial<ProgramProgress> = {}): Program => {
  const steps = (program.stages ?? []).flatMap((stage) => stage.steps);
  const counting = steps.filter((step) => step.required && step.counts !== false);
  return {
    ...program,
    can_start: true,
    progress: {
      started_at: new Date('2026-12-21T10:00:00Z'),
      completed_at: null,
      done: counting.filter((step) => step.done).length,
      next_step: counting.find((step) => step.can_open && !step.done)?.cuid ?? null,
      new_steps: 0,
      ...progress,
    },
  };
};

/**
 * The same program for a person who tries it (#1881): its door does not let them in, and they have marks without a start
 */
export const triedOf = (program: Program, changes: Partial<Program> = {}): Program => {
  const { progress } = followedOf(program);
  return { ...program, can_start: false, way_in: { type: 'team' }, progress: progress && { ...progress, started_at: null }, ...changes };
};

export type HereProgram = Extract<UserProgram, { is_here: true }>;

/**
 * A program that the person started, as the cards of the home, the dashboard and "Your programs" get it (#1868)
 */
export const userProgramOf = (changes: Partial<HereProgram> = {}): HereProgram => ({
  is_here: true,
  cuid: 'p1',
  title: 'Notes that work',
  slug: 'notes-that-work',
  emoji: '🌱',
  community: { cuid: 'c1', name: 'Tests', slug: 'tests' },
  steps: 7,
  done: 3,
  next: programStepOf('a', { title: 'Link two notes', minutes: 9 }),
  archived: false,
  started_at: new Date('2026-12-21T10:00:00Z'),
  completed_at: null,
  new_steps: 0,
  ...changes,
});

/**
 * A program after another one, as a member gets it (#1868)
 */
export const nextProgramOf = (cuid: string, changes: Partial<NextProgram> = {}): NextProgram => ({
  cuid,
  title: `Program ${cuid}`,
  slug: `program-${cuid}`,
  emoji: '',
  for_whom: `For ${cuid}`,
  can_start: true,
  progress: { started_at: null, completed_at: null },
  ...changes,
});
