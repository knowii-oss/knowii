import { describe, expect, it } from 'vitest';
import type { Program, ProgramStep, ProgramTarget } from '@knowii/common';
import { closedStepOf, programOf, programStepOf } from '@/test-utils/programs';
import type { EditStep, PathAction, PathState } from './path-editor';
import {
  afterSave,
  changedParts,
  differences,
  draftOf,
  EMPTY_DRAFT,
  inputOf,
  mergeMine,
  missingOf,
  nameOf,
  newStep,
  numbersOf,
  pathOf,
  pathReducer,
  previewOf,
  refusedSteps,
  stepErrorOf,
  titleOf,
  webAddressIn,
} from './path-editor';

const LINK = { type: 'link', url: 'https://example.com/video' } as const;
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
const abc = () => pathOf(draft([managed('a'), managed('b'), managed('c')]).steps);

describe('the changes of the path', () => {
  it.each<[string, PathAction, string, string]>([
    ['a move to the end', { do: 'place', key: 'a', to: 2 }, 'bca', 'Now step 3 of 3, after: Step c'],
    ['a move to the start', { do: 'place', key: 'c', to: 0 }, 'cab', 'Now step 1 of 3, the first'],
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
    const added = run(abc(), { do: 'add', steps: [newStep(PAGE), newStep({ ...LINK, title: 'The video' })] });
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
      { do: 'place', key: 'a', to: 2 },
      { do: 'edit', key: 'a', changes: { ownTitle: 'Start here' } },
      { do: 'undo' },
    );
    expect(keys(state)).toBe('abc');
    expect(state.steps[0]?.ownTitle).toBe('Start here');
  });

  it.each<PathAction>([
    { do: 'place', key: 'a', to: -1 },
    { do: 'place', key: 'a', to: 0 },
    { do: 'place', key: 'c', to: 3 },
    { do: 'remove', key: 'x' },
    { do: 'add', steps: [] },
    { do: 'undo' },
  ])('changes nothing: %o', (action) => {
    const state = abc();
    expect(pathReducer(state, action)).toBe(state);
  });

  it('numbers the required steps only, and says the place of an optional step without a number', () => {
    const { steps } = draft([managed('a'), managed('b', { required: false }), managed('c', { gone: true, can_open: false }), managed('d')]);
    expect(numbersOf(steps)).toEqual([1, null, null, 2]);
    expect(run(pathOf(steps), { do: 'place', key: 'b', to: 0 }).message).toBe('Now the first');
  });
});

describe('the words of a step', () => {
  it('keeps the direction of a title of another script in a sentence', () => {
    const [step] = pathOf(draftOf(programOf([programStepOf('a', { own_title: 'ملاحظات', title: 'ملاحظات' })])).steps).steps;
    expect(nameOf(step as EditStep)).toBe('\u2068ملاحظات\u2069');
    expect(titleOf(step as EditStep)).toBe('ملاحظات');
  });

  it('says nothing of a step that the person cannot open', () => {
    const [silent, named, gone] = draft([
      closed('x'),
      closed('y', { own_title: 'Read the guide', title: 'Read the guide' }),
      closed('z', { gone: true }),
    ]).steps as [EditStep, EditStep, EditStep];
    expect([silent, named, gone].map(titleOf)).toEqual(['A step that you cannot open', 'Read the guide', 'A step without a page']);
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
    const { steps } = draft([managed('a'), managed('b'), managed('c')]);
    const errors = {
      'stages.0.steps.1.target': ['You cannot add this page'],
      'stages.0.steps.2.minutes': ['Too long'],
      stages: ['x'],
      title: ['y'],
    };
    expect([...refusedSteps(errors, steps)]).toEqual([
      ['b', { field: 'url', text: 'You cannot add this page' }],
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
    expect(inputOf({ ...before, words }, parts, 's1')).toEqual({ title: 'Notes', outcome: null });
    expect(changedParts(before, { ...before, words: { ...before.words, title: `${before.words.title} ` } })).toEqual([]);
  });

  it('names no page for a stored step, and gives nothing away of a closed one', () => {
    const { words, steps } = draft([
      managed('a', { own_title: 'Mine' }),
      closed('b', { minutes: 5 }),
      managed('c', { type: 'link', target: LINK, own_title: 'The video', target_title: null }),
    ]);
    const added = [...steps, { ...newStep(PAGE), required: false, onlyIf: ' On a tablet ' }];
    expect(inputOf({ words, steps: added }, ['steps'], 's1')).toEqual({
      stages: [
        {
          cuid: 's1',
          steps: [
            { cuid: 'a', title: 'Mine', minutes: 10, required: true, only_if: null },
            { cuid: 'b', title: null, minutes: 5, required: true, only_if: null },
            { cuid: 'c', target: LINK, title: 'The video', minutes: 10, required: true, only_if: null },
            { target: { type: 'page', cuid: 'pg' }, title: null, minutes: 4, required: false, only_if: 'On a tablet' },
          ],
        },
      ],
    });
    expect(inputOf({ words, steps: [] }, ['steps'], undefined)).toEqual({ stages: [{ steps: [] }] });
  });
});

describe('after a save', () => {
  const one = newStep(PAGE);
  const two = newStep({ ...LINK, title: 'The video' });
  const sent = { words: { ...EMPTY_DRAFT.words, title: 'Notes ' }, steps: [one, two] };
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
  });

  it('keeps what the person wrote, moved and added while the save ran', () => {
    const third = newStep({ ...PAGE, cuid: 'other', title: 'Another page' });
    const meanwhile = { words: { ...sent.words, outcome: 'ten notes' }, steps: [{ ...two, ownTitle: 'A film' }, one, third] };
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

describe('what is missing before the members see the program', () => {
  it('has the lines of the server, each with the place to go to', () => {
    expect(missingOf(EMPTY_DRAFT)).toEqual([
      { text: 'Write a title.', at: 'title' },
      { text: 'Write the outcome.', at: 'outcome' },
      { text: 'Add a step.', at: 'steps' },
    ]);
    expect(missingOf(draft([managed('a')]))).toEqual([]);
    expect(missingOf(draft([managed('a', { required: false }), closed('b', { gone: true, required: false })]))).toEqual([
      { text: 'Choose at least one required step.', at: 'a' },
      { text: '1 step lost its page.', at: 'b', onlyToPublish: true },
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
    expect(previewOf(draft([managed('a', { minutes: null })]), null).counts.minutes).toBeNull();
    expect(previewOf(EMPTY_DRAFT, null).stages).toEqual([]);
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
      { what: 'The title', items: [{ text: 'Notes that last', before: 'Notes that work' }] },
      { what: 'The outcome', items: [{ text: 'Empty now', before: 'a small set of notes that you use each day' }] },
      // A step that this person cannot open says nothing here too
      { what: '1 step added', items: [{ text: 'A step that you cannot open' }] },
      { what: '1 step removed', items: [{ text: 'A step that you cannot open' }] },
      {
        what: '2 steps changed',
        items: [
          { text: 'Step b, minutes: 20', before: '10' },
          { text: 'Start here', before: 'Step a' },
        ],
      },
      { what: 'The order of the steps', items: [] },
    ]);
    expect(differences(before, before)).toEqual([]);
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
    expect(inputOf(merged, ['steps'], 's1').stages?.[0]?.steps[0]).toEqual({
      target: { type: 'page', cuid: 'page-a' },
      title: 'Mine',
      minutes: 10,
      required: true,
      only_if: null,
    });
  });
});
