import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import type { NavigationSpaceGroup, Program, ProgramStep } from '@knowii/common';
import { EVENT_URL, PAGE_URL, RESOURCE_URL, SPACE_URL } from '@knowii/common';
import {
  closedStepOf,
  followedOf,
  programOf,
  PROGRAM_COMMUNITY,
  programStageOf,
  programStepOf,
  stagedOf,
  triedOf,
} from '@/test-utils/programs';

import { spaceNameOf } from './NextButton';
import type { Place } from './program-steps';
import {
  aboutOf,
  canMark,
  endOfStage,
  eventState,
  firstOpenStep,
  nextEventOf,
  numberOf,
  placeAt,
  stepHost,
  stepHref,
  stepListItem,
  stepOfPage,
  stagesWithResults,
  stepPlace,
  tryWay,
  wayOn,
} from './program-steps';
import cases from './step-cases.json';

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
    ['/community/tests/space/live/event/the-call', { space: 'live', event: 'the-call' }],
    ['/community/tests/space/library/Resource/a%20book/', { space: 'library', resource: 'a book' }],
    ['/community/tests/space/live/event/', null],
    ['/community/tests/space/live/member/you', null],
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

  it('starts at the first step that somebody can do now (#1865)', () => {
    const nobody = programStepOf('a', { counts: false });
    expect(firstOpenStep(PROGRAM_COMMUNITY, programOf([nobody, programStepOf('b')]))?.step.cuid).toBe('b');
    expect(firstOpenStep(PROGRAM_COMMUNITY, programOf([nobody]))).toBeNull();
  });

  it('has the program for a person who started it, and only for them', () => {
    const step = programStepOf('a');
    expect(stepHref(PROGRAM_COMMUNITY, step, followedOf(program))).toBe('/tests/course/page-a?program=notes-that-work');
    expect(stepHref(PROGRAM_COMMUNITY, step, followedOf(program, { started_at: null }))).toBe('/tests/course/page-a');
    expect(stepHref(PROGRAM_COMMUNITY, step, program)).toBe('/tests/course/page-a');
    expect(stepHref(PROGRAM_COMMUNITY, step)).toBe('/tests/course/page-a');
  });

  it('has the program for a person who tries it, on a lesson and a page only (#1881)', () => {
    const tried = triedOf(program);
    expect(stepHref(PROGRAM_COMMUNITY, programStepOf('a'), tried)).toBe('/tests/course/page-a?program=notes-that-work');
    expect(stepHref(PROGRAM_COMMUNITY, programStepOf('a', { type: 'page' }), tried)).toBe('/tests/course/page-a?program=notes-that-work');
    const event = { type: 'event', cuid: 'e', slug: 'e', space: { cuid: 'live', slug: 'live' } } as const;
    expect(stepHref(PROGRAM_COMMUNITY, programStepOf('a', { type: 'event', target: event }), tried)).not.toContain('program=');
  });

  it('is the web address itself for a link, and nothing for a closed step', () => {
    expect(stepHref(PROGRAM_COMMUNITY, linkTo('https://example.com/a'), followedOf(program))).toBe('https://example.com/a');
    expect(stepHref(PROGRAM_COMMUNITY, closedStepOf('a'), followedOf(program))).toBeUndefined();
  });
});

describe('the row of an event that is a draft (#1865)', () => {
  const event = {
    starts_at: new Date('2027-01-14T18:00:00Z'),
    ends_at: new Date('2027-01-14T19:00:00Z'),
    has_replay: false,
    replay: 'absent' as const,
  };

  it('says to a person who sees it that the members do not', () => {
    const row = (state: 'draft' | 'published') =>
      stepListItem(PROGRAM_COMMUNITY, closedStepOf('a', { title: 'The first call', only_if: 'Only if', event: { ...event, state } }));
    expect(row('draft').note).toBe('Draft, members do not see it');
    expect(row('published').note).toBe('Only if');
  });
});

it('gives no name for the hidden space of a free lesson, and the name of a space that shows (#1881)', () => {
  const inSpace = (cuid: string, space: { cuid?: string; slug: string }) =>
    programStepOf(cuid, { target: { type: 'page', cuid, slug: cuid, space } });
  const groups = [
    { cuid: 'g', name: 'Write', spaces: [{ cuid: 'guides', name: 'Guides', slug: 'guides' }] },
  ] as unknown as NavigationSpaceGroup[];
  const [free, open] = [inSpace('a', { slug: 'hidden' }), inSpace('b', { cuid: 'guides', slug: 'guides' })];

  expect(spaceNameOf(groups, free, open)).toBeNull();
  expect(spaceNameOf(groups, open, free)).toBe('Guides');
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
    stages: [first, second].map((steps, at) => programStageOf(`s${at}`, steps, { title: `Stage ${at}`, result: 'Notes' })),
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
    expect(stepOfPage(program, { type: 'page', cuid: 'page-six' })?.cuid).toBe('six');
    expect(stepOfPage(program, { type: 'page', cuid: 'page-three' })).toBeNull();
  });
});

const NOW = new Date('2027-01-14T18:30:00Z');
const HOUR = 60 * 60 * 1000;
/** An event that starts and ends so many hours from now */
const eventAt = (from: number, to: number, changes: Partial<NonNullable<ProgramStep['event']>> = {}): Partial<ProgramStep> => ({
  type: 'event',
  target: { type: 'event', cuid: 'e', slug: 'the-call', space: { cuid: 'live', slug: 'live' } },
  event: {
    starts_at: new Date(NOW.getTime() + from * HOUR),
    ends_at: new Date(NOW.getTime() + to * HOUR),
    state: 'published',
    has_replay: false,
    replay: changes.has_replay === true ? 'published' : 'absent',
    ...changes,
  },
});
const courseOf = (lessons: number, done = 0): Partial<ProgramStep> => ({
  type: 'course',
  target: { type: 'course', cuid: 'c', slug: 'course', lesson: lessons === 0 ? null : { slug: 'one', title: 'One' } },
  course: { lessons, done, new_lessons: 0 },
});
/** The states of the table, as the server gives them for an open step */
const STATES: Record<string, Partial<ProgramStep>> = {
  'page there': { type: 'page' },
  'resource there': {
    type: 'resource',
    resource_type: 'video',
    target: { type: 'resource', cuid: 'r', slug: 'video', space: { cuid: 'library', slug: 'library' } },
  },
  'space there': { type: 'space', target: { type: 'space', cuid: 's', slug: 'hello', space_type: 'chat' } },
  'course with lessons': courseOf(8),
  'course without a lesson': courseOf(0),
  'event to come': eventAt(1, 2),
  'event now': eventAt(-0.5, 0.5),
  'event replay': eventAt(-2, -1, { has_replay: true }),
  'event over': eventAt(-2, -1),
  'event over, planned': eventAt(-2, -1, { replay: 'planned' }),
  'event over, made again': eventAt(-2, -1, { replay: 'again' }),
  'event over, late': eventAt(-2, -1, { replay: 'unavailable' }),
  'event cancelled': eventAt(1, 2, { state: 'cancelled' }),
  'event draft': eventAt(1, 2, { state: 'draft' }),
};

/*
 * One table for the server and for the pages (design 4.2, #1865): `ProgramKindsTest.php` reads the same file. A step that is not
 * shown is not in the answer of the server
 */
describe('what each kind of step counts, and where "Next" leads', () => {
  const shown = cases.filter((one) => one.shown);

  it('has a step for each state of the table', () => {
    expect(
      shown
        .filter((one) => one.open)
        .map((one) => `${one.kind} ${one.state}`)
        .filter((state) => !(state in STATES)),
    ).toEqual([]);
  });

  it.each(shown.map((one) => [one.case, one] as const))('%s', (_name, one) => {
    const type = one.kind as ProgramStep['type'];
    const step = one.open
      ? programStepOf('it', { ...STATES[`${one.kind} ${one.state}`], done: one.done, ...(one.counts ? {} : { counts: false }) })
      : closedStepOf('it', { type, done: one.done });
    const program = programOf([programStepOf('before', { done: true }), step]);
    const before = program.stages?.[0]?.steps[0] as ProgramStep;
    // An event that can be marked is not always one to mark now: `wayOn` reads the clock of the page
    expect(wayOn(program, before).next?.cuid ?? null).toBe(one.next ? 'it' : null);
    expect(numberOf(program, step)).toBe(one.counts ? 2 : null);
    if (one.mark !== null && one.open) {
      expect(canMark(step, NOW)).toBe(one.mark);
    }
  });
});

describe('what a row says about each kind of step (#1865)', () => {
  const say = (step: ProgramStep) => aboutOf(step, { now: NOW, zone: 'Europe/Brussels' }).replaceAll('\u00a0', ' ');
  it.each([
    ['event to come', 'Event, 14 January, 20:30, 10 min'],
    ['event now', 'Event, now, until 20:00'],
    ['event replay', 'Event, replay, 10 min'],
    ['event over', 'Event, over, no replay'],
    ['event over, late', 'Event, over, no replay'],
    ['event over, planned', 'Event, over, no replay yet'],
    ['event over, made again', 'Event, over, no replay yet'],
    ['event cancelled', 'Event, cancelled'],
    ['course with lessons', 'Course, 8 lessons, 10 min'],
    ['course without a lesson', 'Course, no lesson yet'],
    ['resource there', 'Video, 10 min'],
    ['space there', 'Chat, 10 min'],
  ])('%s: "%s"', (state, words) => {
    expect(say(programStepOf('a', STATES[state]))).toBe(words);
  });

  it('says how far the person is in a course', () => {
    expect(say(programStepOf('a', courseOf(8, 3)))).toBe('Course, 3 of 8 lessons done');
  });

  it('says of a closed step nothing but its type, and in a course that the person did lessons there', () => {
    const row = (changes: Partial<ProgramStep>) => stepListItem(PROGRAM_COMMUNITY, closedStepOf('a', changes));
    expect(row({ type: 'space' })).toMatchObject({ title: 'Space, not open for you yet', about: undefined });
    expect(row({ type: 'event' })).toMatchObject({ title: 'Event, not open for you yet', about: undefined });
    expect(row({ type: 'course', did_lessons: true }).about).toBe('You did lessons here.');
    expect(row({ type: 'course', did_lessons: true, title: 'The basics' }).about).toBe('Course. You did lessons here.');
  });
});

describe('the way past each kind of step (#1865)', () => {
  const page = (cuid: string) => programStepOf(cuid);
  const toCome = programStepOf('call', {
    ...eventAt(0, 0),
    event: {
      starts_at: new Date(Date.now() + HOUR),
      ends_at: new Date(Date.now() + 2 * HOUR),
      state: 'published',
      has_replay: false,
      replay: 'absent',
    },
  });
  const cancelled = programStepOf('off', { ...eventAt(1, 2, { state: 'cancelled' }), counts: false });

  it('does not send the person back to an event to come, and sends them back to a course', () => {
    const last = page('last');
    const way = wayOn(programOf([toCome, cancelled, programStepOf('course', courseOf(2)), last]), last);
    expect(way.left.map((one) => one.cuid)).toEqual(['course']);
  });

  it('does not send the person back to an event that is over, which does not count', () => {
    const over = programStepOf('over', { ...eventAt(0, 0), event: { ...cancelled.event!, state: 'published' }, counts: false });
    const last = page('last');
    const past = { ...over, event: { ...over.event!, starts_at: new Date(Date.now() - 2 * HOUR), ends_at: new Date(Date.now() - HOUR) } };
    expect(canMark(past)).toBe(true);
    expect(wayOn(programOf([past, last]), last).left).toEqual([]);
  });

  it('gives no mark to a draft, also after its start', () => {
    expect(canMark(programStepOf('a', eventAt(-2, -1, { state: 'draft', has_replay: true })), NOW)).toBe(false);
    expect(canMark(programStepOf('a', eventAt(-0.5, 0.5, { state: 'draft' })), NOW)).toBe(false);
  });

  it('says a place without a number for a step that nobody can do now, and counts the others only', () => {
    const program = programOf([page('a'), cancelled, page('b')]);
    expect(stepPlace(program, cancelled)).toBe('After step 1');
    expect(stepPlace(program, program.stages?.[0]?.steps[2] as ProgramStep)).toBe('Step 2 of 2');
    expect(stepPlace(programOf([cancelled]), cancelled)).toBe('Before step 1');
  });

  it('gives the next event in time, not in the order of the path', () => {
    const later = programStepOf('later', {
      ...toCome,
      cuid: 'later',
      event: { ...toCome.event!, starts_at: new Date(Date.now() + 5 * HOUR) },
    });
    expect(nextEventOf(programOf([later, cancelled, toCome]))?.cuid).toBe('call');
    expect(nextEventOf(programOf([later, { ...toCome, done: true }]))?.cuid).toBe('later');
    expect(nextEventOf(programOf([{ ...later, required: false }, cancelled]))).toBeNull();
    // One that runs now comes first
    const now = { ...toCome, cuid: 'now', event: { ...toCome.event!, starts_at: new Date(Date.now() - HOUR) } };
    expect(nextEventOf(programOf([later, now]))?.cuid).toBe('now');
    expect(eventState(page('a'))).toBeNull();
  });

  it('finds a step by its type too: two kinds can have the same id', () => {
    const steps = [programStepOf('event', eventAt(1, 2)), programStepOf('page', { type: 'page' })];
    const program = programOf([
      steps[0]!,
      { ...steps[1]!, target: { type: 'page', cuid: 'e', slug: 'e', space: { cuid: 's', slug: 's' } } },
    ]);
    expect(stepOfPage(program, { type: 'page', cuid: 'e' })?.cuid).toBe('page');
  });

  it.each<[string, Partial<ProgramStep>, Place]>([
    ['the event', eventAt(1, 2), { type: 'event', cuid: 'e' }],
    ['the resource', STATES['resource there'] ?? {}, { type: 'resource', cuid: 'r' }],
    ['the space', STATES['space there'] ?? {}, { type: 'space', cuid: 's' }],
    ['the course itself', courseOf(2), { type: 'space', cuid: 'c' }],
    ['a lesson of the course', courseOf(2), { type: 'page', cuid: 'one', course: 'c' }],
  ])('finds the step on the page of %s', (_name, changes, place) => {
    expect(stepOfPage(programOf([page('a'), programStepOf('it', changes)]), place)?.cuid).toBe('it');
    expect(stepOfPage(programOf([page('a')]), place)).toBeNull();
  });
});

describe('the address of each kind of step (#1865)', () => {
  it.each([
    ['event now', '/event-page/live/the-call?program=notes-that-work'],
    ['resource there', '/resource-page/library/video?program=notes-that-work'],
    ['space there', '/space-page/hello?program=notes-that-work'],
    // The lesson that the person goes on with. Without one, the page of the course
    ['course with lessons', '/page-page/course/one?program=notes-that-work'],
    ['course without a lesson', '/space-page/course?program=notes-that-work'],
  ])('%s: %s', (state, href) => {
    const previous = (globalThis as { route?: unknown }).route;
    const names: Record<string, string> = {
      [EVENT_URL]: 'event-page',
      [RESOURCE_URL]: 'resource-page',
      [SPACE_URL]: 'space-page',
      [PAGE_URL]: 'page-page',
    };
    Object.defineProperty(globalThis, 'route', {
      value: (name: string, { communitySlug: _community, program, ...params }: Record<string, string>) =>
        `/${[names[name], ...Object.values(params)].join('/')}${program ? `?program=${program}` : ''}`,
      writable: true,
    });
    const program = followedOf(programOf([programStepOf('a')]));
    expect(stepHref(PROGRAM_COMMUNITY, programStepOf('it', STATES[state]), program)).toBe(href);
    Object.defineProperty(globalThis, 'route', { value: previous, writable: true });
  });
});

describe('the end of a stage (#1865)', () => {
  const [a, b, extra, c] = [programStepOf('a'), programStepOf('b'), programStepOf('extra', { required: false }), programStepOf('c')];
  const first = programStageOf('s1', [a, b, extra], { title: 'Collect', result: 'ten notes' });
  const second = programStageOf('s2', [c], { title: 'Connect', result: null });

  it.each<[string, ProgramStep, ProgramStep | null, string | undefined]>([
    ['the way goes on in the stage', a, b, undefined],
    ['the way goes on in another stage', b, c, 's1'],
    ['the way goes nowhere', b, null, 's1'],
    ['an optional step', extra, c, undefined],
    ['a stage without a result', c, null, undefined],
  ])('%s', (_what, step, goesOn, cuid) => {
    expect(endOfStage(stagedOf([first, second]), step, goesOn)?.stage.cuid).toBe(cuid);
  });

  it('is nothing for a program with one stage', () => {
    expect(endOfStage(stagedOf([first]), b, null)).toBeNull();
  });

  it('gives no result of a stage whose steps all lost what they point at', () => {
    const [ends, lost] = [
      { ...second, result: 'ten links' },
      programStageOf('s3', [programStepOf('d', { gone: true })], { title: 'Share', result: 'one talk' }),
    ];
    expect(stagesWithResults(stagedOf([first, ends, lost])).map((stage) => stage.cuid)).toEqual(['s1', 's2']);
  });

  it('gives no result of a stage with only an event that is a draft: the members do not see it', () => {
    const at = new Date();
    const event = { starts_at: at, ends_at: at, state: 'draft' as const, has_replay: false, replay: 'absent' as const };
    const stage = programStageOf('s3', [programStepOf('d', { type: 'event', event })], { title: 'Share', result: 'one talk' });
    expect(stagesWithResults(stagedOf([first, { ...second, result: 'ten links' }, stage])).map(({ cuid }) => cuid)).toEqual(['s1', 's2']);
  });
});

describe('the way of a person who tries the program (#1881)', () => {
  const event = (cuid: string, changes: Partial<ProgramStep> = {}) => programStepOf(cuid, { type: 'event', ...changes });
  const cuidsOf = (steps: ProgramStep[]) => steps.map(({ cuid }) => cuid);
  const from = (cuid: string, steps: ProgramStep[]) => {
    const { next, closed, later, passed, previous, left } = tryWay(
      triedOf(programOf(steps)),
      steps.find((step) => step.cuid === cuid) as ProgramStep,
    );
    return {
      next: next?.cuid,
      closed: closed?.cuid,
      later: cuidsOf(later),
      passed: cuidsOf(passed),
      previous: previous?.cuid,
      left: cuidsOf(left),
    };
  };
  const nothing = { next: undefined, closed: undefined, later: [], passed: [], previous: undefined, left: [] };

  it('goes from one free step to the next, past an open step of another kind', () => {
    expect(from('a', [programStepOf('a'), event('v'), programStepOf('b')])).toEqual({ ...nothing, next: 'b', passed: ['v'] });
  });

  it('stops at a required step that is closed, and knows the free steps after it', () => {
    const steps = [programStepOf('a'), closedStepOf('c'), event('v'), programStepOf('b'), programStepOf('o', { required: false })];
    expect(from('a', steps)).toEqual({ ...nothing, closed: 'c', later: ['b', 'o'] });
  });

  it('is not stopped by an optional step that is closed, or by a step that nobody can do now', () => {
    const steps = [
      programStepOf('a'),
      closedStepOf('c', { required: false }),
      event('v', { can_open: false, counts: false }),
      programStepOf('b'),
    ];
    expect(from('a', steps)).toEqual({ ...nothing, next: 'b' });
  });

  it('has an optional step on the way only from an optional one', () => {
    const steps = [
      programStepOf('a'),
      programStepOf('o', { required: false }),
      programStepOf('p', { required: false }),
      programStepOf('b'),
    ];
    expect(from('a', steps).next).toBe('b');
    expect(from('o', steps).next).toBe('p');
    expect(from('b', steps).previous).toBe('a');
  });

  it('stops only at a required step, and names the optional ones among the later free steps only', () => {
    const optional = { required: false };
    const steps = [
      programStepOf('x', optional),
      programStepOf('a'),
      programStepOf('o', optional),
      closedStepOf('p', optional),
      event('v', optional),
      closedStepOf('c'),
      programStepOf('q', optional),
      programStepOf('b'),
    ];
    expect(from('o', steps)).toEqual({ ...nothing, closed: 'c', later: ['q', 'b'], previous: 'a', left: ['a'] });
  });

  it('names no closed step while the way goes on, and no later step that nobody can do now', () => {
    const steps = [programStepOf('a'), programStepOf('b'), closedStepOf('c'), programStepOf('d', { counts: false }), programStepOf('e')];
    expect(from('a', steps)).toEqual({ ...nothing, next: 'b' });
    expect(from('b', steps)).toEqual({ ...nothing, closed: 'c', later: ['e'], previous: 'a', left: ['a'] });
  });

  it('knows the free steps before it that are not done', () => {
    const steps = [programStepOf('a'), programStepOf('b', { done: true }), closedStepOf('c'), event('v'), programStepOf('d')];
    expect(from('d', steps)).toEqual({ ...nothing, previous: 'b', left: ['a'] });
  });
});
