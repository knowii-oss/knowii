import type {
  LockedSpace,
  Program,
  ProgramInput,
  ProgramPageAccess,
  ProgramStageInput,
  ProgramStep,
  ProgramStepInput,
  ProgramStepTarget,
  ProgramStepType,
  ProgramTarget,
  ProgramTargetCourse,
  ProgramWayIn,
  ProgramWords,
} from '@knowii/common';
import {
  characterCount,
  isolate,
  MAX_LENGTH_PROGRAM_STAGE_RESULT,
  MAX_LENGTH_PROGRAM_STAGE_TEXT,
  MAX_LENGTH_PROGRAM_STAGE_TITLE,
  MAX_LENGTH_PROGRAM_STEP_ONLY_IF,
  MAX_LENGTH_PROGRAM_STEP_TITLE,
  MAX_PROGRAM_STEP_MINUTES,
  MAX_STAGES_PER_PROGRAM,
  MIN_LENGTH_PROGRAM_TITLE,
} from '@knowii/common';
import type { DoorDraft } from './program-door';
import type { NextDraft } from './program-next';
import { isSameNext, nextChanges, nextInput, nextOf } from './program-next';
import { DOOR_FOR_ALL, doorChanges, doorInput, doorOf, hasNobody, isSameDoor } from './program-door';
import { eventState, firstWayIn } from './program-steps';
import { countOf, PROGRAM_WORDS } from './program-words';
import { webAddressIn } from './web-address';

/**
 * A step while a person edits the program (#1863). The fields of a form are texts: an empty one is no value
 */
export interface EditStep {
  /**
   * The same for the whole life of the page, also when the first save gives the step its cuid
   */
  key: string;
  /**
   * The cuid of the server: a step without it is new
   */
  cuid?: string;
  /**
   * The key of its stage. The steps of a path are always in the order of its stages (#1865)
   */
  stage: string;
  type: ProgramStepType;
  /**
   * The course, the event, the resource or the space, when the person can open it (#1865)
   */
  target?: Exclude<ProgramStepTarget, { type: 'page' | 'link' }>;
  event?: ProgramStep['event'];
  resource_type?: ProgramStep['resource_type'];
  /**
   * The number of lessons of a course
   */
  lessons?: number;
  /**
   * The page, when the person can open it
   */
  page?: { cuid: string; slug: string; space: { cuid?: string | undefined; slug: string } };
  /**
   * The title of the target now. Null for a link, for a target that was deleted and for one that the person cannot open
   */
  pageTitle: string | null;
  url: string;
  ownTitle: string;
  minutes: string;
  /**
   * For a new step, the time that the target says, as the text of a page: null when it does not, as for a video
   */
  textMinutes?: number | null;
  required: boolean;
  onlyIf: string;
  canOpen: boolean;
  gone: boolean;
  /**
   * What a member without access gets of the target (#1881). It belongs to the target, not to the step: no save sends it. Nothing
   * for a step that this person cannot open
   */
  access?: ProgramPageAccess;
  /**
   * The space of a closed step, when its managers show it locked
   */
  lockedSpace?: LockedSpace;
}

/**
 * A stage while a person edits the program (#1865). A program has one at least, and its title shows from the second one
 */
export interface EditStage {
  key: string;
  cuid?: string;
  title: string;
  text: string;
  /**
   * What the person has at its end
   */
  result: string;
}

/**
 * Something that the community has: a whole course, or anything else that can be a step
 */
export type CommunityTarget = ProgramTarget | ({ type: 'course' } & ProgramTargetCourse);

/**
 * What the picker gives: something of the community, or a web address with its title
 */
export type PickedTarget = CommunityTarget | { type: 'link'; url: string; title: string };

/**
 * The words that stand for a step in a list, in a button and in a message. A step that this person cannot open gives nothing
 * of its target
 */
export const titleOf = (step: EditStep): string =>
  step.ownTitle.trim() ||
  step.pageTitle ||
  (step.gone ? 'A step without its target' : step.canOpen ? step.url || 'A link without a title' : 'A step that you cannot open');

/**
 * The title of a step in a sentence that is a plain string: an accessible name, the state in the bar. A title of another
 * script keeps its own direction
 */
export const nameOf = (step: EditStep): string => isolate(titleOf(step));

let made = 0;
const newKey = (): string => `new-${++made}`;

export function newStep(target: PickedTarget, words: Partial<Pick<EditStep, 'ownTitle' | 'required' | 'onlyIf'>> = {}): EditStep {
  const step = { key: newKey(), stage: '', required: true, onlyIf: '', canOpen: true, gone: false };
  if (target.type === 'link') {
    return { ...step, type: 'link', url: target.url, pageTitle: null, ownTitle: target.title, minutes: '', ...words };
  }
  return {
    ...step,
    type: target.type,
    ...whereIs(target),
    pageTitle: target.type === 'course' ? target.name : target.title,
    url: '',
    ownTitle: '',
    minutes: target.minutes === null ? '' : String(target.minutes),
    textMinutes: target.minutes,
    ...(target.page_access ? { access: target.page_access } : {}),
    ...words,
  };
}

/**
 * What a new step points at, and what its row says about it
 */
function whereIs(picked: CommunityTarget): Pick<EditStep, 'page' | 'target' | 'event' | 'resource_type' | 'lessons'> {
  const { type, cuid, slug } = picked;
  if (type === 'course') {
    return { target: { type, cuid, slug, lesson: null }, lessons: picked.lessons_count };
  }
  const { space, event, resource_type, space_type } = picked;
  switch (type) {
    case 'event':
      return { target: { type, cuid, slug, space }, ...(event ? { event } : {}) };
    case 'resource':
      return { target: { type, cuid, slug, space }, ...(resource_type ? { resource_type } : {}) };
    case 'space':
      return space_type ? { target: { type, cuid, slug, space_type } } : {};
    case 'lesson':
    case 'page':
      return { page: { cuid, slug, space } };
  }
}

const storedStep = (step: ProgramStep, stage: string): EditStep => ({
  key: step.cuid,
  cuid: step.cuid,
  stage,
  type: step.type,
  ...(step.target?.type === 'page' ? { page: { cuid: step.target.cuid, slug: step.target.slug, space: step.target.space } } : {}),
  ...(step.target && step.target.type !== 'page' && step.target.type !== 'link' ? { target: step.target } : {}),
  ...(step.event ? { event: step.event } : {}),
  ...(step.resource_type ? { resource_type: step.resource_type } : {}),
  ...(step.course ? { lessons: step.course.lessons } : {}),
  pageTitle: step.target_title ?? null,
  url: step.target?.type === 'link' ? step.target.url : '',
  ownTitle: step.own_title ?? '',
  minutes: step.minutes === null ? '' : String(step.minutes),
  required: step.required,
  onlyIf: step.only_if ?? '',
  canOpen: step.can_open,
  gone: step.gone === true,
  ...(step.page_access ? { access: step.page_access } : {}),
  ...(step.locked_space ? { lockedSpace: step.locked_space } : {}),
});

/**
 * The stages with their steps
 */
export interface EditPath {
  /**
   * One at least
   */
  stages: EditStage[];
  steps: EditStep[];
}

/**
 * A version of the program: its words, its path and who can start it
 */
export interface ProgramDraft extends EditPath {
  words: ProgramWords;
  door: DoorDraft;
  next: NextDraft;
}

export const newStage = (): EditStage => ({ key: newKey(), title: '', text: '', result: '' });

/**
 * The stage of a program that has none on the server yet: the first save of a step makes it
 */
const FIRST_STAGE: EditStage = { key: 'first', title: '', text: '', result: '' };

export const EMPTY_DRAFT: ProgramDraft = {
  words: { title: '', emoji: '', outcome: '', description: '', start_here_for: '' },
  door: DOOR_FOR_ALL,
  next: [],
  stages: [FIRST_STAGE],
  steps: [],
};

export const draftOf = (program: Program): ProgramDraft => {
  const { title, emoji, outcome, description, start_here_for, stages = [] } = program;
  return {
    words: { title, emoji, outcome: outcome ?? '', description: description ?? '', start_here_for: start_here_for ?? '' },
    door: doorOf(program),
    next: nextOf(program),
    stages:
      stages.length === 0
        ? [FIRST_STAGE]
        : stages.map(({ cuid, title, text, result }) => ({ key: cuid, cuid, title: title ?? '', text: text ?? '', result: result ?? '' })),
    steps: stages.flatMap((stage) => stage.steps.map((step) => storedStep(step, stage.cuid))),
  };
};

/**
 * In the order of the page
 */
export const WORDS = ['title', 'emoji', 'outcome', 'description', 'start_here_for'] as const satisfies (keyof ProgramWords)[];

export const isWord = (place: string): place is keyof ProgramWords => (WORDS as readonly string[]).includes(place);

/**
 * The fields of a step that the person writes, as the server stores them
 */
const contentOf = (step: EditStep) => ({
  ownTitle: step.ownTitle.trim(),
  minutes: step.minutes === '' ? '' : String(Number(step.minutes)),
  required: step.required,
  onlyIf: step.required ? '' : step.onlyIf.trim(),
  url: step.url.trim(),
});

const isSameContent = (one: EditStep, other: EditStep): boolean => JSON.stringify(contentOf(one)) === JSON.stringify(contentOf(other));

/**
 * What says that two rows of two versions are the same one
 */
const idOf = (row: { cuid?: string; key: string }): string => row.cuid ?? row.key;

const STAGE_WORDS = ['title', 'text', 'result'] as const;

export type StageWord = (typeof STAGE_WORDS)[number];

const isSameWord = (one: EditStage, other: EditStage, word: StageWord): boolean => one[word].trim() === other[word].trim();

/**
 * The words of a stage that differ. The only stage has no title: the one that it had is not a change that a person made
 */
const changedWords = (was: EditStage, other: EditPath, now: EditStage): StageWord[] =>
  STAGE_WORDS.filter((word) => !(word === 'title' && other.stages.length === 1) && !isSameWord(was, now, word));

/**
 * Whether two paths are the same path: the same stages and the same steps with the same words, in the same order, and each step
 * in the same stage
 */
export const isSamePath = (one: EditPath, other: EditPath): boolean => {
  const [placeOf, otherPlaceOf] = [stagePlaces(one), stagePlaces(other)];
  return (
    one.stages.length === other.stages.length &&
    one.steps.length === other.steps.length &&
    one.stages.every((stage, at) => {
      const same = other.stages[at] as EditStage;
      return idOf(stage) === idOf(same) && changedWords(stage, other, same).length === 0;
    }) &&
    one.steps.every((step, at) => {
      const same = other.steps[at] as EditStep;
      return idOf(step) === idOf(same) && placeOf.get(step.stage) === otherPlaceOf.get(same.stage) && isSameContent(step, same);
    })
  );
};

const stagePlaces = ({ stages }: EditPath): Map<string, number> => new Map(stages.map((stage, at) => [stage.key, at]));

export type ProgramPart = keyof ProgramWords | 'steps' | 'door' | 'next';

/**
 * The parts of the program that are not the same in two versions
 */
export const changedParts = (before: ProgramDraft, now: ProgramDraft): ProgramPart[] => [
  ...WORDS.filter((word) => before.words[word].trim() !== now.words[word].trim()),
  ...(isSamePath(before, now) ? [] : (['steps'] as const)),
  ...(isSameDoor(before.door, now.door) ? [] : (['door'] as const)),
  ...(isSameNext(before.next, now.next) ? [] : (['next'] as const)),
];

/**
 * The body of a save: only the parts that the person changed, so the rest of the program stays as it is on the server
 */
export function inputOf(draft: ProgramDraft, parts: ProgramPart[]): Omit<ProgramInput, 'title'> & { title?: string } {
  const words = {
    ...Object.fromEntries(WORDS.filter((word) => parts.includes(word)).map((word) => [word, draft.words[word].trim() || null])),
    ...(parts.includes('door') ? doorInput(draft.door) : {}),
    ...(parts.includes('next') ? nextInput(draft.next) : {}),
  };
  if (!parts.includes('steps')) {
    return words;
  }
  return { ...words, stages: draft.stages.map((stage) => stageInput(stage, stepsIn(draft.steps, stage.key), draft.stages.length === 1)) };
}

/**
 * The steps of one stage
 */
export const stepsIn = (steps: EditStep[], stage: string): EditStep[] => steps.filter((step) => step.stage === stage);

/**
 * With its words. The only stage has no title: the server refuses one. Its result goes with it, so nothing else that was
 * written goes away
 */
const stageInput = ({ cuid, title, text, result }: EditStage, steps: EditStep[], isOne: boolean): ProgramStageInput => ({
  ...(cuid === undefined ? {} : { cuid }),
  title: isOne ? null : title.trim() || null,
  text: text.trim() || null,
  result: result.trim() || null,
  steps: steps.map(stepInput),
});

const targetInput = ({ page, target }: EditStep): ProgramStepInput['target'] =>
  page ? { type: 'page', cuid: page.cuid } : target && { type: target.type, cuid: target.cuid };

function stepInput(step: EditStep): ProgramStepInput {
  const { ownTitle, minutes, required, onlyIf, url } = contentOf(step);
  // A stored step keeps its target without a word: also the one that this person cannot open, and the one that is gone
  const target: ProgramStepInput['target'] =
    step.type === 'link' ? { type: 'link', url: webAddressIn(url) ?? url } : step.cuid === undefined ? targetInput(step) : undefined;
  return {
    ...(step.cuid === undefined ? {} : { cuid: step.cuid }),
    ...(target === undefined ? {} : { target }),
    title: ownTitle || null,
    minutes: minutes === '' ? null : Number(minutes),
    required,
    only_if: onlyIf || null,
  };
}

/**
 * After a save: the version of the server, with the keys of the page. What the person wrote while the save ran stays
 */
export function afterSave(sent: ProgramDraft, now: ProgramDraft, answer: ProgramDraft): { saved: ProgramDraft; now: ProgramDraft } {
  const [keyOf, stageKeyOf] = [keysOfThePage(sent.steps, answer.steps), keysOfThePage(sent.stages, answer.stages)];
  const before = new Map(sent.steps.map((step) => [step.key, step]));
  const steps = answer.steps.map((step) => {
    const key = keyOf.get(step.key) ?? step.key;
    const textMinutes = before.get(key)?.textMinutes;
    // The server does not say where the time comes from: the help of the field stays as it was
    return { ...step, key, stage: stageKeyOf.get(step.stage) ?? step.stage, ...(textMinutes === undefined ? {} : { textMinutes }) };
  });
  const stages = answer.stages.map((stage) => ({ ...stage, key: stageKeyOf.get(stage.key) ?? stage.key }));
  const saved = { words: answer.words, door: answer.door, next: answer.next, stages, steps };
  const stored = new Map(steps.map((step) => [step.key, step]));
  const current = now.steps.map((step) => {
    const answered = stored.get(step.key);
    const old = before.get(step.key);
    if (!answered || !old) {
      return step;
    }
    // In the stage where it is now: the person can move it while the save runs
    const { stage, ownTitle, minutes, required, onlyIf, url } = step;
    return isSameContent(step, old) ? { ...answered, stage } : { ...answered, stage, ownTitle, minutes, required, onlyIf, url };
  });
  const currentStages = now.stages.map((stage) => {
    const answered = stages.find((one) => one.key === stage.key);
    const old = sent.stages.find((one) => one.key === stage.key);
    return answered && old
      ? { ...answered, ...Object.fromEntries(STAGE_WORDS.filter((word) => stage[word] !== old[word]).map((word) => [word, stage[word]])) }
      : stage;
  });
  const words = Object.fromEntries(
    WORDS.map((word) => [word, now.words[word] === sent.words[word] ? answer.words[word] : now.words[word]]),
  ) as unknown as ProgramWords;
  const door = now.door === sent.door ? answer.door : now.door;
  const next = now.next === sent.next ? answer.next : now.next;
  return { saved, now: { words, door, next, ...(isSamePath(sent, now) ? { stages, steps } : { stages: currentStages, steps: current }) } };
}

/**
 * For each row of an answer, its key in the page. The answer holds the rows in the order in which they were sent, when the path
 * was sent. Else their cuid says which is which
 */
const keysOfThePage = (sent: { cuid?: string; key: string }[], answer: { cuid?: string; key: string }[]): Map<string, string> =>
  new Map(
    answer.map((row, at) => [
      row.key,
      sent.find((one) => one.cuid !== undefined && one.cuid === row.cuid)?.key ??
        (sent[at]?.cuid === undefined ? sent[at]?.key : undefined) ??
        row.key,
    ]),
  );

/**
 * A step whose row is not on the server (any more), as a new step with the same words. Null when it cannot be one: the person
 * cannot open its target, or it has none
 */
function asNewStep(step: EditStep): EditStep | null {
  if (step.type !== 'link' && targetInput(step) === undefined) {
    return null;
  }
  return withoutRow(step);
}

function withoutRow<Row extends { cuid?: string }>(row: Row): Omit<Row, 'cuid'> {
  const { cuid: _gone, ...again } = row;
  return again;
}

/**
 * The same program again, as a new one: every stage and every step is new
 */
export function asNewProgram({ words, door, next, stages, steps }: ProgramDraft): { draft: ProgramDraft; lost: number } {
  const again = steps.flatMap((step) => asNewStep(step) ?? []);
  return { draft: { words, door, next, stages: stages.map(withoutRow), steps: again }, lost: steps.length - again.length };
}

/**
 * A draft that the tab kept, on the version of now: the words of the person, and the rest of each step as the server gives it
 * today, so a step that was closed since then is closed here too
 */
export const onRowsOf = ({ words, door, next, stages, steps }: ProgramDraft, now: ProgramDraft): ProgramDraft => {
  const rows = new Map(now.steps.map((step) => [step.cuid, step]));
  // The keys of the last page can be the ones of this page too
  const keys = new Map(stages.map((stage) => [stage.key, stage.cuid ?? (stage.key === FIRST_STAGE.key ? stage.key : newKey())]));
  const keyOf = (stage: string): string => keys.get(stage) ?? stage;
  return {
    words,
    door,
    next,
    stages: stages.map((stage) => ({ ...stage, key: keyOf(stage.key) })),
    steps: steps.map((step) => {
      const stage = keyOf(step.stage);
      if (step.cuid === undefined) {
        return { ...step, stage, key: newKey() };
      }
      const { ownTitle, minutes, required, onlyIf, url } = step;
      const row = rows.get(step.cuid);
      return row ? { ...row, stage, ownTitle, minutes, required, onlyIf, url } : { ...step, stage, key: step.cuid };
    }),
  };
};

export interface PathState extends EditPath {
  /**
   * The path before each change that "Undo" takes back, with the words of that change
   */
  history: (EditPath & { text: string })[];
  /**
   * What the last change did, for the eyes and for a screen reader
   */
  message: string;
  /**
   * Changes with each message, so that the same words twice are said twice
   */
  turn: number;
}

export type PathAction =
  /**
   * At the end of a stage
   */
  | { do: 'add'; steps: EditStep[]; stage: string }
  /**
   * One row up or down. Past the end of its stage, it goes into the one beside it
   */
  | { do: 'move'; key: string; by: 'up' | 'down' }
  /**
   * To a place in a stage: `at` counts the steps of that stage, without this one
   */
  | { do: 'place'; key: string; stage: string; at: number }
  | { do: 'add stage'; stage: EditStage }
  /**
   * A new stage that begins with this step, and takes the steps after it in its stage
   */
  | { do: 'split'; key: string; stage: EditStage }
  | { do: 'edit stage'; stage: string; changes: Partial<Pick<EditStage, StageWord>> }
  | { do: 'move stage'; stage: string; by: 'up' | 'down' }
  /**
   * `keeps`: its steps go to the stage before it, and those of the first stage to the one after it
   */
  | { do: 'remove stage'; stage: string; keeps: boolean }
  /**
   * `staysFree`: its lesson is a free preview, and the mark is not in the program (#1881)
   */
  | { do: 'remove'; key: string; staysFree?: 'lesson' | 'page' | undefined }
  | { do: 'replace'; key: string; step: EditStep }
  | { do: 'edit'; key: string; changes: Partial<EditStep> }
  | { do: 'undo' }
  /**
   * Another version: there is nothing to take back in it
   */
  | { do: 'load'; path: EditPath }
  /**
   * The path was saved, or came again from the server: what the person did before can still be taken back
   */
  | { do: 'saved'; path: EditPath; stored: EditPath; keepsMessage?: boolean };

export const pathOf = ({ stages, steps }: EditPath): PathState => ({ stages, steps, history: [], message: '', turn: 0 });

/**
 * The name of a stage in a sentence: "stage 2, Connect"
 */
export function stageName(stages: EditStage[], key: string): string {
  const at = stages.findIndex((stage) => stage.key === key);
  const title = stages[at]?.title.trim() ?? '';
  return `stage ${at + 1}${title === '' ? '' : `, ${isolate(title)}`}`;
}

/**
 * The stage that takes the steps of one that goes
 */
export const stageBeside = (stages: EditStage[], key: string): EditStage | undefined => {
  const at = stages.findIndex((stage) => stage.key === key);
  return stages[at === 0 ? 1 : at - 1];
};

/**
 * The steps in the order of the stages
 */
const inOrder = (stages: EditStage[], steps: EditStep[]): EditStep[] => stages.flatMap((stage) => stepsIn(steps, stage.key));

export const counts = (step: EditStep): boolean => step.required && !step.gone && !isOnHold(step);

/**
 * Nobody can do it now, so no total counts it (#1865): an event that is cancelled, over without a replay or still a draft, and
 * a course without a lesson. WARNING: aligned with StepsOnHold.php
 */
export const isOnHold = (step: Pick<EditStep, 'event' | 'lessons'>): boolean =>
  step.lessons === 0 ||
  step.event?.state === 'draft' ||
  eventState(step) === 'cancelled' ||
  // The members have a replay that is made again when it is published (#1941): until then the step still counts
  (eventState(step) === 'over' && step.event?.replay !== 'again');

/**
 * Why nobody can do the step now, and what the members see of it
 */
export function holdText(step: Pick<EditStep, 'event' | 'lessons'>): string {
  if (step.event?.state === 'draft') {
    return 'The event is a draft. Members do not see the step.';
  }
  if (step.lessons === 0) {
    return 'The course has no lesson yet. Members do not wait for it.';
  }
  // No replay comes for a cancelled event, and for one whose replay is not available
  return eventState(step) === 'cancelled' || step.event?.replay === 'unavailable'
    ? 'Members do not wait for it.'
    : 'Members do not wait for it, until it has a replay.';
}

/**
 * Where a moved step is now: its number when it has one, and the step before it by its name
 */
function placeText({ stages, steps }: EditPath, key: string): string {
  const at = steps.findIndex((step) => step.key === key);
  const number = numbersOf(steps)[at] ?? null;
  const stage = steps[at]?.stage ?? '';
  const before = steps[at - 1]?.stage === stage ? steps[at - 1] : undefined;
  const place = `${before ? `after: ${nameOf(before)}` : 'the first'}${stages.length > 1 ? `, in ${stageName(stages, stage)}` : ''}`;
  return number === null ? `Now ${place}` : `Now step ${number} of ${steps.filter(counts).length}, ${place}`;
}

const changed = (state: PathState, path: Partial<EditPath>, text: string, message: string): PathState => ({
  stages: path.stages ?? state.stages,
  steps: path.steps ?? state.steps,
  history: [...state.history, { stages: state.stages, steps: state.steps, text }],
  message,
  turn: state.turn + 1,
});

/**
 * The changes of the path. An add, a move, a removal and another page can be taken back, for a step and for a stage. The words
 * of a step or of a stage cannot: the key that takes back words works in their field
 */
export function pathReducer(state: PathState, action: PathAction): PathState {
  switch (action.do) {
    case 'add': {
      const many = countOf(action.steps.length, 'step');
      const steps = inOrder(state.stages, [...state.steps, ...action.steps.map((step) => ({ ...step, stage: action.stage }))]);
      const where = state.stages.length > 1 ? ` to ${stageName(state.stages, action.stage)}` : '';
      return action.steps.length === 0 ? state : changed(state, { steps }, `adding ${many}`, `${many} added${where}`);
    }
    case 'undo': {
      const last = state.history.at(-1);
      if (!last) {
        return state;
      }
      // The words that the person wrote since then stay
      const now = new Map(state.steps.map((step) => [step.key, step]));
      // A save of one stage keeps no title of it: the one from before comes back with the other stages
      const stageNow = (stage: EditStage): EditStage => {
        const found = state.stages.find((one) => one.key === stage.key);
        return found ? { ...found, title: state.stages.length === 1 ? found.title || stage.title : found.title } : stage;
      };
      return {
        stages: last.stages.map(stageNow),
        steps: last.steps.map((step) => ({ ...(now.get(step.key) ?? step), stage: step.stage })),
        history: state.history.slice(0, -1),
        message: `Undone: ${last.text}`,
        turn: state.turn + 1,
      };
    }
    case 'load':
      return { ...pathOf(action.path), turn: state.turn };
    case 'saved': {
      // A step or a stage that comes back after a save that removed it has no row any more: it goes as a new one
      const rows = new Map(action.stored.steps.map((step) => [step.key, step.cuid]));
      const stageRows = new Map(action.stored.stages.map((stage) => [stage.key, stage.cuid]));
      const history = state.history.map((entry) => ({
        ...entry,
        stages: entry.stages.map((stage) => {
          const cuid = stageRows.get(stage.key);
          return cuid === undefined ? withoutRow(stage) : { ...stage, cuid };
        }),
        steps: entry.steps.flatMap((step) => {
          const cuid = rows.get(step.key);
          return cuid === undefined ? (asNewStep(step) ?? []) : { ...step, cuid };
        }),
      }));
      const keysOf = ({ stages, steps }: EditPath = action.path) =>
        [...stages.map((stage) => stage.key), ...steps.map((step) => `${step.key} in ${step.stage}`)].join();
      return {
        stages: action.path.stages,
        steps: action.path.steps,
        // The removal of a step that this person cannot open cannot be taken back any more
        history: history.filter((entry, at) => keysOf(entry) !== keysOf(history[at + 1])),
        message: action.keepsMessage ? state.message : '',
        turn: state.turn,
      };
    }
    case 'add stage':
      return state.stages.length >= MAX_STAGES_PER_PROGRAM
        ? state
        : changed(state, { stages: [...state.stages, action.stage] }, 'the new stage', `Stage ${state.stages.length + 1} added`);
    case 'edit stage':
      return { ...state, stages: state.stages.map((stage) => (stage.key === action.stage ? { ...stage, ...action.changes } : stage)) };
    case 'move stage': {
      const at = state.stages.findIndex((stage) => stage.key === action.stage);
      const to = at + (action.by === 'up' ? -1 : 1);
      const stage = state.stages[at];
      if (!stage || to < 0 || to >= state.stages.length) {
        return state;
      }
      const stages = state.stages.toSpliced(at, 1).toSpliced(to, 0, stage);
      const name = isolate(stage.title.trim()) || 'the stage';
      return changed(state, { stages, steps: inOrder(stages, state.steps) }, `moving ${name}`, `Now ${stageName(stages, stage.key)}`);
    }
    case 'remove stage': {
      const beside = stageBeside(state.stages, action.stage);
      if (!beside || !state.stages.some((stage) => stage.key === action.stage)) {
        return state;
      }
      const stages = state.stages.filter((stage) => stage.key !== action.stage);
      // The path is in the order of the stages, so the steps come after those of the stage before, or before those of the next
      const steps = action.keeps
        ? state.steps.map((step) => (step.stage === action.stage ? { ...step, stage: beside.key } : step))
        : state.steps.filter((step) => step.stage !== action.stage);
      const name = stageName(state.stages, action.stage);
      return changed(state, { stages, steps }, `removing ${name}`, `Removed: ${name}`);
    }
  }

  const at = state.steps.findIndex((step) => step.key === action.key);
  const step = state.steps[at];
  if (!step) {
    return state;
  }
  switch (action.do) {
    case 'move': {
      const { stages, steps } = state;
      const by = action.by === 'up' ? -1 : 1;
      const beside = stages[stages.findIndex((stage) => stage.key === step.stage) + by];
      if (steps[at + by]?.stage === step.stage) {
        return moved(state, step, steps.toSpliced(at, 1).toSpliced(at + by, 0, step));
      }
      // The first or the last of its stage keeps its place in the row, in the stage beside
      return beside ? moved(state, step, steps.with(at, { ...step, stage: beside.key })) : state;
    }
    case 'place': {
      const others = state.steps.toSpliced(at, 1);
      const before = stepsIn(others, action.stage)[action.at];
      const placed = { ...step, stage: action.stage };
      const row = before ? others.toSpliced(others.indexOf(before), 0, placed) : [...others, placed];
      const steps = inOrder(state.stages, row);
      return step.stage === action.stage && steps.indexOf(placed) === at ? state : moved(state, step, steps);
    }
    case 'split': {
      const after = state.stages.findIndex((stage) => stage.key === step.stage) + 1;
      if (state.stages.length >= MAX_STAGES_PER_PROGRAM) {
        return state;
      }
      const stages = state.stages.toSpliced(after, 0, action.stage);
      const steps = state.steps.map((one, place) => (place >= at && one.stage === step.stage ? { ...one, stage: action.stage.key } : one));
      const many = countOf(stepsIn(steps, action.stage.key).length, 'step');
      return changed(state, { stages, steps }, 'the new stage', `Stage ${after + 1} begins here, with ${many}`);
    }
    case 'remove':
      return changed(
        state,
        { steps: state.steps.toSpliced(at, 1) },
        `removing ${nameOf(step)}`,
        `Removed: ${nameOf(step)}${action.staysFree === undefined ? '' : `. The ${action.staysFree} stays free.`}`,
      );
    case 'replace':
      return changed(
        state,
        { steps: state.steps.with(at, { ...action.step, stage: step.stage }) },
        `the other page of ${nameOf(step)}`,
        `Now this step is: ${nameOf(action.step)}`,
      );
    case 'edit':
      return { ...state, steps: state.steps.with(at, { ...step, ...action.changes }) };
  }
}

const moved = (state: PathState, step: EditStep, steps: EditStep[]): PathState =>
  changed(state, { steps }, `moving ${nameOf(step)}`, placeText({ stages: state.stages, steps }, step.key));

/**
 * The numbers that a member sees: none for an optional step, for one that nobody can do now, and for one that lost its
 * target
 */
export function numbersOf(steps: EditStep[]): (number | null)[] {
  let number = 0;
  return steps.map((step) => (counts(step) ? ++number : null));
}

/**
 * The required steps without a time: the members see no total while there is one
 */
export const untimedOf = (steps: EditStep[]): EditStep[] => steps.filter((step) => counts(step) && step.minutes === '');

/**
 * What the row of a step says about its target, in the form of the server
 */
export const aboutTarget = ({ event, resource_type, lessons }: EditStep): Pick<ProgramStep, 'event' | 'resource_type' | 'course'> => ({
  ...(event ? { event } : {}),
  ...(resource_type ? { resource_type } : {}),
  ...(lessons === undefined ? {} : { course: { lessons, done: 0, new_lessons: 0 } }),
});

/**
 * The program with these words and steps, before a save, as a member sees it who did not start it
 */
export function previewOf({ words, stages, steps }: ProgramDraft, stored: Program | null): Program {
  const counting = steps.filter(counts);
  const shownIn = (stage: string): ProgramStep[] =>
    stepsIn(steps, stage)
      // The members do not see an event that is a draft (design 4.2)
      .filter((step) => !step.gone && step.event?.state !== 'draft')
      .map((step) => ({
        cuid: step.key,
        type: step.type,
        title: step.ownTitle.trim() || step.pageTitle,
        minutes: step.minutes === '' ? null : Number(step.minutes),
        required: step.required,
        only_if: (!step.required && step.onlyIf.trim()) || null,
        can_open: step.canOpen,
        done: false,
        is_new: false,
        ...(step.type === 'link'
          ? { target: { type: 'link' as const, url: webAddressIn(step.url) ?? '' } }
          : step.page
            ? { target: { type: 'page' as const, ...step.page } }
            : step.target
              ? { target: step.target }
              : {}),
        ...aboutTarget(step),
        ...(isOnHold(step) ? { counts: false } : {}),
        ...(!step.canOpen && step.lockedSpace ? { locked_space: step.lockedSpace } : {}),
      }));
  const shown = stages
    .flatMap((stage, at) => {
      const mine = counting.filter((step) => step.stage === stage.key);
      const { title, text, result } = stage;
      return {
        cuid: stage.key,
        title: stages.length === 1 ? null : title.trim() || `Stage ${at + 1}`,
        text: text.trim() || null,
        result: result.trim() || null,
        counts: { steps: mine.length, minutes: totalOf(mine), done: 0 },
        has_result: false,
        steps: shownIn(stage.key),
      };
    })
    .filter((stage) => stage.steps.length > 0);
  return {
    cuid: stored?.cuid ?? 'new',
    slug: stored?.slug ?? '',
    title: words.title.trim() || 'A program without a title',
    emoji: words.emoji,
    outcome: words.outcome.trim() || null,
    description: words.description.trim() || null,
    start_here_for: words.start_here_for.trim() || null,
    published_at: null,
    created_at: stored?.created_at ?? new Date(),
    updated_at: stored?.updated_at ?? new Date(),
    // The rule of the server for a member: a program that is published, and that has a step that counts
    can_start: counting.length > 0 && stored?.state !== 'archived',
    archived: stored?.state === 'archived',
    progress: {
      started_at: null,
      completed_at: null,
      done: 0,
      // "Continue" goes past an event that did not start (design 4.3)
      next_step: counting.find((step) => step.canOpen && eventState(step) !== 'to come')?.key ?? null,
      new_steps: 0,
    },
    counts: {
      stages: shown.length,
      steps: counting.length,
      minutes: totalOf(counting),
      closed: counting.filter((step) => !step.canOpen).length,
    },
    stages: shown,
  };
}

/**
 * What a member who is in no access group gets of a step (#1881, free-preview.md, 9.1). The server says whether it is open for
 * them (`page_access`): nothing here decides it. A closed step gives its words in the program, its type and its time only, as in
 * ProgramStepResource.php. An event that is a draft is not there for them
 */
function outsideStep(step: EditStep, access: ProgramPageAccess | undefined): EditStep {
  if (step.gone || step.event?.state === 'draft' || step.type === 'link' || access?.access === 'members' || access?.access === 'free') {
    return step;
  }
  const { key, cuid, stage, type, page, target, url, ownTitle, minutes, required, onlyIf, gone, lockedSpace } = step;
  const space = page?.space ?? (target && 'space' in target ? target.space : target);
  // The page draws the name of the space and its address, and nothing else of it
  const locked: LockedSpace | undefined =
    access?.access === 'locked' && space !== undefined
      ? {
          cuid: space.cuid ?? '',
          slug: space.slug,
          name: access.space_name ?? '',
          emoji: '',
          type: 'course',
          space_group_cuid: '',
          locked: true,
        }
      : lockedSpace;
  return {
    key,
    ...(cuid === undefined ? {} : { cuid }),
    stage,
    type,
    pageTitle: null,
    url,
    ownTitle,
    minutes,
    required,
    onlyIf,
    canOpen: false,
    gone,
    ...(locked ? { lockedSpace: locked } : {}),
  };
}

/**
 * The program with these words and steps, before a save, as a member gets it who is in no access group. When its door is for
 * groups, they are the person who tries. WARNING: the way in is aligned with ProgramWayIn.php
 */
export function outsideOf(
  draft: ProgramDraft,
  stored: Program | null,
  accessOf: (step: EditStep) => ProgramPageAccess | undefined,
): Program {
  const program = previewOf({ ...draft, steps: draft.steps.map((step) => outsideStep(step, accessOf(step))) }, stored);
  if (draft.door.who === 'members') {
    return program;
  }
  const url = webAddressIn(draft.door.wayInUrl);
  const space = firstWayIn(program);
  const wayIn: ProgramWayIn =
    draft.door.wayInName.trim() !== '' && url !== null
      ? { type: 'link', name: draft.door.wayInName.trim(), url }
      : space
        ? { type: 'locked_space', space }
        : { type: 'team' };
  return { ...program, can_start: false, way_in: wayIn };
}

/**
 * The time of steps that count: none when one of them has no time
 */
const totalOf = (counting: EditStep[]): number | null =>
  counting.length === 0 || untimedOf(counting).length > 0 ? null : counting.reduce((sum, step) => sum + Number(step.minutes), 0);

/**
 * "4 steps, about 1 h", of one stage of the editor: also of one without a step
 */
export const stageCounts = (steps: EditStep[], stage: string): { steps: number; minutes: number | null } => {
  const counting = stepsIn(steps, stage).filter(counts);
  return { steps: counting.length, minutes: totalOf(counting) };
};

/**
 * The field of a stage: the place where its words are repaired
 */
export const stageFieldId = (stage: Pick<EditStage, 'key'>, word: StageWord): string => `stage-${word}-${stage.key}`;

export const isStageField = (place: string): boolean => STAGE_WORDS.some((word) => place.startsWith(`stage-${word}-`));

/**
 * A line of what a program needs. `at` is where it is repaired: a field of the words or of a stage, the steps, or the key of a
 * step
 */
export interface Missing {
  text: string;
  at: 'title' | 'outcome' | 'steps' | 'groups' | (string & {});
  /**
   * A published program is saved with it all the same
   */
  onlyToPublish?: boolean;
}

/**
 * What a program needs before the members see it. `saved` is the door on the server: when its last group was deleted, the rest of
 * a published program is saved all the same. WARNING: aligned with ProgramPublication.php
 */
export function missingOf({ words, door, stages, steps }: ProgramDraft, saved: DoorDraft = DOOR_FOR_ALL): Missing[] {
  const lines: Missing[] = [];
  if (characterCount(words.title.trim()) < MIN_LENGTH_PROGRAM_TITLE) {
    lines.push({ text: 'Write a title.', at: 'title' });
  }
  if (words.outcome.trim() === '') {
    lines.push({ text: 'Say what the person has at the end.', at: 'outcome' });
  }
  const [first] = steps;
  if (!first) {
    lines.push({ text: 'Add a step.', at: 'steps' });
  } else if (stages.length > 1) {
    lines.push(...stages.flatMap((stage, at) => missingInStage(stage, `stage ${at + 1}`, stepsIn(steps, stage.key))));
  } else if (!steps.some((step) => step.required)) {
    lines.push({ text: 'Choose at least one required step.', at: first.key });
  }
  const gone = steps.filter((step) => step.gone);
  if (gone[0]) {
    lines.push({ text: PROGRAM_WORDS.goneSteps(gone.length), at: gone[0].key, onlyToPublish: true });
  }
  if (hasNobody(door)) {
    lines.push({ text: PROGRAM_WORDS.chooseGroup, at: 'groups', ...(hasNobody(saved) ? { onlyToPublish: true } : {}) });
  }
  return lines;
}

const missingInStage = (stage: EditStage, name: string, steps: EditStep[]): Missing[] => [
  ...(stage.title.trim() === '' ? [{ text: `Write the title of ${name}.`, at: stageFieldId(stage, 'title') }] : []),
  ...(stage.result.trim() === '' ? [{ text: `Write the result of ${name}.`, at: stageFieldId(stage, 'result') }] : []),
  ...(steps.some((step) => step.required)
    ? []
    : steps[0]
      ? [{ text: `Choose a required step in ${name}.`, at: steps[0].key }]
      : [{ text: `Add a step to ${name}, or delete it.`, at: addStepsPlace(stage.key) }]),
];

const ADD_STEPS = 'add steps to ';

/**
 * "Add steps" of one stage, as a place to go to
 */
export const addStepsPlace = (stage: string): string => `${ADD_STEPS}${stage}`;

/**
 * The stage whose "Add steps" is this place
 */
export const stageOfAddSteps = (place: string): string | undefined =>
  place.startsWith(ADD_STEPS) ? place.slice(ADD_STEPS.length) : undefined;

const STAGE_LIMITS: Record<StageWord, number> = {
  title: MAX_LENGTH_PROGRAM_STAGE_TITLE,
  text: MAX_LENGTH_PROGRAM_STAGE_TEXT,
  result: MAX_LENGTH_PROGRAM_STAGE_RESULT,
};

/**
 * The words of the stages that the server would refuse, by the id of their field. WARNING: aligned with
 * ProgramPathInputRules.php
 */
export const longStageWords = (stages: EditStage[]): Map<string, string> =>
  new Map(
    stages.flatMap((stage) =>
      STAGE_WORDS.filter((word) => characterCount(stage[word].trim()) > STAGE_LIMITS[word]).map(
        (word) => [stageFieldId(stage, word), 'This text is too long.'] as const,
      ),
    ),
  );

/**
 * The refusals of the server for the words of a stage, by the id of their field: `stages.1.result`
 */
export function refusedStageWords(errors: Record<string, string[]>, sent: EditStage[]): Map<string, string> {
  const found = new Map<string, string>();
  for (const [name, [text]] of Object.entries(errors)) {
    const [, at, word] = /^stages\.(\d+)\.(title|text|result)$/.exec(name) ?? [];
    const stage = sent[Number(at)];
    if (stage && text !== undefined) {
      found.set(stageFieldId(stage, word as StageWord), text);
    }
  }
  return found;
}

/**
 * `target`: what a step points at, which the person chooses again
 */
export type StepField = 'url' | 'target' | 'title' | 'minutes' | 'onlyIf' | 'free';

export interface StepError {
  field: StepField;
  text: string;
}

/**
 * What the server would refuse in a step. WARNING: aligned with ProgramPathInputRules.php
 */
export function stepErrorOf(step: EditStep): StepError | null {
  if (step.type === 'link' && webAddressIn(step.url) === null) {
    return { field: 'url', text: 'Write a web address, for example https://example.com/notes.' };
  }
  if (step.type === 'link' && step.ownTitle.trim() === '') {
    return { field: 'title', text: 'Write a title: a link has no title of its own.' };
  }
  if (characterCount(step.ownTitle) > MAX_LENGTH_PROGRAM_STEP_TITLE) {
    return { field: 'title', text: 'This title is too long.' };
  }
  if (step.minutes !== '' && (Number(step.minutes) < 1 || Number(step.minutes) > MAX_PROGRAM_STEP_MINUTES)) {
    return { field: 'minutes', text: `Write 1 to ${MAX_PROGRAM_STEP_MINUTES} minutes, or leave it empty.` };
  }
  if (!step.required && characterCount(step.onlyIf) > MAX_LENGTH_PROGRAM_STEP_ONLY_IF) {
    return { field: 'onlyIf', text: 'This text is too long.' };
  }
  return null;
}

const FIELDS: Record<string, StepField> = { target: 'target', title: 'title', minutes: 'minutes', only_if: 'onlyIf' };

/**
 * The refusals of the server by step: `stages.0.steps.3.target` is the fourth step of the first stage that was sent
 */
export function refusedSteps(errors: Record<string, string[]>, sent: EditPath): Map<string, StepError> {
  const found = new Map<string, StepError>();
  for (const [name, [text]] of Object.entries(errors)) {
    const [, stage, at, place = ''] = /^stages\.(\d+)\.steps\.(\d+)(?:\.(\w+))?/.exec(name) ?? [];
    const step = stepsIn(sent.steps, sent.stages[Number(stage)]?.key ?? '')[Number(at)];
    if (step && text !== undefined && !found.has(step.key)) {
      const field = FIELDS[place] ?? 'title';
      found.set(step.key, { field: field === 'target' && step.type === 'link' ? 'url' : field, text });
    }
  }
  return found;
}

/**
 * One thing that another person changed: the new words, and the ones before them
 */
export interface Difference {
  part: ProgramPart;
  what: string;
  items: { text: string; before?: string }[];
}

const PART_NAMES: Record<ProgramPart, string> = {
  title: 'The title',
  emoji: 'The emoji',
  outcome: "The words after 'At the end'",
  description: 'The description',
  start_here_for: "The words of 'Start here'",
  steps: 'The steps',
  door: "The part 'Who can start it'",
  next: "The part 'What comes next'",
};

export const partNames = (parts: ProgramPart[]): string =>
  new Intl.ListFormat('en').format(parts.map((part) => PART_NAMES[part].replace('The', 'the')));

const orEmpty = (text: string): string => text.trim() || 'empty';

/**
 * What changed in a step, each as "Minutes: 12". A step that this person cannot open has the words of the program only
 */
function stepChanges(was: EditStep, now: EditStep): Difference['items'] {
  const [before, after] = [contentOf(was), contentOf(now)];
  const name = nameOf(now);
  const pairs: [boolean, string, string, string][] = [
    [before.ownTitle !== after.ownTitle, 'title', titleOf(now), titleOf(was)],
    [before.minutes !== after.minutes, 'minutes', orEmpty(after.minutes), orEmpty(before.minutes)],
    [before.required !== after.required, 'members can leave it out', after.required ? 'no' : 'yes', before.required ? 'no' : 'yes'],
    [before.onlyIf !== after.onlyIf, 'for whom', orEmpty(after.onlyIf), orEmpty(before.onlyIf)],
    [before.url !== after.url, 'address', after.url, before.url],
  ];
  return pairs
    .filter(([differs]) => differs)
    .map(([, field, text, old]) => ({ text: field === 'title' ? text : `${name}, ${field}: ${text}`, before: old }));
}

/**
 * The rows of two versions: the ones that came and went, the ones that are in both, and whether these have another order
 */
function rowDifferences<Row extends { cuid?: string; key: string }>(before: Row[], now: Row[]) {
  const old = new Map(before.map((row) => [idOf(row), row]));
  const kept = new Map(now.map((row) => [idOf(row), row]));
  const order = (rows: Row[], others: Map<string, Row>) => rows.flatMap((row) => (others.has(idOf(row)) ? [idOf(row)] : [])).join();
  return {
    added: now.filter((row) => !old.has(idOf(row))),
    removed: before.filter((row) => !kept.has(idOf(row))),
    both: now.flatMap((row): [Row, Row][] => {
      const was = old.get(idOf(row));
      return was ? [[was, row]] : [];
    }),
    isMoved: order(before, kept) !== order(now, old),
  };
}

/**
 * What differs between the steps of two versions of a path: the ones that came and went, the ones with other words, the ones
 * that are in another stage, and the order of the rest
 */
function stepDifferences(before: EditPath, now: EditPath) {
  const { added, removed, both } = rowDifferences(before.steps, now.steps);
  const [was, is] = [stageIds(before), stageIds(now)];
  const [oldStages, stages] = [new Set(was.values()), new Set(is.values())];
  // Of two stages that both versions have: a stage that came or went says the rest itself
  const restaged = both
    .filter(([old, step]) => {
      const [from, to] = [was.get(old.stage) ?? '', is.get(step.stage) ?? ''];
      return from !== to && stages.has(from) && oldStages.has(to);
    })
    .map(([, step]) => step);
  const gone = new Set(restaged.map(idOf));
  const [stayedBefore, stayed] = [inOrder(stagesAsIn(before, now), before.steps), now.steps].map((steps) =>
    steps.filter((step) => !gone.has(idOf(step))),
  ) as [EditStep[], EditStep[]];
  return {
    added,
    removed,
    rewritten: both.filter(([old, step]) => !isSameContent(old, step)),
    restaged,
    isMoved: rowDifferences(stayedBefore, stayed).isMoved,
    moved: movedSteps(stayedBefore, stayed),
  };
}

/**
 * The stages of one version in the order that they have in another one: a stage that moved says it itself, and its steps did not
 * move in it. A stage that is not in the other version keeps its place
 */
function stagesAsIn(before: EditPath, now: EditPath): EditStage[] {
  const old = new Map(before.stages.map((stage) => [idOf(stage), stage]));
  const inBoth = now.stages.flatMap((stage) => old.get(idOf(stage)) ?? []);
  const ids = new Set(inBoth);
  const moves = inBoth.values();
  return before.stages.map((stage) => (ids.has(stage) ? (moves.next().value ?? stage) : stage));
}

/**
 * The key of each stage of a version, with what says that it is the same one in another version
 */
const stageIds = ({ stages }: EditPath): Map<string, string> => new Map(stages.map((stage) => [stage.key, idOf(stage)]));

/**
 * What differs between the stages of two versions of a path
 */
function stageDifferences(before: EditPath, now: EditPath) {
  const { added, removed, both, isMoved } = rowDifferences(before.stages, now.stages);
  return {
    added,
    removed,
    rewritten: both.flatMap(([was, stage]) => {
      const words = changedWords(was, now, stage);
      return words.length > 0 ? [{ was, stage, words }] : [];
    }),
    isMoved,
  };
}

const stageChanges = (was: EditStage, now: EditStage, words: StageWord[], name: string): Difference['items'] =>
  words.map((word) => ({
    text: `${name}, ${word}: ${orEmpty(now[word])}`,
    before: orEmpty(was[word]),
  }));

/**
 * What another manager changed since this person loaded the program, from the two versions of the server
 */
export function differences(before: ProgramDraft, now: ProgramDraft): Difference[] {
  const lines: Difference[] = [];
  for (const word of WORDS) {
    if (before.words[word] !== now.words[word]) {
      lines.push({
        part: word,
        what: PART_NAMES[word],
        items: [{ text: now.words[word] || 'Empty now', before: orEmpty(before.words[word]) }],
      });
    }
  }
  const stages = stageDifferences(before, now);
  const steps = stepDifferences(before, now);
  const named = (some: EditStep[]) => some.map((step) => ({ text: titleOf(step) }));
  const namedStages = (some: EditStage[], all: EditStage[]) => some.map((stage) => ({ text: stage.title.trim() || nameIn(all, stage) }));
  for (const [many, noun, word, items] of [
    [stages.added.length, 'stage', 'added', namedStages(stages.added, now.stages)],
    [stages.removed.length, 'stage', 'removed', namedStages(stages.removed, before.stages)],
    [
      stages.rewritten.length,
      'stage',
      'changed',
      stages.rewritten.flatMap(({ was, stage, words }) => stageChanges(was, stage, words, nameIn(now.stages, stage))),
    ],
    [stages.isMoved ? 1 : 0, 'The order of the stages', '', []],
    [steps.added.length, 'step', 'added', named(steps.added)],
    [steps.removed.length, 'step', 'removed', named(steps.removed)],
    [steps.rewritten.length, 'step', 'changed', steps.rewritten.flatMap(([was, step]) => stepChanges(was, step))],
    [
      steps.restaged.length,
      'step',
      'moved to another stage',
      steps.restaged.map((step) => ({ text: `${nameOf(step)}, now in ${stageName(now.stages, step.stage)}` })),
    ],
    [steps.isMoved ? 1 : 0, 'The order of the steps', '', []],
  ] as const) {
    if (many > 0) {
      lines.push({ part: 'steps', what: noun === 'step' || noun === 'stage' ? `${countOf(many, noun)} ${word}` : noun, items: [...items] });
    }
  }
  const door = doorChanges(before.door, now.door);
  if (door.length > 0) {
    lines.push({ part: 'door', what: PART_NAMES.door, items: door });
  }
  if (!isSameNext(before.next, now.next)) {
    lines.push({ part: 'next', what: PART_NAMES.next, items: nextChanges(before.next, now.next) });
  }
  return lines;
}

/**
 * "Stage 2": the name of a stage at the start of a line
 */
const nameIn = (stages: EditStage[], stage: EditStage): string => `Stage ${stages.indexOf(stage) + 1}`;

/**
 * What this person has for one line of the differences, when both changed that part: the words, or what they did to the steps
 */
export function yoursOf(part: ProgramPart, saved: ProgramDraft, mine: ProgramDraft): string[] {
  if (part === 'door') {
    return doorChanges(saved.door, mine.door).map(({ text }) => text);
  }
  if (part === 'next') {
    return nextChanges(saved.next, mine.next).map(({ text }) => text);
  }
  if (part !== 'steps') {
    return [orEmpty(mine.words[part])];
  }
  const others = differences({ ...saved, words: mine.words, door: mine.door, next: mine.next }, mine).filter(
    ({ items }) => items.length > 0,
  );
  return [
    ...(stageDifferences(saved, mine).isMoved ? ['you moved a stage'] : []),
    ...movedText(saved, mine),
    ...others.map(({ what, items }) => `${what}: ${items.map((item) => isolate(item.text)).join(', ')}`),
  ];
}

/**
 * The fewest steps whose move explains the new order: the longest row of steps that kept their order did not move
 */
function movedSteps(before: EditStep[], now: EditStep[]): EditStep[] {
  const places = new Map(before.map((step, at) => [idOf(step), at]));
  const kept = now.flatMap((step) => {
    const was = places.get(idOf(step));
    return was === undefined ? [] : [{ step, was }];
  });
  const longest = (one: typeof kept, other: typeof kept) => (other.length > one.length ? other : one);
  // For each step, the longest row that ends with it
  const rows: (typeof kept)[] = [];
  for (const item of kept) {
    rows.push([...rows.filter((row) => (row.at(-1)?.was ?? 0) < item.was).reduce(longest, []), item]);
  }
  const stayed = new Set(rows.reduce(longest, []));
  return kept.filter((item) => !stayed.has(item)).map(({ step }) => step);
}

const MOST_NAMES = 3;

/**
 * What this person did to the order: "you moved Read the guide after Write one note". Nothing when the order is the same
 */
function movedText(before: EditPath, now: EditPath): string[] {
  const { moved } = stepDifferences(before, now);
  const [first] = moved;
  if (first === undefined) {
    return [];
  }
  if (moved.length > 1) {
    return [`you moved ${moved.length > MOST_NAMES ? countOf(moved.length, 'step') : new Intl.ListFormat('en').format(moved.map(nameOf))}`];
  }
  const above = now.steps[now.steps.indexOf(first) - 1];
  return [`you moved ${nameOf(first)} ${above ? `after ${nameOf(above)}` : 'to the first place'}`];
}

/**
 * What the steps of this person do to the ones of the other place, in sentences: only what really happened there
 */
export function undoneSteps(saved: ProgramDraft, mine: ProgramDraft, theirs: ProgramDraft): string[] {
  const { added, removed, rewritten, restaged, isMoved } = stepDifferences(saved, theirs);
  const stages = stageDifferences(saved, theirs);
  const stagesHere = new Set(mine.stages.map(idOf));
  const stagesBack = stages.removed.filter((stage) => stagesHere.has(idOf(stage)));
  const lost = new Set(mergeMine(saved, mine, theirs).lost.map((step) => step.cuid));
  const here = new Set(mine.steps.map((step) => step.cuid));
  // A step that this person removed too, or whose page they cannot open, does not come back
  const back = removed.filter((step) => here.has(step.cuid) && !lost.has(step.cuid));
  return [
    ...(stages.added.length > 0
      ? [stages.added.length === 1 ? 'The stage that was added there goes.' : 'The stages that were added there go.']
      : []),
    ...(stagesBack.length > 0
      ? [stagesBack.length === 1 ? 'The stage that was removed there comes back.' : 'The stages that were removed there come back.']
      : []),
    ...(stages.rewritten.length > 0
      ? [`What was changed in ${stages.rewritten.length === 1 ? 'a stage' : countOf(stages.rewritten.length, 'stage')} there goes.`]
      : []),
    ...(stages.isMoved ? ['The order of the stages there goes.'] : []),
    ...(added.length > 0 ? [added.length === 1 ? 'The step that was added there goes.' : 'The steps that were added there go.'] : []),
    ...(back.length > 0
      ? [back.length === 1 ? 'The step that was removed there comes back.' : 'The steps that were removed there come back.']
      : []),
    ...(rewritten.length > 0
      ? [`What was changed in ${rewritten.length === 1 ? 'a step' : countOf(rewritten.length, 'step')} there goes.`]
      : []),
    ...(restaged.length > 0
      ? [
          restaged.length === 1
            ? 'The step that was moved to another stage there goes back.'
            : 'The steps that were moved to another stage there go back.',
        ]
      : []),
    ...(isMoved ? ['The order of the steps there goes.'] : []),
  ];
}

/**
 * The version of the other manager with the changes of this person on top. A step that the other one removed comes back as a
 * new step with the words that it has here; without a target that this person can open, it cannot. A stage comes back too
 */
export function mergeMine(saved: ProgramDraft, mine: ProgramDraft, theirs: ProgramDraft): { draft: ProgramDraft; lost: EditStep[] } {
  const parts = changedParts(saved, mine);
  const words = Object.fromEntries(
    WORDS.map((word) => [word, parts.includes(word) ? mine.words[word] : theirs.words[word]]),
  ) as unknown as ProgramWords;
  const door = parts.includes('door') ? mine.door : theirs.door;
  const next = parts.includes('next') ? mine.next : theirs.next;
  if (!parts.includes('steps')) {
    return { draft: { words, door, next, stages: theirs.stages, steps: theirs.steps }, lost: [] };
  }
  const there = new Set(theirs.steps.map((step) => step.cuid));
  const stagesThere = new Set(theirs.stages.map((stage) => stage.cuid));
  const stages = mine.stages.map((stage) => (stagesThere.has(stage.cuid) ? stage : withoutRow(stage)));
  const comes = (step: EditStep) => (step.cuid === undefined || there.has(step.cuid) ? step : asNewStep(step));
  return {
    draft: { words, door, next, stages, steps: mine.steps.flatMap((step) => comes(step) ?? []) },
    lost: mine.steps.filter((step) => comes(step) === null),
  };
}
