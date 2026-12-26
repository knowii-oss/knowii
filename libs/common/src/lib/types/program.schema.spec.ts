import { describe, expect, it } from 'vitest';
import { programSchema, programStepSchema } from './program.schema';

const step = { cuid: 's1', type: 'lesson', title: null, minutes: null, required: true, only_if: null, can_open: false } as const;
const space = { cuid: 'sp1', name: 'Course', slug: 'course', emoji: '', type: 'course', space_group_cuid: 'g1', locked: true } as const;

describe('a step of a program (#1861)', () => {
  it('reads an open step to a page or a lesson, and one to a web address', () => {
    const page = { type: 'page', cuid: 'p1', slug: 'the-guide', space: { cuid: 'sp1', slug: 'guides' } } as const;
    expect(programStepSchema.parse({ ...step, can_open: true, title: 'The guide', target: page }).target).toEqual(page);

    const link = { type: 'link', url: 'https://example.com' } as const;
    expect(programStepSchema.parse({ ...step, type: 'link', can_open: true, title: 'The video', target: link }).target).toEqual(link);
  });

  it('reads a closed step without a title and without a target', () => {
    expect(programStepSchema.parse(step)).toEqual(step);
    expect(programStepSchema.parse({ ...step, locked_space: space }).locked_space).toEqual(space);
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
    created_at: '2026-12-26T10:00:00.000000Z',
    updated_at: '2026-12-26T10:00:00.000000Z',
    counts: { stages: 1, steps: 4, minutes: null },
  };

  it('reads a program of a list, of a member and of a person who writes it', () => {
    expect(programSchema.parse(program)).not.toHaveProperty('stages');
    expect(programSchema.parse({ ...program, published_at: '2026-12-26T10:00:00.000000Z' }).published_at).toBeInstanceOf(Date);
    const stages = [{ cuid: 'st1', title: null, text: null, result: null, steps: [step] }];
    expect(programSchema.parse({ ...program, state: 'draft', version: 2, stages })).toMatchObject({ state: 'draft', version: 2, stages });
    expect(programSchema.parse({ ...program, stages, counts: { stages: 1, steps: 4, minutes: 45, closed: 1 } }).counts).toEqual({
      stages: 1,
      steps: 4,
      minutes: 45,
      closed: 1,
    });
    expect(programSchema.safeParse({ ...program, state: 'hidden' }).success).toBe(false);
  });
});
