import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import type { Program, ProgramStep } from '@knowii/common';
import { closedStepOf, followedOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { placeAt, stepHost, stepHref, stepOfPage, stepPlace, wayOn } from './program-steps';

const linkTo = (url: string) => programStepOf('a', { type: 'link', target: { type: 'link', url } });

describe('the host of a step', () => {
  it.each([
    ['https://www.example.com/video', 'example.com'],
    ['https://notes.example.com', 'notes.example.com'],
    // Only at the start, and only as a whole part
    ['https://my.www.example.com', 'my.www.example.com'],
    ['https://wwwhat.example.com', 'wwwhat.example.com'],
    ['javascript:alert(1)', null],
  ])('of %s is %s', (url, host) => {
    expect(stepHost(linkTo(url))).toBe(host);
  });

  it('is there for a web address only', () => {
    expect(stepHost(programStepOf('a'))).toBeNull();
  });
});

describe('the place behind an address', () => {
  const at = (path: string) => `${window.location.origin}${path}`;
  it.each([
    ['/community/tests/space/guides/page/why', { space: 'guides', page: 'why' }],
    ['/community/tests/space/a%20b/', { space: 'a b' }],
    ['/COMMUNITY/Tests/SPACE/guides', { space: 'guides' }],
    ['/community/tests/space/%zz', null],
    ['/community/tests/space/guides/page/why/edit', null],
  ])('%s', (path, place) => {
    expect(placeAt(at(path), 'tests')).toEqual(place);
  });
});

describe('the address of a step (#1866)', () => {
  let previousRoute: unknown;
  beforeAll(() => {
    previousRoute = (globalThis as { route?: unknown }).route;
    Object.defineProperty(globalThis, 'route', {
      value: (_name: string, { communitySlug, spaceSlug, pageSlug, ...query }: Record<string, string>) =>
        `/${communitySlug}/${spaceSlug}/${pageSlug}${Object.keys(query).length > 0 ? `?${new URLSearchParams(query)}` : ''}`,
      writable: true,
    });
  });
  afterAll(() => {
    Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
  });
  const program = programOf([programStepOf('a')]);

  it('has the program for a person who started it, and only for them', () => {
    const step = programStepOf('a');
    expect(stepHref(PROGRAM_COMMUNITY, step, followedOf(program))).toBe('/tests/course/page-a?program=notes-that-work');
    expect(stepHref(PROGRAM_COMMUNITY, step, followedOf(program, { started_at: null }))).toBe('/tests/course/page-a');
    expect(stepHref(PROGRAM_COMMUNITY, step, program)).toBe('/tests/course/page-a');
    expect(stepHref(PROGRAM_COMMUNITY, step)).toBe('/tests/course/page-a');
  });

  it('is the web address itself for a link, and nothing for a closed step', () => {
    expect(stepHref(PROGRAM_COMMUNITY, linkTo('https://example.com/a'), followedOf(program))).toBe('https://example.com/a');
    expect(stepHref(PROGRAM_COMMUNITY, closedStepOf('a'), followedOf(program))).toBeUndefined();
  });
});

describe('the way through a program (#1866)', () => {
  // Two stages: 1 and 2, then 3 and 4 closed, an optional one, 5 a web address, 6
  const elsewhere = { type: 'page', cuid: 'page-six', slug: 'six', space: { cuid: 'guides', slug: 'guides' } } as const;
  const link = { type: 'link', target: { type: 'link', url: 'https://example.com' } } as const;
  const first = [programStepOf('one', { done: true }), programStepOf('two')];
  const second = [
    closedStepOf('three'),
    closedStepOf('four'),
    programStepOf('extra', { required: false }),
    programStepOf('five', link),
    programStepOf('six', { type: 'page', target: elsewhere }),
  ];
  const program: Program = {
    ...programOf([...first, ...second]),
    stages: [first, second].map((steps, at) => ({ cuid: `s${at}`, title: `Stage ${at}`, text: null, result: 'Notes', steps })),
  };
  const step = (cuid: string): ProgramStep => [...first, ...second].find((one) => one.cuid === cuid) as ProgramStep;
  const from = (cuid: string) => {
    const { next, passed, previous, left } = wayOn(program, step(cuid));
    return { next: next?.cuid, passed: passed.map((one) => one.cuid), previous: previous?.cuid, left: left.map((one) => one.cuid) };
  };

  it.each([
    ['one', { next: 'two', passed: [], previous: undefined, left: ['two', 'five', 'six'] }],
    // Into the next stage, past the closed steps and the optional one
    ['two', { next: 'five', passed: ['three', 'four'], previous: 'one', left: ['five', 'six'] }],
    // From an optional step, an optional one is on the way too; nothing leads back to a web address
    ['extra', { next: 'five', passed: [], previous: 'two', left: ['two', 'five', 'six'] }],
    ['five', { next: 'six', passed: [], previous: 'two', left: ['two', 'six'] }],
    ['six', { next: undefined, passed: [], previous: 'two', left: ['two', 'five'] }],
  ])('from %s', (cuid, way) => {
    expect(from(cuid)).toEqual(way);
  });

  it('leads from an optional step to the next optional one', () => {
    const two = [programStepOf('a', { required: false }), programStepOf('b', { required: false }), programStepOf('c')];
    expect(wayOn(programOf(two), two[0] as ProgramStep).next?.cuid).toBe('b');
    expect(wayOn(programOf(two), two[2] as ProgramStep).previous).toBeNull();
  });

  it('gives the closed steps that are left when nothing after this one is open', () => {
    const steps = [programStepOf('a'), closedStepOf('b'), closedStepOf('c', { required: false }), closedStepOf('d')];
    const way = wayOn(programOf(steps), steps[0] as ProgramStep);
    expect(way.next).toBeNull();
    expect(way.passed.map((one) => one.cuid)).toEqual(['b', 'd']);
  });

  it('never leads to a web address that is not http or https', () => {
    const steps = [programStepOf('a'), linkTo('javascript:alert(1)')].map((one, at) => ({ ...one, cuid: `s${at}` }));
    expect(wayOn(programOf(steps), steps[0] as ProgramStep)).toMatchObject({ next: null, left: [] });
  });

  it('says the place of a step in the whole path, and a closed step keeps its number', () => {
    expect(['one', 'four', 'six', 'extra'].map((cuid) => stepPlace(program, step(cuid)))).toEqual([
      'Step 1 of 6',
      'Step 4 of 6',
      'Step 6 of 6',
      'Optional step, after step 4',
    ]);
    const optional = programStepOf('x', { required: false });
    expect(stepPlace(programOf([optional, programStepOf('a')]), optional)).toBe('Optional step, before step 1');
    // An optional step has no number: it does not count for the next one
    const two = [programStepOf('a'), optional, programStepOf('y', { required: false })];
    expect(stepPlace(programOf(two), two[2] as ProgramStep)).toBe('Optional step, after step 1');
  });

  it('finds the step of a page', () => {
    expect(stepOfPage(program, 'page-six')?.cuid).toBe('six');
    expect(stepOfPage(program, 'page-three')).toBeNull();
  });
});
