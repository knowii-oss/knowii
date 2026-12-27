import { describe, expect, it } from 'vitest';
import { nextProgramSchema, programSchema, programStepSchema, programTargetSchema, userProgramSchema } from './program.schema';

const step = {
  cuid: 's1',
  type: 'lesson',
  title: null,
  minutes: null,
  required: true,
  only_if: null,
  can_open: false,
  done: false,
  is_new: false,
} as const;
const space = { cuid: 'sp1', name: 'Course', slug: 'course', emoji: '', type: 'course', space_group_cuid: 'g1', locked: true } as const;

describe('a step of a program (#1861)', () => {
  it('reads what a member in no access group gets of it, on a step and on a target of the picker (#1881)', () => {
    const lesson = { access: 'locked', space_name: 'Course', can_set_free_preview: true };
    expect(programStepSchema.parse({ ...step, can_open: true, page_access: lesson }).page_access).toEqual(lesson);
    expect(programStepSchema.parse({ ...step, type: 'link', can_open: true, page_access: { access: 'members' } }).page_access).toEqual({
      access: 'members',
    });
    expect(programStepSchema.parse(step)).not.toHaveProperty('page_access');
    expect(programStepSchema.safeParse({ ...step, page_access: { access: 'open' } }).success).toBe(false);
    const target = {
      type: 'lesson',
      cuid: 'p1',
      slug: 'the-guide',
      title: 'The guide',
      minutes: null,
      space: { cuid: 'sp1', slug: 'guides', name: 'Course' },
    };
    expect(programTargetSchema.parse({ ...target, page_access: lesson }).page_access).toEqual(lesson);
  });

  it('reads an open step to a page or a lesson, and one to a web address', () => {
    const page = { type: 'page', cuid: 'p1', slug: 'the-guide', space: { cuid: 'sp1', slug: 'guides' } } as const;
    expect(programStepSchema.parse({ ...step, can_open: true, title: 'The guide', target: page }).target).toEqual(page);

    // A free lesson of a hidden space (#1881). The space of an event always has its cuid
    const free = { ...page, space: { slug: 'guides' } };
    expect(programStepSchema.parse({ ...step, can_open: true, target: free }).target).toEqual(free);
    expect(programStepSchema.safeParse({ ...step, type: 'event', can_open: true, target: { ...free, type: 'event' } }).success).toBe(false);

    const link = { type: 'link', url: 'https://example.com' } as const;
    expect(programStepSchema.parse({ ...step, type: 'link', can_open: true, title: 'The video', target: link }).target).toEqual(link);
  });

  it('reads a closed step without a title and without a target', () => {
    expect(programStepSchema.parse(step)).toEqual(step);
    expect(programStepSchema.parse({ ...step, locked_space: space }).locked_space).toEqual(space);
  });

  it('reads a step without the facts of its target, as a token gets it, and one lesson done in a closed course', () => {
    const facts = { can_open: true, target: null, event: null, course: null, resource_type: null };
    expect(programStepSchema.parse({ ...step, ...facts })).toEqual({ ...step, ...facts });
    expect(programStepSchema.parse({ ...step, type: 'course', did_lessons: true }).did_lessons).toBe(true);
  });

  it('reads the two fields of the people who write the programs, and refuses an unknown type', () => {
    expect(programStepSchema.parse({ ...step, own_title: null, gone: true })).toMatchObject({ own_title: null, gone: true });
    expect(programStepSchema.safeParse({ ...step, type: 'member' }).success).toBe(false);
  });
});

describe('a program (#1861)', () => {
  const program = {
    cuid: 'pr1',
    title: 'Notes that work',
    slug: 'notes-that-work',
    emoji: '',
    outcome: null,
    description: null,
    published_at: null,
    start_here_for: null,
    created_at: '2026-12-26T10:00:00.000000Z',
    updated_at: '2026-12-26T10:00:00.000000Z',
    counts: { stages: 1, steps: 4, minutes: null },
  };

  it('reads a program of a list, of a member and of a person who writes it', () => {
    expect(programSchema.parse(program)).not.toHaveProperty('stages');
    expect(programSchema.parse({ ...program, published_at: '2026-12-26T10:00:00.000000Z' }).published_at).toBeInstanceOf(Date);
    const stages = [
      {
        cuid: 'st1',
        title: null,
        text: null,
        result: null,
        counts: { steps: 1, minutes: null, done: 0 },
        has_result: false,
        steps: [step],
      },
    ];
    expect(programSchema.parse({ ...program, state: 'draft', version: 2, stages })).toMatchObject({ state: 'draft', version: 2, stages });
    expect(programSchema.parse({ ...program, stages, counts: { stages: 1, steps: 4, minutes: 45, closed: 1 } }).counts).toEqual({
      stages: 1,
      steps: 4,
      minutes: 45,
      closed: 1,
    });
    expect(programSchema.safeParse({ ...program, state: 'hidden' }).success).toBe(false);
  });

  it('reads the door for the people who write the programs, with a link and without one (#1867, #1915)', () => {
    const door = { door: 'groups', access_groups: [{ cuid: 'g1', name: 'Gold' }] };
    const link = { way_in_name: 'See Gold', way_in_url: 'https://example.com/gold' };
    expect(programSchema.parse({ ...program, ...door, ...link })).toMatchObject({ ...door, ...link });
    const none = { access_groups: null, way_in_name: null, way_in_url: null };
    expect(programSchema.parse({ ...program, door: 'members', ...none })).toMatchObject({ door: 'members', ...none });
    expect(programSchema.parse(program)).not.toHaveProperty('way_in_name');
  });

  it('reads the progress of the reader: the dates in a list, and what is done with the path (#1864)', () => {
    const at = '2026-12-26T10:00:00.000000Z';
    const progress = { started_at: at, completed_at: null };
    expect(programSchema.parse({ ...program, start_here_for: 'You are new', progress })).toMatchObject({
      start_here_for: 'You are new',
      progress: { started_at: new Date(at), completed_at: null },
    });
    expect(
      programSchema.parse({ ...program, can_start: true, progress: { ...progress, done: 2, next_step: 's3', new_steps: 0 } }).progress,
    ).toEqual({
      started_at: new Date(at),
      completed_at: null,
      done: 2,
      next_step: 's3',
      new_steps: 0,
    });
  });

  it('reads the way to get access in its three forms, and null (#1867)', () => {
    const space = { cuid: 's1', name: 'Writers circle', slug: 'writers', emoji: '', type: 'pages', space_group_cuid: 'g1', locked: true };
    for (const way_in of [
      null,
      { type: 'team' },
      { type: 'link', name: 'See Gold', url: 'https://example.com' },
      { type: 'locked_space', space },
    ]) {
      expect(programSchema.parse({ ...program, can_start: false, way_in }).way_in).toEqual(way_in);
    }
    expect(programSchema.safeParse({ ...program, way_in: { type: 'link' } }).success).toBe(false);
  });

  it('reads a program that the person started, and keeps no word of one that is a draft again (#1868)', () => {
    const startedAt = new Date('2026-12-21T10:00:00Z');
    const mine = { cuid: 'pr1', community: { cuid: 'c1', name: 'Garden', slug: 'garden' }, started_at: startedAt };
    const words = {
      title: 'Notes that work',
      slug: 'notes-that-work',
      emoji: '',
      steps: 4,
      done: 1,
      archived: false,
      completed_at: null,
      new_steps: 0,
    };
    const running = { ...mine, ...words, is_here: true, next: step };
    expect(userProgramSchema.parse(running)).toEqual(running);
    expect(userProgramSchema.parse({ ...running, next: null, completed_at: startedAt.toISOString() })).toMatchObject({
      next: null,
      completed_at: startedAt,
    });
    expect(userProgramSchema.parse({ ...mine, ...words, is_here: false })).toEqual({ ...mine, is_here: false });
  });

  it('reads what comes next, with the state for the people who write the programs only (#1868)', () => {
    const next = {
      cuid: 'pr2',
      title: 'Letters',
      slug: 'letters',
      emoji: '',
      for_whom: 'You write',
      can_start: true,
      progress: { started_at: null, completed_at: null },
    };
    expect(nextProgramSchema.parse(next)).toEqual(next);
    expect(nextProgramSchema.parse({ ...next, state: 'draft' }).state).toBe('draft');
  });
});
