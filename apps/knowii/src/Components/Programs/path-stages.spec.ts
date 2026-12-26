import { describe, expect, it } from 'vitest';
import type { Program, ProgramStage, ProgramStep } from '@knowii/common';
import { MAX_LENGTH_PROGRAM_STAGE_RESULT, MAX_LENGTH_PROGRAM_STAGE_TITLE, MAX_STAGES_PER_PROGRAM } from '@knowii/common';
import { closedStepOf, programStageOf, programStepOf, stagedOf } from '@/test-utils/programs';
import type { EditStage, PathAction, PathState, ProgramDraft } from './path-editor';
import {
  afterSave,
  asNewProgram,
  changedParts,
  differences,
  draftOf,
  EMPTY_DRAFT,
  inputOf,
  longStageWords,
  mergeMine,
  missingOf,
  newStep,
  onRowsOf,
  pathOf,
  pathReducer,
  previewOf,
  refusedStageWords,
  refusedSteps,
  stageCounts,
  undoneSteps,
  yoursOf,
} from './path-editor';
import bodies from './editor-bodies.json';

/*
 * The changes of a path with several stages (#1865)
 */
const managed = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep =>
  programStepOf(cuid, { own_title: null, target_title: `Step ${cuid}`, gone: false, ...changes });
const closed = (cuid: string, changes: Partial<ProgramStep> = {}): ProgramStep =>
  closedStepOf(cuid, { own_title: null, target_title: null, gone: false, ...changes });
const stageOf = (cuid: string, title: string, steps: ProgramStep[], changes: Partial<ProgramStage> = {}): ProgramStage =>
  programStageOf(cuid, steps, { title, result: `Result of ${cuid}`, ...changes });

const collect = stageOf('s1', 'Collect', [managed('a'), managed('b')]);
const connect = stageOf('s2', 'Connect', [managed('c')]);
const share = stageOf('s3', 'Share', [managed('d'), managed('e')]);
const three = (changes: Partial<Program> = {}) => draftOf(stagedOf([collect, connect, share], changes));

const run = (state: PathState, ...actions: PathAction[]) => actions.reduce(pathReducer, state);
const start = () => pathOf(three());
/** "s1:ab s2:c s3:de" */
const lines = ({ stages, steps }: { stages: EditStage[]; steps: ProgramDraft['steps'] }) =>
  stages
    .map(
      (stage) =>
        `${stage.key}:${steps
          .filter((step) => step.stage === stage.key)
          .map((step) => step.key)
          .join('')}`,
    )
    .join(' ');
const order = ({ steps }: { steps: ProgramDraft['steps'] }) => steps.map((step) => step.key).join('');
const plain = (text: string) => text.replace(/[\u2066-\u2069]/g, '');
const fresh = (key = 'n'): EditStage => ({ key, title: '', text: '', result: '' });

describe('the changes of a path with several stages', () => {
  it.each<[string, PathAction, string, string]>([
    ['a step up in its stage', { do: 'move', key: 'b', by: 'up' }, 's1:ba s2:c s3:de', 'Now step 1 of 5, the first, in stage 1, Collect'],
    [
      'the last step of a stage down: it goes into the next one, as its first',
      { do: 'move', key: 'b', by: 'down' },
      's1:a s2:bc s3:de',
      'Now step 2 of 5, the first, in stage 2, Connect',
    ],
    [
      'the first step of a stage up: it goes into the one before, as its last',
      { do: 'move', key: 'd', by: 'up' },
      's1:ab s2:cd s3:e',
      'Now step 4 of 5, after: Step c, in stage 2, Connect',
    ],
    [
      'a step to the end of another stage',
      { do: 'place', key: 'a', stage: 's3', at: 2 },
      's1:b s2:c s3:dea',
      'Now step 5 of 5, after: Step e, in stage 3, Share',
    ],
    [
      'a step to the middle of another stage',
      { do: 'place', key: 'a', stage: 's3', at: 1 },
      's1:b s2:c s3:dae',
      'Now step 4 of 5, after: Step d, in stage 3, Share',
    ],
    [
      'a step at the end of a stage',
      { do: 'add', steps: [{ ...newStepOf('x') }], stage: 's1' },
      's1:abx s2:c s3:de',
      '1 step added to stage 1, Collect',
    ],
    ['a stage up', { do: 'move stage', stage: 's3', by: 'up' }, 's1:ab s3:de s2:c', 'Now stage 2, Share'],
    ['a stage down', { do: 'move stage', stage: 's1', by: 'down' }, 's2:c s1:ab s3:de', 'Now stage 2, Collect'],
    ['a new stage at the end', { do: 'add stage', stage: fresh() }, 's1:ab s2:c s3:de n:', 'Stage 4 added'],
    [
      'a new stage from a step on: the ones after it go with it',
      { do: 'split', key: 'b', stage: fresh() },
      's1:a n:b s2:c s3:de',
      'Stage 2 begins here, with 1 step',
    ],
    [
      'a stage goes, and its steps go to the end of the one before',
      { do: 'remove stage', stage: 's2', keeps: true },
      's1:abc s3:de',
      'Removed: stage 2, Connect',
    ],
    [
      'the first stage goes, and its steps go to the start of the one after',
      { do: 'remove stage', stage: 's1', keeps: true },
      's2:abc s3:de',
      'Removed: stage 1, Collect',
    ],
    ['a stage goes with its steps', { do: 'remove stage', stage: 's3', keeps: false }, 's1:ab s2:c', 'Removed: stage 3, Share'],
    [
      'another target keeps its stage',
      { do: 'replace', key: 'c', step: newStepOf('y') },
      's1:ab s2:y s3:de',
      'Now this step is: The guide',
    ],
  ])('%s, and its undo', (_what, action, after, message) => {
    const state = run(start(), action);
    expect(lines(state)).toBe(after);
    // The numbers of the page follow the order of the stages
    expect(order(state)).toBe(after.replace(/\w+:| /g, ''));
    expect(plain(state.message)).toBe(message);
    const back = run(state, { do: 'undo' });
    expect(lines(back)).toBe('s1:ab s2:c s3:de');
    expect(order(back)).toBe('abcde');
    expect(back.history).toEqual([]);
  });

  it('says "the stage" for one without a title', () => {
    const state = run(start(), { do: 'add stage', stage: fresh() }, { do: 'move stage', stage: 'n', by: 'up' });
    expect(state.message).toBe('Now stage 3');
    expect(state.history.at(-1)?.text).toBe('moving the stage');
  });

  it.each<[string, PathAction]>([
    ['the first step up', { do: 'move', key: 'a', by: 'up' }],
    ['the last step down', { do: 'move', key: 'e', by: 'down' }],
    ['the first stage up', { do: 'move stage', stage: 's1', by: 'up' }],
    ['the last stage down', { do: 'move stage', stage: 's3', by: 'down' }],
    ['a stage that is not there', { do: 'remove stage', stage: 'x', keeps: false }],
    ['a step in its own place', { do: 'place', key: 'd', stage: 's3', at: 0 }],
  ])('changes nothing: %s', (_what, action) => {
    const state = start();
    expect(pathReducer(state, action)).toBe(state);
  });

  it('has as many stages as the server takes', () => {
    const stages = Array.from({ length: MAX_STAGES_PER_PROGRAM - 1 }, (_, at) => fresh(`n${at}`));
    const almost = pathOf({
      stages,
      steps: [
        { ...newStepOf('x'), stage: 'n0' },
        { ...newStepOf('y'), stage: 'n0' },
      ],
    });
    const full = run(almost, { do: 'add stage', stage: fresh('last') });
    expect(full.stages).toHaveLength(MAX_STAGES_PER_PROGRAM);
    expect(run(full, { do: 'add stage', stage: fresh('more') })).toBe(full);
    expect(run(full, { do: 'split', key: 'y', stage: fresh('more') })).toBe(full);
  });

  it('keeps the words that were written since, when a change is taken back', () => {
    const state = run(
      start(),
      { do: 'move stage', stage: 's3', by: 'up' },
      { do: 'edit stage', stage: 's3', changes: { title: 'Give' } },
      { do: 'edit', key: 'a', changes: { ownTitle: 'Begin' } },
      { do: 'undo' },
    );
    expect(lines(state)).toBe('s1:ab s2:c s3:de');
    expect(state.stages[2]?.title).toBe('Give');
    expect(state.steps[0]?.ownTitle).toBe('Begin');
  });

  it('counts each stage as a member reads it', () => {
    const { steps } = draftOf(
      stagedOf([
        collect,
        stageOf('s2', 'Connect', [managed('c', { minutes: null }), managed('o', { required: false }), closed('g', { gone: true })]),
      ]),
    );
    expect(stageCounts(steps, 's1')).toEqual({ steps: 2, minutes: 20 });
    expect(stageCounts(steps, 's2')).toEqual({ steps: 1, minutes: null });
    expect(stageCounts(steps, 'x')).toEqual({ steps: 0, minutes: null });
  });
});

function newStepOf(key: string) {
  const page = {
    type: 'page',
    cuid: `t-${key}`,
    slug: 'guide',
    title: 'The guide',
    minutes: 4,
    space: { cuid: 's', slug: 's', name: 'S' },
  } as const;
  return { ...newStep(page), key };
}

describe('the body of a save with several stages', () => {
  it('sends every stage with its words and its own steps', () => {
    const before = three();
    const path = run(pathOf(before), { do: 'split', key: 'b', stage: { ...fresh(), title: ' Look ', result: '' } });
    const input = inputOf({ ...before, ...path }, ['steps']);
    expect(input.stages?.map(({ steps, ...words }) => [words, steps.map((step) => step.cuid)])).toEqual([
      [{ cuid: 's1', title: 'Collect', text: null, result: 'Result of s1' }, ['a']],
      [{ title: 'Look', text: null, result: null }, ['b']],
      [{ cuid: 's2', title: 'Connect', text: null, result: 'Result of s2' }, ['c']],
      [{ cuid: 's3', title: 'Share', text: null, result: 'Result of s3' }, ['d', 'e']],
    ]);
  });

  it.each<[string, PathAction]>([
    ['a word of a stage', { do: 'edit stage', stage: 's2', changes: { result: 'Other' } }],
    ['a step in another stage, at the same place of the path', { do: 'move', key: 'b', by: 'down' }],
    ['the order of the stages', { do: 'move stage', stage: 's1', by: 'down' }],
    ['a stage without a step', { do: 'add stage', stage: fresh() }],
  ])('is needed after a change of %s', (_what, action) => {
    const before = three();
    expect(changedParts(before, { ...before, ...run(pathOf(before), action) })).toEqual(['steps']);
  });

  it('is not needed for the title of the only stage, which the server does not keep', () => {
    const before = draftOf(stagedOf([{ ...collect, title: null }]));
    const typed = (changes: Partial<EditStage>) => ({ ...before, stages: before.stages.map((stage) => ({ ...stage, ...changes })) });
    expect(changedParts(before, typed({ title: 'Collect' }))).toEqual([]);
    expect(changedParts(before, typed({ text: 'Bring two notes' }))).toEqual(['steps']);
  });
});

describe('after a save with several stages', () => {
  it('gives the new stage its cuid and keeps its key, with the words that were written meanwhile', () => {
    const before = three();
    const sent = { ...before, ...run(pathOf(before), { do: 'split', key: 'b', stage: { ...fresh(), title: 'Look' } }) };
    const answer = draftOf(
      stagedOf([stageOf('s1', 'Collect', [managed('a')]), stageOf('made', 'Look', [managed('b')], { result: null }), connect, share]),
    );
    const meanwhile = {
      ...sent,
      ...run(pathOf(sent), { do: 'edit stage', stage: 'n', changes: { result: 'Ten links' } }, { do: 'move', key: 'b', by: 'down' }),
    };
    const { saved, now } = afterSave(sent, meanwhile, answer);
    expect(saved.stages[1]).toEqual({ key: 'n', cuid: 'made', title: 'Look', text: '', result: '' });
    expect(lines(saved)).toBe('s1:a n:b s2:c s3:de');
    expect(now.stages[1]).toEqual({ key: 'n', cuid: 'made', title: 'Look', text: '', result: 'Ten links' });
    // Where the person put it while the save ran
    expect(lines(now)).toBe('s1:a n: s2:bc s3:de');
    expect(changedParts(saved, now)).toEqual(['steps']);
    expect(changedParts(saved, afterSave(sent, sent, answer).now)).toEqual([]);
  });

  it('takes back a delete that was saved: the stage comes back as a new one, with the steps that stayed', () => {
    const before = three();
    const sent = { ...before, ...run(pathOf(before), { do: 'remove stage', stage: 's2', keeps: true }) };
    const answer = draftOf(stagedOf([stageOf('s1', 'Collect', [managed('a'), managed('b'), managed('c')]), share]));
    const next = afterSave(sent, sent, answer);
    const state = run(run(pathOf(before), { do: 'remove stage', stage: 's2', keeps: true }), {
      do: 'saved',
      path: next.now,
      stored: next.saved,
    });
    const back = run(state, { do: 'undo' });
    expect(lines(back)).toBe('s1:ab s2:c s3:de');
    expect(back.stages.map((stage) => stage.cuid)).toEqual(['s1', undefined, 's3']);
    // The step has its row still, so what members did in it stays
    expect(back.steps.map((step) => step.cuid)).toEqual(['a', 'b', 'c', 'd', 'e']);
  });

  it('keeps the steps in the order of their stages, also a step that goes to the end of a stage before the last', () => {
    expect(order(run(start(), { do: 'place', key: 'd', stage: 's1', at: 2 }))).toBe('abdce');
  });

  it('takes back a move into the stage beside after a save: the order of the row is the same, the stage is not', () => {
    const before = three();
    const moved = run(pathOf(before), { do: 'move', key: 'b', by: 'down' });
    const sent = { ...before, ...moved };
    const next = afterSave(
      sent,
      sent,
      draftOf(stagedOf([{ ...collect, steps: [managed('a')] }, { ...connect, steps: [managed('b'), managed('c')] }, share])),
    );
    const saved = run(moved, { do: 'saved', path: next.now, stored: next.saved });
    expect(lines(saved)).toBe('s1:a s2:bc s3:de');
    expect(lines(run(saved, { do: 'undo' }))).toBe('s1:ab s2:c s3:de');
  });

  it('gives the only stage its title back with the other one', () => {
    const before = draftOf(stagedOf([collect, connect]));
    const removed = run(pathOf(before), { do: 'remove stage', stage: 's2', keeps: true });
    const answer = draftOf(stagedOf([stageOf('s1', 'Collect', [managed('a'), managed('b'), managed('c')], { title: null })]));
    const next = afterSave({ ...before, ...removed }, { ...before, ...removed }, answer);
    const back = run(removed, { do: 'saved', path: next.now, stored: next.saved }, { do: 'undo' });
    expect(back.stages.map((stage) => stage.title)).toEqual(['Collect', 'Connect']);
  });
});

describe('a path that goes back to one stage', () => {
  it.each([true, false])('sends no title for it (the steps stay: %s), and the undo has the title again', (keeps) => {
    const before = draftOf(stagedOf([collect, connect]));
    const gone = run(pathOf(before), { do: 'remove stage', stage: 's2', keeps });
    expect(gone.stages).toHaveLength(1);
    expect(inputOf({ ...before, ...gone }, ['steps']).stages?.map((stage) => stage.title)).toEqual([null]);
    expect(inputOf({ ...before, ...run(gone, { do: 'undo' }) }, ['steps']).stages?.map((stage) => stage.title)).toEqual([
      'Collect',
      'Connect',
    ]);
  });

  it('sends no title for the only stage of a new program made from it', () => {
    const before = three();
    const one = { ...before, stages: before.stages.slice(0, 1), steps: before.steps.slice(0, 1) };
    expect(inputOf(asNewProgram(one).draft, ['steps']).stages?.[0]?.title).toBeNull();
  });

  it('is not a changed title for the other person: only the stage that went is a change', () => {
    const before = draftOf(stagedOf([collect, connect]));
    const theirs = draftOf(stagedOf([{ ...collect, title: null, steps: [managed('a'), managed('b'), managed('c')] }]));
    const what = differences(before, theirs).map((line) => line.what);
    expect(what).toContain('1 stage removed');
    expect(what).not.toContain('1 stage changed');
  });
});

/*
 * The bodies of the editor, as the server gets them: ProgramStagesTest.php sends the same file
 */
describe('the body of a save', () => {
  const link = (cuid: string, title: string) =>
    managed(cuid, {
      type: 'link',
      title,
      own_title: title,
      target_title: null,
      target: { type: 'link', url: `https://example.com/${title}` },
    });
  const [one, two] = [link('stepaaaaaaaaaaaaaaaaaaaa', 'One'), link('stepbbbbbbbbbbbbbbbbbbbb', 'Two')];
  const [first, second] = [
    stageOf('stageaaaaaaaaaaaaaaaaaaa', 'Collect', [one], { result: 'Ten notes' }),
    stageOf('stagebbbbbbbbbbbbbbbbbbb', 'Connect', [two], { result: 'Five links' }),
  ];
  const body = (draft: ProgramDraft) => JSON.parse(JSON.stringify(inputOf(draft, ['steps']))) as unknown;
  const both = draftOf(stagedOf([first, second]));

  it.each<[keyof typeof bodies, ProgramDraft]>([
    ['one stage', draftOf(stagedOf([{ ...first, title: null, steps: [one, two] }]))],
    ['two stages', both],
    ['two stages that became one', { ...both, ...run(pathOf(both), { do: 'remove stage', stage: second.cuid, keeps: true }) }],
    [
      'one stage that became two',
      {
        ...both,
        ...run(
          pathOf(draftOf(stagedOf([{ ...first, title: null, steps: [one, two] }]))),
          { do: 'split', key: two.cuid, stage: { ...fresh(), title: 'Connect', result: 'Five links' } },
          { do: 'edit stage', stage: first.cuid, changes: { title: 'Collect' } },
        ),
      },
    ],
  ])('%s', (name, draft) => {
    expect(body(draft)).toEqual(bodies[name]);
  });
});

describe('a draft with several stages that the tab kept', () => {
  it('has its stages, each with its steps, under keys that are free in this page', () => {
    const before = three();
    const kept = { ...before, ...run(pathOf(before), { do: 'split', key: 'b', stage: fresh() }) };
    const again = onRowsOf(kept, before);
    expect(again.stages.map((stage) => stage.cuid)).toEqual(['s1', undefined, 's2', 's3']);
    const made = again.stages[1]?.key;
    expect(made).not.toBe('n');
    expect(again.steps.map((step) => step.stage)).toEqual(['s1', made, 's2', 's3', 's3']);
    // The first stage of a program that was never saved is the same one after a reload
    expect(onRowsOf(EMPTY_DRAFT, EMPTY_DRAFT).stages).toEqual(EMPTY_DRAFT.stages);
  });

  it('is a new program without a row of the old one', () => {
    const { draft } = asNewProgram(three());
    expect(draft.stages.every((stage) => !('cuid' in stage))).toBe(true);
    expect(lines(draft)).toBe('s1:ab s2:c s3:de');
  });
});

describe('what is missing in a stage before the members see the program', () => {
  it('has the lines of the server, each at its field, its step or its "Add steps"', () => {
    const draft = draftOf(
      stagedOf([
        stageOf('s1', 'Collect', [managed('a', { required: false })], { result: null }),
        stageOf('s2', 'Connect', [managed('c')]),
        stageOf('s3', '', [], { title: null }),
      ]),
    );
    expect(missingOf(draft)).toEqual([
      { text: 'Write the result of stage 1.', at: 'stage-result-s1' },
      { text: 'Choose a required step in stage 1.', at: 'a' },
      { text: 'Write the title of stage 3.', at: 'stage-title-s3' },
      { text: 'Add a step to stage 3, or delete it.', at: 'add steps to s3' },
    ]);
  });

  it('asks nothing about the words of the only stage: no member reads its title or its result', () => {
    expect(missingOf(draftOf(stagedOf([{ ...collect, title: null, result: null }])))).toEqual([]);
  });

  it('finds the words that the server would refuse, and gives its refusals to their fields', () => {
    const stages: EditStage[] = [
      { ...fresh('one'), title: '🌱'.repeat(MAX_LENGTH_PROGRAM_STAGE_TITLE), result: 'a'.repeat(MAX_LENGTH_PROGRAM_STAGE_RESULT + 1) },
      { ...fresh('two'), title: 'a'.repeat(MAX_LENGTH_PROGRAM_STAGE_TITLE + 1) },
    ];
    expect([...longStageWords(stages)]).toEqual([
      ['stage-result-one', 'This text is too long.'],
      ['stage-title-two', 'This text is too long.'],
    ]);
    const errors = { 'stages.1.result': ['Not this one'], 'stages.0.steps.0.title': ['x'], 'stages.7.title': ['y'], stages: ['z'] };
    expect([...refusedStageWords(errors, stages)]).toEqual([['stage-result-two', 'Not this one']]);
  });

  it('gives the refusals of the steps to the steps of the right stage', () => {
    expect([...refusedSteps({ 'stages.2.steps.1.minutes': ['Too long'] }, three())]).toEqual([
      ['e', { field: 'minutes', text: 'Too long' }],
    ]);
  });
});

describe('the program with stages as a member sees it before the save', () => {
  it('has the numbers of each stage, a name for one without a title, and no stage without a step to show', () => {
    const preview = previewOf(
      draftOf(
        stagedOf([
          stageOf('s1', 'Collect', [managed('a'), managed('o', { required: false })], { text: 'Two notes' }),
          stageOf('s2', '', [managed('c', { minutes: null })], { title: null, result: null }),
          stageOf('s3', 'Empty', [closed('g', { gone: true })]),
        ]),
      ),
      null,
    );
    expect(preview.stages?.map(({ steps, ...stage }) => [stage, steps.length])).toEqual([
      [
        {
          cuid: 's1',
          title: 'Collect',
          text: 'Two notes',
          result: 'Result of s1',
          counts: { steps: 1, minutes: 10, done: 0 },
          has_result: false,
        },
        2,
      ],
      [{ cuid: 's2', title: 'Stage 2', text: null, result: null, counts: { steps: 1, minutes: null, done: 0 }, has_result: false }, 1],
    ]);
    expect(preview.counts).toEqual({ stages: 2, steps: 2, minutes: null, closed: 0 });
  });

  it('has no title for the only stage', () => {
    expect(previewOf(draftOf(stagedOf([collect])), null).stages?.[0]?.title).toBeNull();
  });
});

describe('two managers and the stages', () => {
  const before = three();
  const changedBy = (...actions: PathAction[]): ProgramDraft => ({ ...before, ...run(pathOf(before), ...actions) });
  const whatOf = (now: ProgramDraft) => differences(before, now).map(({ what, items }) => [what, items.map((item) => plain(item.text))]);

  it.each<[string, PathAction, [string, string[]][]]>([
    ['a new stage', { do: 'add stage', stage: { ...fresh(), title: 'Look' } }, [['1 stage added', ['Look']]]],
    ['a new stage without a title', { do: 'add stage', stage: fresh() }, [['1 stage added', ['Stage 4']]]],
    ['a stage that went, with its steps kept', { do: 'remove stage', stage: 's2', keeps: true }, [['1 stage removed', ['Connect']]]],
    [
      'a stage that went with its steps',
      { do: 'remove stage', stage: 's2', keeps: false },
      [
        ['1 stage removed', ['Connect']],
        ['1 step removed', ['Step c']],
      ],
    ],
    ['the order of the stages', { do: 'move stage', stage: 's3', by: 'up' }, [['The order of the stages', []]]],
    [
      'the words of a stage',
      { do: 'edit stage', stage: 's2', changes: { title: 'Link', result: '' } },
      [['1 stage changed', ['Stage 2, title: Link', 'Stage 2, result: empty']]],
    ],
    [
      'a step that moved to another stage',
      { do: 'place', key: 'a', stage: 's3', at: 0 },
      [['1 step moved to another stage', ['Step a, now in stage 3, Share']]],
    ],
  ])('says what the other one changed: %s', (_what, action, expected) => {
    expect(whatOf(changedBy(action))).toEqual(expected);
  });

  it('has the words of the server before a change', () => {
    expect(differences(before, changedBy({ do: 'edit stage', stage: 's2', changes: { title: 'Link' } }))).toEqual([
      { part: 'steps', what: '1 stage changed', items: [{ text: 'Stage 2, title: Link', before: 'Connect' }] },
    ]);
  });

  it('says a change of the text of the only stage too: the members read it', () => {
    const one = draftOf(stagedOf([{ ...collect, title: null }]));
    const now = { ...one, stages: one.stages.map((stage) => ({ ...stage, title: 'Not kept', text: 'Bring two notes' })) };
    expect(differences(one, now)).toEqual([
      { part: 'steps', what: '1 stage changed', items: [{ text: 'Stage 1, text: Bring two notes', before: 'empty' }] },
    ]);
  });

  it('says what this person did', () => {
    expect(yoursOf('steps', before, changedBy({ do: 'move stage', stage: 's1', by: 'down' })).map(plain)).toEqual(['you moved a stage']);
    expect(yoursOf('steps', before, changedBy({ do: 'move', key: 'b', by: 'down' })).map(plain)).toEqual([
      '1 step moved to another stage: Step b, now in stage 2, Connect',
    ]);
  });

  it.each<[string, PathAction[], string[]]>([
    ['a stage', [{ do: 'add stage', stage: fresh() }], ['The stage that was added there goes.']],
    [
      'two stages',
      [
        { do: 'add stage', stage: fresh() },
        { do: 'add stage', stage: fresh('m') },
      ],
      ['The stages that were added there go.'],
    ],
    ['a delete', [{ do: 'remove stage', stage: 's2', keeps: true }], ['The stage that was removed there comes back.']],
    ['the words of a stage', [{ do: 'edit stage', stage: 's1', changes: { title: 'x' } }], ['What was changed in a stage there goes.']],
    ['a step in another stage', [{ do: 'move', key: 'b', by: 'down' }], ['The step that was moved to another stage there goes back.']],
    ['the order of the stages', [{ do: 'move stage', stage: 's1', by: 'down' }], ['The order of the stages there goes.']],
  ])('says what goes there when the version of this person replaces it: %s', (_what, there, expected) => {
    const mine = changedBy({ do: 'edit', key: 'e', changes: { ownTitle: 'Mine' } });
    expect(undoneSteps(before, mine, changedBy(...there))).toEqual(expected);
  });

  it('says no return of a stage that this person removed too', () => {
    const without: PathAction = { do: 'remove stage', stage: 's2', keeps: true };
    expect(undoneSteps(before, changedBy(without), changedBy(without))).toEqual([]);
  });

  it('brings a stage that the other one removed back as a new one, and loses no step of it', () => {
    const theirs = draftOf(stagedOf([stageOf('s1', 'Collect', [managed('a'), managed('b'), managed('c')]), share]));
    const mine = changedBy({ do: 'edit stage', stage: 's2', changes: { result: 'Mine' } });
    const { draft: merged, lost } = mergeMine(before, mine, theirs);
    expect(lost).toEqual([]);
    expect(merged.stages.map((stage) => [stage.cuid, stage.result])).toEqual([
      ['s1', 'Result of s1'],
      [undefined, 'Mine'],
      ['s3', 'Result of s3'],
    ]);
    // Its step is still there, in another stage: it keeps its row
    expect(merged.steps.map((step) => step.cuid)).toEqual(['a', 'b', 'c', 'd', 'e']);
    expect(lines(merged)).toBe('s1:ab s2:c s3:de');
  });

  it('keeps the stages of the other one when this person changed the words of the program only', () => {
    const theirs = changedBy({ do: 'add stage', stage: { ...fresh(), title: 'Look' } });
    const { draft: merged } = mergeMine(before, { ...before, words: { ...before.words, title: 'Mine' } }, theirs);
    expect(merged.stages).toBe(theirs.stages);
    expect(merged.words.title).toBe('Mine');
  });
});
