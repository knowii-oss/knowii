import { describe, expect, it } from 'vitest';
import type { Program, ProgramPageAccess, ProgramStep, ProgramTarget } from '@knowii/common';
import { closedStepOf, programOf, programStepOf } from '@/test-utils/programs';
import type { EditStep, PathAction, PathState, PickedTarget, ProgramDraft } from './path-editor';
import {
  afterSave,
  asNewProgram,
  changedParts,
  differences,
  draftOf,
  EMPTY_DRAFT,
  inputOf,
  holdText,
  isOnHold,
  mergeMine,
  missingOf,
  nameOf,
  newStep,
  numbersOf,
  onRowsOf,
  pathOf,
  pathReducer,
  outsideOf,
  previewOf,
  refusedSteps,
  stepErrorOf,
  titleOf,
  yoursOf,
} from './path-editor';
import { isSurelyAddress, webAddressIn } from './web-address';

const LINK = { type: 'link', url: 'https://example.com/video' } as const;
const EVENT = {
  starts_at: new Date('2020-01-01T10:00:00Z'),
  ends_at: new Date('2020-01-01T11:00:00Z'),
  state: 'published',
  has_replay: true,
  replay: 'published' as const,
} as const;
const PAGE: ProgramTarget = {
  type: 'page',
  cuid: 'pg',
  slug: 'guide',
  title: 'The guide',
  minutes: 4,
  space: { cuid: 's', slug: 's', name: 'Library' },
};

/**
 * A step as the server gives it to a person who writes the programs
 */
const managed = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep =>
  programStepOf(cuid, { own_title: null, target_title: `Step ${cuid}`, gone: false, ...changes });
const closed = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep =>
  closedStepOf(cuid, { own_title: null, target_title: null, gone: false, ...changes });
const draft = (steps: ProgramStep[], changes: Partial<Program> = {}) => draftOf(programOf(steps, changes));

const run = (state: PathState, ...actions: PathAction[]) => actions.reduce(pathReducer, state);
const keys = (state: { steps: EditStep[] }) => state.steps.map((step) => step.key).join('');
const abc = () => pathOf(draft([managed('a'), managed('b'), managed('c')]));

describe('the changes of the path', () => {
  it.each<[string, PathAction, string, string]>([
    ['a move to the end', { do: 'place', key: 'a', stage: 's1', at: 2 }, 'bca', 'Now step 3 of 3, after: Step c'],
    ['a move to the start', { do: 'place', key: 'c', stage: 's1', at: 0 }, 'cab', 'Now step 1 of 3, the first'],
    ['one row down', { do: 'move', key: 'a', by: 'down' }, 'bac', 'Now step 2 of 3, after: Step b'],
    ['one row up', { do: 'move', key: 'c', by: 'up' }, 'acb', 'Now step 2 of 3, after: Step a'],
    ['a removal', { do: 'remove', key: 'b' }, 'ac', 'Removed: Step b'],
  ])('%s, and its undo', (_what, action, order, message) => {
    const state = run(abc(), action);
    expect(keys(state)).toBe(order);
    expect(state.message).toBe(message);

    const back = run(state, { do: 'undo' });
    expect(keys(back)).toBe('abc');
    expect(back.message).toMatch(/^Undone: /);
    expect(back.history).toEqual([]);
    expect(back.turn).toBeGreaterThan(state.turn);
  });

  it('adds steps at the end, and replaces one in its place', () => {
    const added = run(abc(), { do: 'add', steps: [newStep(PAGE), newStep({ ...LINK, title: 'The video' })], stage: 's1' });
    expect(added.message).toBe('2 steps added');
    expect(added.steps.slice(3)).toMatchObject([
      { type: 'page', pageTitle: 'The guide', ownTitle: '', minutes: '4', page: { cuid: 'pg' } },
      { type: 'link', url: LINK.url, ownTitle: 'The video', minutes: '' },
    ]);
    const replaced = run(abc(), { do: 'replace', key: 'b', step: newStep(PAGE, { required: false, onlyIf: 'On a tablet' }) });
    expect(replaced.steps.map(titleOf)).toEqual(['Step a', 'The guide', 'Step c']);
    expect(replaced.steps[1]).toMatchObject({ required: false, onlyIf: 'On a tablet' });
    expect(keys(run(replaced, { do: 'undo' }))).toBe('abc');
  });

  it('keeps the words that were written after a move when the move is taken back', () => {
    const state = run(
      abc(),
      { do: 'place', key: 'a', stage: 's1', at: 2 },
      { do: 'edit', key: 'a', changes: { ownTitle: 'Start here' } },
      { do: 'undo' },
    );
    expect(keys(state)).toBe('abc');
    expect(state.steps[0]?.ownTitle).toBe('Start here');
  });

  it.each<PathAction>([
    { do: 'move', key: 'a', by: 'up' },
    { do: 'move', key: 'c', by: 'down' },
    { do: 'place', key: 'a', stage: 's1', at: 0 },
    { do: 'place', key: 'c', stage: 's1', at: 2 },
    { do: 'remove', key: 'x' },
    { do: 'add', steps: [], stage: 's1' },
    { do: 'move stage', stage: 's1', by: 'up' },
    { do: 'move stage', stage: 's1', by: 'down' },
    // A program has one stage at least
    { do: 'remove stage', stage: 's1', keeps: false },
    { do: 'remove stage', stage: 'x', keeps: true },
    { do: 'undo' },
  ])('changes nothing: %o', (action) => {
    const state = abc();
    expect(pathReducer(state, action)).toBe(state);
  });

  it('numbers the required steps only, and says the place of an optional step without a number', () => {
    const path = draft([managed('a'), managed('b', { required: false }), managed('c', { gone: true, can_open: false }), managed('d')]);
    expect(numbersOf(path.steps)).toEqual([1, null, null, 2]);
    expect(run(pathOf(path), { do: 'place', key: 'b', stage: 's1', at: 0 }).message).toBe('Now the first');
  });
});

describe('the words of a step', () => {
  it('keeps the direction of a title of another script in a sentence', () => {
    const [step] = pathOf(draftOf(programOf([programStepOf('a', { own_title: 'ملاحظات', title: 'ملاحظات' })]))).steps;
    expect(nameOf(step as EditStep)).toBe('\u2068ملاحظات\u2069');
    expect(titleOf(step as EditStep)).toBe('ملاحظات');
  });

  it('says nothing of a step that the person cannot open', () => {
    const [silent, named, gone] = draft([
      closed('x'),
      closed('y', { own_title: 'Read the guide', title: 'Read the guide' }),
      closed('z', { gone: true }),
    ]).steps as [EditStep, EditStep, EditStep];
    expect([silent, named, gone].map(titleOf)).toEqual(['A step that you cannot open', 'Read the guide', 'A step without its target']);
    expect(silent.page).toBeUndefined();
  });

  it.each([
    ['https://example.com/a b', null],
    ['https://example.com/a', 'https://example.com/a'],
    ['  HTTP://example.com ', 'http://example.com/'],
    ['example.com/notes?a=1', 'https://example.com/notes?a=1'],
    ['www.example.co.uk', 'https://www.example.co.uk/'],
    ['javascript:alert(1)', null],
    ['data:text/html,x', null],
    ['ftp://example.com', null],
    ['//example.com', null],
    ['notes', null],
    ['Version 2.0', null],
    ['2.0', null],
    ['', null],
  ])('reads "%s" as a web address or not', (text, address) => {
    expect(webAddressIn(text)).toBe(address);
  });

  it.each([
    ['https://example.com', true],
    ['www.example.com', true],
    ['example.com/notes', true],
    ['example.com:8080', true],
    ['Node.js', false],
    ['Obsidian.md', false],
    ['notes: a list', false],
  ])('is sure that "%s" is an address: %s', (text, isSure) => {
    expect(isSurelyAddress(text)).toBe(isSure);
  });

  it('finds what the server would refuse', () => {
    const page = newStep(PAGE);
    const link = newStep({ ...LINK, title: 'The video' });
    expect([page, link, { ...page, minutes: '1440' }].map(stepErrorOf)).toEqual([null, null, null]);
    expect(stepErrorOf({ ...link, url: 'javascript:alert(1)' })?.field).toBe('url');
    expect(stepErrorOf({ ...link, ownTitle: ' ' })?.field).toBe('title');
    expect(stepErrorOf({ ...page, ownTitle: '🌱'.repeat(120) })).toBeNull();
    expect(stepErrorOf({ ...page, ownTitle: 'a'.repeat(121) })?.field).toBe('title');
    expect(stepErrorOf({ ...page, minutes: '0' })?.field).toBe('minutes');
    expect(stepErrorOf({ ...page, minutes: '1441' })?.field).toBe('minutes');
    expect(stepErrorOf({ ...page, required: false, onlyIf: 'a'.repeat(161) })?.field).toBe('onlyIf');
    // Not sent, so not wrong
    expect(stepErrorOf({ ...page, required: true, onlyIf: 'a'.repeat(161) })).toBeNull();
  });

  it('gives the refusals of the server to their steps', () => {
    const sent = draft([managed('a'), managed('b'), managed('c')]);
    const errors = {
      'stages.0.steps.1.target': ['You cannot add this page'],
      'stages.0.steps.2.minutes': ['Too long'],
      stages: ['x'],
      title: ['y'],
    };
    expect([...refusedSteps(errors, sent)]).toEqual([
      ['b', { field: 'target', text: 'You cannot add this page' }],
      ['c', { field: 'minutes', text: 'Too long' }],
    ]);
  });
});

describe('the body of a save', () => {
  it('holds only what the person changed', () => {
    const before = draft([managed('a')]);
    const words = { ...before.words, title: ' Notes ', outcome: ' ' };
    const parts = changedParts(before, { ...before, words });
    expect(parts).toEqual(['title', 'outcome']);
    expect(inputOf({ ...before, words }, parts)).toEqual({ title: 'Notes', outcome: null });
    expect(changedParts(before, { ...before, words: { ...before.words, title: `${before.words.title} ` } })).toEqual([]);
  });

  it('names no page for a stored step, and gives nothing away of a closed one', () => {
    const before = draft([
      managed('a', { own_title: 'Mine' }),
      closed('b', { minutes: 5 }),
      managed('c', { type: 'link', target: LINK, own_title: 'The video', target_title: null }),
    ]);
    const added = [...before.steps, { ...newStep(PAGE), stage: 's1', required: false, onlyIf: ' On a tablet ' }];
    expect(inputOf({ ...before, steps: added }, ['steps'])).toEqual({
      stages: [
        {
          cuid: 's1',
          // The words of the only stage stay: another stage can come beside it
          title: null,
          text: null,
          result: 'Ten notes',
          steps: [
            { cuid: 'a', title: 'Mine', minutes: 10, required: true, only_if: null },
            { cuid: 'b', title: null, minutes: 5, required: true, only_if: null },
            { cuid: 'c', target: LINK, title: 'The video', minutes: 10, required: true, only_if: null },
            { target: { type: 'page', cuid: 'pg' }, title: null, minutes: 4, required: false, only_if: 'On a tablet' },
          ],
        },
      ],
    });
    expect(inputOf(EMPTY_DRAFT, ['steps'])).toEqual({ stages: [{ title: null, text: null, result: null, steps: [] }] });
  });
});

describe('after a save', () => {
  const one = { ...newStep(PAGE), stage: 'first' };
  const two = { ...newStep({ ...LINK, title: 'The video' }), stage: 'first' };
  const sent = { ...EMPTY_DRAFT, words: { ...EMPTY_DRAFT.words, title: 'Notes ' }, steps: [one, two] };
  const answer = draft([managed('a'), managed('b', { type: 'link', target: LINK, own_title: 'The video', target_title: null })], {
    title: 'Notes',
    outcome: null,
    emoji: '',
  });

  it('gives the new steps their cuid and keeps their keys', () => {
    const { saved, now } = afterSave(sent, sent, answer);
    expect(saved.steps.map((step) => [step.key, step.cuid])).toEqual([
      [one.key, 'a'],
      [two.key, 'b'],
    ]);
    expect(now).toEqual(saved);
    expect(now.words.title).toBe('Notes');
    expect(changedParts(saved, now)).toEqual([]);
    // Where the time comes from: the help under "Minutes" says the same after the save
    expect(saved.steps[0]).toMatchObject({ minutes: '10', textMinutes: 4 });
    expect(saved.steps[1]).not.toHaveProperty('textMinutes');
    expect(
      afterSave(saved, { ...saved, steps: saved.steps.map((step) => ({ ...step, minutes: '7' })) }, answer).now.steps[0],
    ).toMatchObject({
      minutes: '7',
      textMinutes: 4,
    });
  });

  it('keeps what the person wrote, moved and added while the save ran', () => {
    const third = { ...newStep({ ...PAGE, cuid: 'other', title: 'Another page' }), stage: 'first' };
    const meanwhile = { ...sent, words: { ...sent.words, outcome: 'ten notes' }, steps: [{ ...two, ownTitle: 'A film' }, one, third] };
    const { saved, now } = afterSave(sent, meanwhile, answer);
    expect(now.words).toMatchObject({ title: 'Notes', outcome: 'ten notes' });
    expect(now.steps.map((step) => [step.key, step.cuid, titleOf(step)])).toEqual([
      [two.key, 'b', 'A film'],
      [one.key, 'a', 'Step a'],
      [third.key, undefined, 'Another page'],
    ]);
    expect(changedParts(saved, now)).toEqual(['outcome', 'steps']);
  });

  it('keeps the keys when only the words were sent', () => {
    const { saved } = afterSave(sent, sent, answer);
    const words = { ...saved, words: { ...saved.words, outcome: 'ten notes' } };
    const again = afterSave(words, { ...words, steps: words.steps.slice(1) }, { ...answer, words: words.words });
    expect(again.saved.steps.map((step) => step.key)).toEqual([one.key, two.key]);
    expect(again.now.steps.map((step) => step.key)).toEqual([two.key]);
  });
});

describe('the undo over a save', () => {
  const saved = (state: PathState, answer: ProgramStep[]) => {
    const sent = { ...EMPTY_DRAFT, stages: state.stages, steps: state.steps };
    const next = afterSave(sent, sent, draft(answer));
    return run(state, { do: 'saved', path: next.now, stored: next.saved });
  };

  it('takes back a removal that was saved: the step comes back as a new one', () => {
    const state = saved(run(abc(), { do: 'remove', key: 'b' }), [managed('a'), managed('c')]);
    expect(state.message).toBe('');
    const back = run(state, { do: 'undo' });
    expect(back.steps.map((step) => [step.key, step.cuid])).toEqual([
      ['a', 'a'],
      ['b', undefined],
      ['c', 'c'],
    ]);
    expect(back.message).toBe('Undone: removing Step b');
  });

  it('gives a step that was new its row in every version before', () => {
    const step = newStep(PAGE);
    const state = saved(run(abc(), { do: 'add', steps: [step], stage: 's1' }, { do: 'place', key: step.key, stage: 's1', at: 0 }), [
      managed('n'),
      managed('a'),
      managed('b'),
      managed('c'),
    ]);
    const back = run(state, { do: 'undo' });
    expect(back.steps.map((one) => one.cuid)).toEqual(['a', 'b', 'c', 'n']);
  });

  it('offers no undo for the removal of a step that this person cannot open', () => {
    const start = pathOf(draft([managed('a'), closed('b')]));
    const state = saved(run(start, { do: 'remove', key: 'b' }), [managed('a')]);
    expect(state.history).toEqual([]);
  });
});

describe('the draft that the tab kept', () => {
  it('takes the words of the person, and the page of a step as the server gives it today', () => {
    const kept = draft([managed('a', { own_title: 'Mine' }), managed('gone')]);
    const again = onRowsOf(
      { ...kept, steps: [...kept.steps, { ...newStep(PAGE), stage: 's1' }] },
      draft([closed('a', { own_title: 'Theirs' })]),
    );
    expect(again.steps[0]).toMatchObject({ key: 'a', cuid: 'a', ownTitle: 'Mine', canOpen: false, pageTitle: null });
    expect(again.steps[0]?.page).toBeUndefined();
    expect(again.steps[1]).toMatchObject({ key: 'gone', cuid: 'gone' });
    // A new step of another load of the page: its key is free here
    expect(again.steps[2]?.key).not.toBe(newStep(PAGE).key);
    expect(again.steps[2]?.cuid).toBeUndefined();
  });
});

describe('a deleted program as a new one', () => {
  it('has every step without its row, and not the ones without a page', () => {
    const { draft: again, lost } = asNewProgram(draft([managed('a', { own_title: 'Mine' }), closed('b')]));
    expect(again.steps.map((step) => [step.cuid, step.ownTitle, step.page?.cuid])).toEqual([[undefined, 'Mine', 'page-a']]);
    expect(lost).toBe(1);
  });
});

describe('what is missing before the members see the program', () => {
  it('has the lines of the server, each with the place to go to', () => {
    expect(missingOf(EMPTY_DRAFT)).toEqual([
      { text: 'Write a title.', at: 'title' },
      { text: 'Say what the person has at the end.', at: 'outcome' },
      { text: 'Add a step.', at: 'steps' },
    ]);
    expect(missingOf(draft([managed('a')]))).toEqual([]);
    expect(missingOf(draft([managed('a', { required: false }), closed('b', { gone: true, required: false })]))).toEqual([
      { text: 'Choose at least one required step.', at: 'a' },
      { text: '1 step lost what it points at.', at: 'b', onlyToPublish: true },
    ]);
  });
});

describe('the program as a member sees it before the save', () => {
  it('has the same numbers as the server, and no step that lost its page', () => {
    const steps = [
      managed('a'),
      closed('b', { minutes: 5 }),
      managed('c', { required: false, minutes: null }),
      closed('d', { gone: true }),
    ];
    const preview = previewOf(draft(steps), null);
    expect(preview.counts).toEqual({ stages: 1, steps: 2, minutes: 15, closed: 1 });
    expect(preview.stages?.[0]?.steps.map((step) => [step.title, step.target?.type])).toEqual([
      ['Step a', 'page'],
      [null, undefined],
      ['Step c', 'page'],
    ]);
    expect(preview.state).toBeUndefined();
    // For a member who did not start, whatever the person who writes did
    expect(preview.can_start).toBe(true);
    expect(preview.progress).toEqual({ started_at: null, completed_at: null, done: 0, next_step: 'a', new_steps: 0 });
    expect(previewOf(draft([closed('b'), managed('c', { done: true })]), null).progress?.next_step).toBe('c');
    expect(previewOf(draft([closed('b'), managed('c', { required: false })]), null).progress?.next_step).toBeNull();
    expect(previewOf(draft([managed('a', { minutes: null })]), null).counts.minutes).toBeNull();
    expect(previewOf(EMPTY_DRAFT, null).stages).toEqual([]);
  });
});

/*
 * The page of the program for a member who is in no access group (#1881, free-preview.md, 9.1). The server says what is open for
 * them: the drawing of it is the one of the real page (every-kind.spec.tsx, ProgramSteps)
 */
describe('the program without access', () => {
  const accessOf = (step: EditStep) => step.access;
  const of = (access: ProgramPageAccess['access'], name = 'Writing course'): Partial<ProgramStep> => ({
    page_access: { access, space_name: name, can_set_free_preview: access !== 'members' },
  });
  const groups: Partial<Program> = { door: 'groups', access_groups: [{ cuid: 'g', name: 'Gold' }] };
  const outside = (steps: ProgramStep[], changes: Partial<Program> = groups) => outsideOf(draft(steps, changes), null, accessOf);
  const stepsIn = (program: Program) => (program.stages ?? []).flatMap((stage) => stage.steps);

  it('opens the steps that the server opens for them, and gives nothing of the target of the others', () => {
    const program = outside([
      managed('a', of('locked')),
      managed('b', of('free')),
      managed('c', of('members', 'Library')),
      managed('d', { ...of('hidden', 'Secret'), own_title: 'My words', title: 'My words' }),
      managed('link', { type: 'link', target: LINK, own_title: 'The video', title: 'The video' }),
      closed('e'),
    ]);
    expect(stepsIn(program).map((step) => [step.cuid, step.can_open, step.title])).toEqual([
      ['a', false, null],
      ['b', true, 'Step b'],
      ['c', true, 'Step c'],
      ['d', false, 'My words'],
      ['link', true, 'The video'],
      ['e', false, null],
    ]);
    const [locked, , , hidden] = stepsIn(program);
    expect(locked).toMatchObject({ locked_space: { name: 'Writing course', slug: 'course', locked: true } });
    expect(Object.keys(hidden ?? {}).sort()).toEqual(
      ['cuid', 'type', 'title', 'minutes', 'required', 'only_if', 'can_open', 'done', 'is_new'].sort(),
    );
    expect(JSON.stringify(program)).not.toMatch(/Step a|Step d|Secret|page-a|page-d/);
    expect(program.counts).toMatchObject({ steps: 6, closed: 3 });
  });

  it('follows the marks of now, and not the ones of the program', () => {
    const now = draft([managed('a', of('locked')), managed('b', of('free'))], groups);
    const program = outsideOf(now, null, (step) => ({ access: step.key === 'a' ? 'free' : 'hidden' }));
    expect(stepsIn(program).map((step) => step.can_open)).toEqual([true, false]);
  });

  it.each<[ProgramStep['type'], Partial<ProgramStep>]>([
    [
      'event',
      {
        target: { type: 'event', cuid: 'ev', slug: 'ev', space: { cuid: 'sp', slug: 'sessions' } },
        event: { ...EVENT, state: 'cancelled' },
      },
    ],
    ['course', { target: { type: 'course', cuid: 'sp', slug: 'sessions', lesson: null }, course: { lessons: 0, done: 0, new_lessons: 0 } }],
    ['resource', { target: { type: 'resource', cuid: 'r', slug: 'r', space: { cuid: 'sp', slug: 'sessions' } }, resource_type: 'book' }],
  ])('gives no state of a closed step, so it counts: %s', (type, changes) => {
    const program = outside([managed('a', { type, ...of('locked', 'Sessions'), ...changes })]);
    const [step] = stepsIn(program);
    expect(program.counts.steps).toBe(1);
    expect(step).toMatchObject({ can_open: false, locked_space: { name: 'Sessions', slug: 'sessions' } });
    expect(step).not.toHaveProperty('event');
    expect(step).not.toHaveProperty('course');
    expect(step).not.toHaveProperty('resource_type');
  });

  it('keeps the condition of an optional step, and the locked space of a step that the person who writes cannot open', () => {
    const space = {
      cuid: 'sp',
      name: 'Inner circle',
      slug: 'inner-circle',
      emoji: '',
      type: 'course',
      space_group_cuid: 'g',
      locked: true,
    } as const;
    const [optional, unknown] = stepsIn(
      outside([managed('a', { ...of('hidden'), required: false, only_if: 'You miss somebody' }), closed('b', { locked_space: space })]),
    );
    expect(optional).toMatchObject({ can_open: false, required: false, only_if: 'You miss somebody' });
    expect(unknown).toMatchObject({ can_open: false, locked_space: { name: 'Inner circle', slug: 'inner-circle' } });
  });

  it('has no step for an event that is a draft', () => {
    const event = {
      target: { type: 'event', cuid: 'ev', slug: 'ev', space: { cuid: 'sp', slug: 'sessions' } },
      event: { ...EVENT, state: 'draft' },
    } as const;
    expect(
      stepsIn(outside([managed('a', { type: 'event', ...of('hidden'), ...event }), managed('b', of('free'))])).map((step) => step.cuid),
    ).toEqual(['b']);
  });

  it('gives the way in of the server: the link, else the first locked space of a required step, else the team', () => {
    const steps = [
      managed('a', { ...of('locked', 'Extra'), required: false }),
      managed('b', of('hidden')),
      managed('c', of('locked', 'Course 2')),
    ];
    const link = { way_in_name: 'Join Gold', way_in_url: 'https://example.com/gold' };
    expect(outside(steps, { ...groups, ...link })).toMatchObject({
      can_start: false,
      way_in: { type: 'link', name: 'Join Gold', url: 'https://example.com/gold' },
    });
    expect(outside(steps)).toMatchObject({ can_start: false, way_in: { type: 'locked_space', space: { name: 'Course 2' } } });
    expect(outside(steps.slice(0, 2)).way_in).toEqual({ type: 'team' });
    // A link without its words is no link
    expect(outside(steps, { ...groups, ...link, way_in_name: ' ' }).way_in).toMatchObject({ type: 'locked_space' });
    // With a door for every member they start, and nobody tells them how to get in
    const forAll = outside(steps, { door: 'members' });
    expect(forAll.can_start).toBe(true);
    expect(forAll.way_in).toBeUndefined();
  });
});

describe('two managers', () => {
  const steps = [managed('a'), managed('b'), closed('c')];
  const before = draft(steps);

  it('says what the other one changed, with the words before', () => {
    const now = draft([managed('b', { minutes: 20 }), managed('a', { own_title: 'Start here', title: 'Start here' }), closed('d')], {
      title: 'Notes that last',
      outcome: null,
    });
    expect(differences(before, now)).toEqual([
      { part: 'title', what: 'The title', items: [{ text: 'Notes that last', before: 'Notes that work' }] },
      {
        part: 'outcome',
        what: "The words after 'At the end'",
        items: [{ text: 'Empty now', before: 'a small set of notes that you use each day' }],
      },
      // A step that this person cannot open says nothing here too
      { part: 'steps', what: '1 step added', items: [{ text: 'A step that you cannot open' }] },
      { part: 'steps', what: '1 step removed', items: [{ text: 'A step that you cannot open' }] },
      {
        part: 'steps',
        what: '2 steps changed',
        items: [
          { text: 'Step b, minutes: 20', before: '10' },
          { text: 'Start here', before: 'Step a' },
        ],
      },
      { part: 'steps', what: 'The order of the steps', items: [] },
    ]);
    expect(differences(before, before)).toEqual([]);
  });

  it('has the words of this person, and what they did to the steps', () => {
    const mine = { ...before, words: { ...before.words, title: 'Mine', outcome: '' }, steps: before.steps.slice(1) };
    expect(yoursOf('title', before, mine)).toEqual(['Mine']);
    expect(yoursOf('outcome', before, mine)).toEqual(['empty']);
    expect(yoursOf('steps', before, mine)).toEqual(['1 step removed: Step a']);
  });

  it('names the steps that this person moved, as few as explain the new order', () => {
    const all = draft([...'abcdefgh'].map((cuid) => managed(cuid)));
    const orderOf = (names: string) => {
      const now = names.split('').map((name) => all.steps.find((step) => step.cuid === name) as EditStep);
      return yoursOf('steps', all, { ...all, steps: now }).map((text) => text.replace(/[\u2066-\u2069]/g, ''));
    };
    expect(orderOf('abcdefgh')).toEqual([]);
    expect(orderOf('bcdefgah')).toEqual(['you moved Step a after Step g']);
    expect(orderOf('gabcdefh')).toEqual(['you moved Step g to the first place']);
    expect(orderOf('bacdefgh')).toEqual(['you moved Step a after Step b']);
    expect(orderOf('cdabefhg')).toEqual(['you moved Step a, Step b, and Step g']);
    expect(orderOf('defghabc')).toEqual(['you moved Step a, Step b, and Step c']);
    expect(orderOf('efghabcd')).toEqual(['you moved 4 steps']);
    expect(orderOf('hgfedcba')).toEqual(['you moved 7 steps']);
    // What was removed is no move
    expect(orderOf('bcdefgh')).toEqual(['1 step removed: Step a']);
    expect(orderOf('cbdefgh')).toEqual(['you moved Step b after Step c', '1 step removed: Step a']);
  });

  it('keeps both when they changed other parts', () => {
    const theirs = draft([managed('b'), managed('a'), closed('c')], { outcome: 'ten notes' });
    const mine = { ...before, words: { ...before.words, title: 'Mine' } };
    const { draft: merged, lost } = mergeMine(before, mine, theirs);
    expect(merged.words).toMatchObject({ title: 'Mine', outcome: 'ten notes' });
    expect(merged.steps).toBe(theirs.steps);
    expect(lost).toEqual([]);
    expect(changedParts(theirs, merged)).toEqual(['title']);
  });

  it('brings a removed step back as a new one, and not the one that this person cannot open', () => {
    const theirs = draft([managed('z')]);
    const mine = { ...before, steps: before.steps.map((step) => (step.key === 'a' ? { ...step, ownTitle: 'Mine' } : step)) };
    const { draft: merged, lost } = mergeMine(before, mine, theirs);
    expect(merged.steps.map((step) => [step.key, step.cuid, step.page?.cuid])).toEqual([
      ['a', undefined, 'page-a'],
      ['b', undefined, 'page-b'],
    ]);
    expect(lost.map((step) => step.key)).toEqual(['c']);
    expect(inputOf(merged, ['steps']).stages?.[0]?.steps[0]).toEqual({
      target: { type: 'page', cuid: 'page-a' },
      title: 'Mine',
      minutes: 10,
      required: true,
      only_if: null,
    });
  });
});

describe('every kind of target (#1865)', () => {
  const inLive = { cuid: 't', slug: 'the-target', space: { cuid: 'live', slug: 'live', name: 'Live' } };
  const event = EVENT;
  const TARGETS: PickedTarget[] = [
    { type: 'course', cuid: 't', slug: 'the-target', name: 'The target', emoji: '', lessons_count: 8, minutes: 80 },
    { type: 'event', ...inLive, title: 'The target', minutes: 60, event },
    { type: 'resource', ...inLive, title: 'The target', minutes: null, resource_type: 'book' },
    { type: 'space', ...inLive, title: 'The target', minutes: null, space_type: 'chat' },
  ];

  it.each(TARGETS.map((target) => [target.type, target] as const))(
    'a %s is sent by its cuid, and is a new step again after a delete',
    (type, target) => {
      const step = { ...newStep(target), stage: 'first' };
      expect(titleOf(step)).toBe('The target');
      const sent = (one: ProgramDraft) => inputOf(one, ['steps']).stages?.[0]?.steps[0]?.target;
      const made = { ...EMPTY_DRAFT, steps: [step] };
      expect(sent(made)).toEqual({ type, cuid: 't' });
      // A stored step keeps its target without a word, and comes back with it when the program is saved again as a new one
      const stored = { ...made, steps: [{ ...step, cuid: 'stored' }] };
      expect(sent(stored)).toBeUndefined();
      expect(sent(asNewProgram(stored).draft)).toEqual({ type, cuid: 't' });
    },
  );

  it('reads the target of a stored step, and shows it to a member as the server does', () => {
    const target = { type: 'course', cuid: 't', slug: 'the-target', lesson: null } as const;
    const [step] = draft([managed('a', { type: 'course', target, course: { lessons: 8, done: 2, new_lessons: 0 } })]).steps;
    expect(step).toMatchObject({ target, lessons: 8 });
    expect(previewOf({ ...EMPTY_DRAFT, steps: [{ ...(step as EditStep), stage: 'first' }] }, null).stages?.[0]?.steps[0]).toMatchObject({
      type: 'course',
      target,
      course: { lessons: 8, done: 0 },
    });
  });

  it.each<[string, Partial<EditStep>, boolean]>([
    ['an event with a replay', { event }, false],
    ['an event over without a replay', { event: { ...event, has_replay: false, replay: 'absent' } }, true],
    ['an event whose replay is made again', { event: { ...event, has_replay: false, replay: 'again' } }, false],
    ['a cancelled event', { event: { ...event, state: 'cancelled' } }, true],
    ['a course with lessons', { lessons: 1 }, false],
    ['a course without a lesson', { lessons: 0 }, true],
  ])('%s: nobody can do it now, or somebody can', (_what, changes, holds) => {
    const step = { ...newStep(PAGE), stage: 'first', ...changes };
    expect(isOnHold(step)).toBe(holds);
    expect(numbersOf([step, newStep(PAGE)])).toEqual(holds ? [null, 1] : [1, 2]);
    const preview = previewOf({ ...EMPTY_DRAFT, steps: [step] }, null);
    expect(preview.counts.steps).toBe(holds ? 0 : 1);
    expect(preview.stages?.[0]?.steps[0]?.counts).toBe(holds ? false : undefined);
  });

  it.each([
    ['a planned replay', { event: { ...event, replay: 'planned' as const } }, 'Members do not wait for it, until it has a replay.'],
    ['no promise', { event: { ...event, replay: 'absent' as const } }, 'Members do not wait for it, until it has a replay.'],
    ['no replay comes', { event: { ...event, replay: 'unavailable' as const } }, 'Members do not wait for it.'],
    ['cancelled', { event: { ...event, state: 'cancelled' as const, replay: 'absent' as const } }, 'Members do not wait for it.'],
    ['a draft', { event: { ...event, state: 'draft' as const } }, 'The event is a draft. Members do not see the step.'],
    ['a course without a lesson', { lessons: 0 }, 'The course has no lesson yet. Members do not wait for it.'],
  ])('says to the person who writes the program why a step is on hold: %s', (_what, changes, words) => {
    expect(holdText({ ...newStep(PAGE), ...changes })).toBe(words);
  });

  it('leaves an event that is a draft out of the view of a member, and keeps its row without a number', () => {
    const draftEvent = { ...newStep(PAGE), stage: 'first', event: { ...event, state: 'draft' as const } };
    const page = { ...newStep(PAGE), stage: 'first' };
    expect(isOnHold(draftEvent)).toBe(true);
    expect(numbersOf([draftEvent, page])).toEqual([null, 1]);
    const preview = previewOf({ ...EMPTY_DRAFT, steps: [draftEvent, page] }, null);
    expect(preview.counts.steps).toBe(1);
    expect(preview.stages?.[0]?.steps.map((step) => step.cuid)).toEqual([page.key]);
    expect(previewOf({ ...EMPTY_DRAFT, steps: [draftEvent] }, null).stages).toEqual([]);
  });

  it('starts, in the view of a member, with what they can do now: not with an event to come', () => {
    const coming = { ...event, starts_at: new Date(Date.now() + 3_600_000), ends_at: new Date(Date.now() + 7_200_000) };
    const [first, second] = [
      { ...newStep(PAGE), stage: 'first', event: coming },
      { ...newStep(PAGE), stage: 'first' },
    ] as const;
    const preview = previewOf({ ...EMPTY_DRAFT, steps: [first, second] }, null);
    expect(preview.counts.steps).toBe(2);
    expect(preview.progress?.next_step).toBe(second.key);
  });
});
