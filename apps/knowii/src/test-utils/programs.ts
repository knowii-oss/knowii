import type { Community, Program, ProgramStep } from '@knowii/common';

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

/**
 * A program with one stage, as the server gives it to a member. Its numbers are those of the steps
 */
export const programOf = (steps: ProgramStep[], changes: Partial<Program> = {}, text: string | null = null): Program => {
  const counting = steps.filter((step) => step.required && step.gone !== true);
  const minutes = counting.map((step) => step.minutes);
  return {
    cuid: 'p1',
    title: 'Notes that work',
    slug: 'notes-that-work',
    emoji: '🌱',
    outcome: 'a small set of notes that you use each day',
    description: null,
    published_at: new Date('2026-12-20T10:00:00Z'),
    created_at: new Date('2026-12-20T10:00:00Z'),
    updated_at: new Date('2026-12-20T10:00:00Z'),
    counts: {
      stages: 1,
      steps: counting.length,
      minutes: minutes.length === 0 || minutes.includes(null) ? null : minutes.reduce<number>((sum, time) => sum + (time ?? 0), 0),
      closed: counting.filter((step) => !step.can_open).length,
    },
    stages: [{ cuid: 's1', title: null, text, result: 'Ten notes', steps }],
    ...changes,
  };
};
