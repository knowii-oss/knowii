import type {
  Program,
  ProgramInput,
  ProgramStageInput,
  ProgramStep,
  ProgramStepInput,
  ProgramStepTarget,
  ProgramStepType,
  ProgramTarget,
  ProgramTargetCourse,
  ProgramWords,
} from '@knowii/common';
import {
  characterCount,
  isolate,
  MAX_LENGTH_PROGRAM_STEP_ONLY_IF,
  MAX_LENGTH_PROGRAM_STEP_TITLE,
  MAX_PROGRAM_STEP_MINUTES,
  MIN_LENGTH_PROGRAM_TITLE,
  safeHttpUrl,
} from '@knowii/common';
import { eventState } from './program-steps';
import { countOf, PROGRAM_WORDS } from './program-words';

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
  page?: { cuid: string; slug: string; space: { cuid: string; slug: string } };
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
  const step = { key: newKey(), required: true, onlyIf: '', canOpen: true, gone: false };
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

const storedStep = (step: ProgramStep): EditStep => ({
  key: step.cuid,
  cuid: step.cuid,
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
});

/**
 * A version of the program: its words and its path
 */
export interface ProgramDraft {
  words: ProgramWords;
  steps: EditStep[];
}

export const EMPTY_DRAFT: ProgramDraft = { words: { title: '', emoji: '', outcome: '', description: '', start_here_for: '' }, steps: [] };

export const draftOf = ({ title, emoji, outcome, description, start_here_for, stages = [] }: Program): ProgramDraft => ({
  words: { title, emoji, outcome: outcome ?? '', description: description ?? '', start_here_for: start_here_for ?? '' },
  steps: stages.flatMap((stage) => stage.steps).map(storedStep),
});

/**
 * In the order of the page
 */
export const WORDS = ['title', 'emoji', 'outcome', 'description', 'start_here_for'] as const satisfies (keyof ProgramWords)[];

export const isWord = (place: string): place is keyof ProgramWords => (WORDS as readonly string[]).includes(place);

/**
 * An address that a person typed: with its scheme, or a name with a dot and no space ("example.com/notes"). Null for
 * another text and for another scheme
 */
export function webAddressIn(text: string): string | null {
  const typed = text.trim();
  if (/^https?:\/\//i.test(typed)) {
    return /\s/.test(typed) ? null : safeHttpUrl(typed);
  }
  return /^[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)*\.\p{L}{2,}(:\d+)?([/?#]\S*)?$/u.test(typed) ? safeHttpUrl(`https://${typed}`) : null;
}

/**
 * Whether a text is an address and nothing else: a scheme, "www.", a path or a port says it. "Node.js" has the form of an
 * address too, and is a title more often: the picker searches for it
 */
export const isSurelyAddress = (text: string): boolean => webAddressIn(text) !== null && /^(https?:\/\/|www\.)|[/?#:]/i.test(text.trim());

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
 * Whether two paths are the same path: the same steps with the same words, in the same order
 */
export const isSamePath = (one: EditStep[], other: EditStep[]): boolean =>
  one.length === other.length &&
  one.every((step, at) => {
    const same = other[at] as EditStep;
    return (step.cuid ?? step.key) === (same.cuid ?? same.key) && isSameContent(step, same);
  });

export type ProgramPart = keyof ProgramWords | 'steps';

/**
 * The parts of the program that are not the same in two versions
 */
export const changedParts = (before: ProgramDraft, now: ProgramDraft): ProgramPart[] => [
  ...WORDS.filter((word) => before.words[word].trim() !== now.words[word].trim()),
  ...(isSamePath(before.steps, now.steps) ? [] : (['steps'] as const)),
];

/**
 * The body of a save: only the parts that the person changed, so the rest of the program stays as it is on the server
 */
export function inputOf(
  draft: ProgramDraft,
  parts: ProgramPart[],
  stageCuid: string | undefined,
): Omit<ProgramInput, 'title'> & { title?: string } {
  const words = Object.fromEntries(WORDS.filter((word) => parts.includes(word)).map((word) => [word, draft.words[word].trim() || null]));
  if (!parts.includes('steps')) {
    return words;
  }
  const stage: ProgramStageInput = { ...(stageCuid === undefined ? {} : { cuid: stageCuid }), steps: draft.steps.map(stepInput) };
  return { ...words, stages: [stage] };
}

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
  // The answer holds the steps in the order in which they were sent, when the path was sent. Else their cuid says which is which
  const keyOf = new Map(
    answer.steps.map((step, at) => [
      step.cuid,
      sent.steps.find((one) => one.cuid === step.cuid)?.key ??
        (sent.steps[at]?.cuid === undefined ? sent.steps[at]?.key : undefined) ??
        step.key,
    ]),
  );
  const before = new Map(sent.steps.map((step) => [step.key, step]));
  const steps = answer.steps.map((step) => {
    const key = keyOf.get(step.cuid) ?? step.key;
    const textMinutes = before.get(key)?.textMinutes;
    // The server does not say where the time comes from: the help of the field stays as it was
    return { ...step, key, ...(textMinutes === undefined ? {} : { textMinutes }) };
  });
  const saved = { words: answer.words, steps };
  const stored = new Map(steps.map((step) => [step.key, step]));
  const current = now.steps.map((step) => {
    const answered = stored.get(step.key);
    const old = before.get(step.key);
    if (!answered || !old) {
      return step;
    }
    return isSameContent(step, old)
      ? answered
      : { ...answered, ownTitle: step.ownTitle, minutes: step.minutes, required: step.required, onlyIf: step.onlyIf, url: step.url };
  });
  const words = Object.fromEntries(
    WORDS.map((word) => [word, now.words[word] === sent.words[word] ? answer.words[word] : now.words[word]]),
  ) as unknown as ProgramWords;
  return { saved, now: { words, steps: isSamePath(sent.steps, now.steps) ? steps : current } };
}

/**
 * A step whose row is not on the server (any more), as a new step with the same words. Null when it cannot be one: the person
 * cannot open its target, or it has none
 */
function asNewStep(step: EditStep): EditStep | null {
  if (step.type !== 'link' && targetInput(step) === undefined) {
    return null;
  }
  const { cuid: _gone, ...again } = step;
  return again;
}

/**
 * The same program again, as a new one: every step is new
 */
export function asNewProgram({ words, steps }: ProgramDraft): { draft: ProgramDraft; lost: number } {
  const again = steps.flatMap((step) => asNewStep(step) ?? []);
  return { draft: { words, steps: again }, lost: steps.length - again.length };
}

/**
 * A draft that the tab kept, on the version of now: the words of the person, and the rest of each step as the server gives it
 * today, so a step that was closed since then is closed here too
 */
export const onRowsOf = ({ words, steps }: ProgramDraft, now: ProgramDraft): ProgramDraft => {
  const rows = new Map(now.steps.map((step) => [step.cuid, step]));
  return {
    words,
    steps: steps.map((step) => {
      if (step.cuid === undefined) {
        return { ...step, key: newKey() };
      }
      const { ownTitle, minutes, required, onlyIf, url } = step;
      const row = rows.get(step.cuid);
      return row ? { ...row, ownTitle, minutes, required, onlyIf, url } : { ...step, key: step.cuid };
    }),
  };
};

export interface PathState {
  steps: EditStep[];
  /**
   * The path before each change that "Undo" takes back, with the words of that change
   */
  history: { steps: EditStep[]; text: string }[];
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
  | { do: 'add'; steps: EditStep[] }
  | { do: 'place'; key: string; to: number }
  | { do: 'remove'; key: string }
  | { do: 'replace'; key: string; step: EditStep }
  | { do: 'edit'; key: string; changes: Partial<EditStep> }
  | { do: 'undo' }
  /**
   * Another version: there is nothing to take back in it
   */
  | { do: 'load'; steps: EditStep[] }
  /**
   * The path was saved, or came again from the server: what the person did before can still be taken back
   */
  | { do: 'saved'; steps: EditStep[]; stored: EditStep[]; keepsMessage?: boolean };

export const pathOf = (steps: EditStep[]): PathState => ({ steps, history: [], message: '', turn: 0 });

const counts = (step: EditStep): boolean => step.required && !step.gone && !isOnHold(step);

/**
 * Nobody can do it now, so no total counts it (#1865): an event that is cancelled, over without a replay or still a draft, and
 * a course without a lesson. WARNING: aligned with StepsOnHold.php
 */
export const isOnHold = (step: Pick<EditStep, 'event' | 'lessons'>): boolean =>
  step.lessons === 0 || step.event?.state === 'draft' || ['cancelled', 'over'].includes(eventState(step) ?? '');

/**
 * Where a moved step is now: its number when it has one, and the step before it by its name
 */
function placeText(steps: EditStep[], at: number): string {
  const number = numbersOf(steps)[at] ?? null;
  const before = steps[at - 1];
  const place = before ? `after: ${nameOf(before)}` : 'the first';
  return number === null ? `Now ${place}` : `Now step ${number} of ${steps.filter(counts).length}, ${place}`;
}

const changed = (state: PathState, steps: EditStep[], text: string, message: string): PathState => ({
  steps,
  history: [...state.history, { steps: state.steps, text }],
  message,
  turn: state.turn + 1,
});

/**
 * The changes of the path. An add, a move, a removal and another page can be taken back. The words of a step cannot: the key
 * that takes back words works in their field
 */
export function pathReducer(state: PathState, action: PathAction): PathState {
  switch (action.do) {
    case 'add': {
      const many = countOf(action.steps.length, 'step');
      return action.steps.length === 0 ? state : changed(state, [...state.steps, ...action.steps], `adding ${many}`, `${many} added`);
    }
    case 'undo': {
      const last = state.history.at(-1);
      if (!last) {
        return state;
      }
      // The words that the person wrote since then stay
      const now = new Map(state.steps.map((step) => [step.key, step]));
      return {
        steps: last.steps.map((step) => now.get(step.key) ?? step),
        history: state.history.slice(0, -1),
        message: `Undone: ${last.text}`,
        turn: state.turn + 1,
      };
    }
    case 'load':
      return { ...pathOf(action.steps), turn: state.turn };
    case 'saved': {
      // A step that comes back after a save that removed it has no row any more: it goes as a new one
      const rows = new Map(action.stored.map((step) => [step.key, step.cuid]));
      const history = state.history.map((entry) => ({
        ...entry,
        steps: entry.steps.flatMap((step) => {
          const cuid = rows.get(step.key);
          return cuid === undefined ? (asNewStep(step) ?? []) : { ...step, cuid };
        }),
      }));
      const keysOf = (steps: EditStep[] | undefined) => (steps ?? action.steps).map((step) => step.key).join();
      return {
        steps: action.steps,
        // The removal of a step that this person cannot open cannot be taken back any more
        history: history.filter((entry, at) => keysOf(entry.steps) !== keysOf(history[at + 1]?.steps)),
        message: action.keepsMessage ? state.message : '',
        turn: state.turn,
      };
    }
  }

  const at = state.steps.findIndex((step) => step.key === action.key);
  const step = state.steps[at];
  if (!step) {
    return state;
  }
  switch (action.do) {
    case 'place': {
      if (action.to < 0 || action.to >= state.steps.length || action.to === at) {
        return state;
      }
      const steps = state.steps.toSpliced(at, 1).toSpliced(action.to, 0, step);
      return changed(state, steps, `moving ${nameOf(step)}`, placeText(steps, action.to));
    }
    case 'remove':
      return changed(state, state.steps.toSpliced(at, 1), `removing ${nameOf(step)}`, `Removed: ${nameOf(step)}`);
    case 'replace':
      return changed(
        state,
        state.steps.with(at, action.step),
        `the other page of ${nameOf(step)}`,
        `Now this step is: ${nameOf(action.step)}`,
      );
    case 'edit':
      return { ...state, steps: state.steps.with(at, { ...step, ...action.changes }) };
  }
}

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
export function previewOf({ words, steps }: ProgramDraft, stored: Program | null): Program {
  const counting = steps.filter(counts);
  const shown: ProgramStep[] = steps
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
    }));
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
    progress: {
      started_at: null,
      completed_at: null,
      done: 0,
      // "Continue" goes past an event that did not start (design 4.3)
      next_step: counting.find((step) => step.canOpen && eventState(step) !== 'to come')?.key ?? null,
      new_steps: 0,
    },
    counts: {
      stages: 1,
      steps: counting.length,
      minutes: counting.length === 0 || untimedOf(steps).length > 0 ? null : counting.reduce((sum, step) => sum + Number(step.minutes), 0),
      closed: counting.filter((step) => !step.canOpen).length,
    },
    stages: shown.length === 0 ? [] : [{ cuid: 'stage', title: null, text: null, result: null, steps: shown }],
  };
}

/**
 * A line of what a program needs. `at` is where it is repaired: a field of the words, the steps, or the key of a step
 */
export interface Missing {
  text: string;
  at: 'title' | 'outcome' | 'steps' | (string & {});
  /**
   * A published program is saved with it all the same
   */
  onlyToPublish?: boolean;
}

/**
 * What a program needs before the members see it. WARNING: aligned with ProgramPublication.php
 */
export function missingOf({ words, steps }: ProgramDraft): Missing[] {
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
  } else if (!steps.some((step) => step.required)) {
    lines.push({ text: 'Choose at least one required step.', at: first.key });
  }
  const gone = steps.filter((step) => step.gone);
  if (gone[0]) {
    lines.push({ text: PROGRAM_WORDS.goneSteps(gone.length), at: gone[0].key, onlyToPublish: true });
  }
  return lines;
}

/**
 * `target`: what a step points at, which the person chooses again
 */
export type StepField = 'url' | 'target' | 'title' | 'minutes' | 'onlyIf';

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
 * The refusals of the server by step: `stages.0.steps.3.target` is the fourth step that was sent
 */
export function refusedSteps(errors: Record<string, string[]>, sent: EditStep[]): Map<string, StepError> {
  const found = new Map<string, StepError>();
  for (const [name, [text]] of Object.entries(errors)) {
    const match = /^stages\.\d+\.steps\.(\d+)(?:\.(\w+))?/.exec(name);
    const step = match ? sent[Number(match[1])] : undefined;
    if (step && text !== undefined && !found.has(step.key)) {
      const field = FIELDS[match?.[2] ?? ''] ?? 'title';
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
 * What differs between two versions of a path: the steps that came and went, the ones with other words, and the order
 */
function stepDifferences(before: EditStep[], now: EditStep[]) {
  const old = new Map(before.map((step) => [step.cuid, step]));
  const kept = new Map(now.map((step) => [step.cuid, step]));
  const order = (steps: EditStep[], others: Map<string | undefined, EditStep>) =>
    steps.flatMap((step) => (others.has(step.cuid) ? [step.cuid] : [])).join();
  return {
    added: now.filter((step) => !old.has(step.cuid)),
    removed: before.filter((step) => !kept.has(step.cuid)),
    rewritten: now.flatMap((step): [EditStep, EditStep][] => {
      const was = old.get(step.cuid);
      return was && !isSameContent(was, step) ? [[was, step]] : [];
    }),
    isMoved: order(before, kept) !== order(now, old),
  };
}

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
  const { added, removed, rewritten, isMoved } = stepDifferences(before.steps, now.steps);
  const named = (steps: EditStep[]) => steps.map((step) => ({ text: titleOf(step) }));
  for (const [many, word, items] of [
    [added.length, 'added', named(added)],
    [removed.length, 'removed', named(removed)],
    [rewritten.length, 'changed', rewritten.flatMap(([was, step]) => stepChanges(was, step))],
  ] as const) {
    if (many > 0) {
      lines.push({ part: 'steps', what: `${countOf(many, 'step')} ${word}`, items: [...items] });
    }
  }
  if (isMoved) {
    lines.push({ part: 'steps', what: 'The order of the steps', items: [] });
  }
  return lines;
}

/**
 * What this person has for one line of the differences, when both changed that part: the words, or what they did to the steps
 */
export function yoursOf(part: ProgramPart, saved: ProgramDraft, mine: ProgramDraft): string[] {
  if (part !== 'steps') {
    return [orEmpty(mine.words[part])];
  }
  const others = differences({ ...saved, words: mine.words }, mine).filter(({ items }) => items.length > 0);
  return [
    ...movedText(saved.steps, mine.steps),
    ...others.map(({ what, items }) => `${what}: ${items.map((item) => isolate(item.text)).join(', ')}`),
  ];
}

/**
 * The fewest steps whose move explains the new order: the longest row of steps that kept their order did not move
 */
function movedSteps(before: EditStep[], now: EditStep[]): EditStep[] {
  const places = new Map(before.map((step, at) => [step.cuid, at]));
  const kept = now.flatMap((step) => {
    const was = places.get(step.cuid);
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
function movedText(before: EditStep[], now: EditStep[]): string[] {
  const moved = movedSteps(before, now);
  const [first] = moved;
  if (first === undefined) {
    return [];
  }
  if (moved.length > 1) {
    return [`you moved ${moved.length > MOST_NAMES ? countOf(moved.length, 'step') : new Intl.ListFormat('en').format(moved.map(nameOf))}`];
  }
  const above = now[now.indexOf(first) - 1];
  return [`you moved ${nameOf(first)} ${above ? `after ${nameOf(above)}` : 'to the first place'}`];
}

/**
 * What the steps of this person do to the ones of the other place, in sentences: only what really happened there
 */
export function undoneSteps(saved: ProgramDraft, mine: ProgramDraft, theirs: ProgramDraft): string[] {
  const { added, removed, rewritten, isMoved } = stepDifferences(saved.steps, theirs.steps);
  const lost = new Set(mergeMine(saved, mine, theirs).lost.map((step) => step.cuid));
  const here = new Set(mine.steps.map((step) => step.cuid));
  // A step that this person removed too, or whose page they cannot open, does not come back
  const back = removed.filter((step) => here.has(step.cuid) && !lost.has(step.cuid));
  return [
    ...(added.length > 0 ? [added.length === 1 ? 'The step that was added there goes.' : 'The steps that were added there go.'] : []),
    ...(back.length > 0
      ? [back.length === 1 ? 'The step that was removed there comes back.' : 'The steps that were removed there come back.']
      : []),
    ...(rewritten.length > 0
      ? [`What was changed in ${rewritten.length === 1 ? 'a step' : countOf(rewritten.length, 'step')} there goes.`]
      : []),
    ...(isMoved ? ['The order of the steps there goes.'] : []),
  ];
}

/**
 * The version of the other manager with the changes of this person on top. A step that the other one removed comes back as a
 * new step with the words that it has here; without a target that this person can open, it cannot
 */
export function mergeMine(saved: ProgramDraft, mine: ProgramDraft, theirs: ProgramDraft): { draft: ProgramDraft; lost: EditStep[] } {
  const parts = changedParts(saved, mine);
  const words = Object.fromEntries(
    WORDS.map((word) => [word, parts.includes(word) ? mine.words[word] : theirs.words[word]]),
  ) as unknown as ProgramWords;
  if (!parts.includes('steps')) {
    return { draft: { words, steps: theirs.steps }, lost: [] };
  }
  const there = new Set(theirs.steps.map((step) => step.cuid));
  const comes = (step: EditStep) => (step.cuid === undefined || there.has(step.cuid) ? step : asNewStep(step));
  return {
    draft: { words, steps: mine.steps.flatMap((step) => comes(step) ?? []) },
    lost: mine.steps.filter((step) => comes(step) === null),
  };
}
