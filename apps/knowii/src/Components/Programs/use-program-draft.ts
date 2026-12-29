import { useCallback, useEffect, useLayoutEffect, useReducer, useRef, useState } from 'react';
import { zodResolver } from '@hookform/resolvers/zod';
import { router } from '@inertiajs/react';
import type { ApiReplaceResult, ApiResult, Community, Program, ProgramState, ProgramWords } from '@knowii/common';
import { EDIT_PROGRAM_URL, HttpStatus, knowiiApiClient, PROGRAMS_URL, programWordsSchema, useAppData } from '@knowii/common';
import { useForm, useWatch } from 'react-hook-form';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import { addressOfNewItem } from '@/same-page';
import type { Missing, PathAction, ProgramDraft, StageWord, StepError, StepField } from './path-editor';
import {
  afterSave,
  asNewProgram,
  changedParts,
  draftOf,
  EMPTY_DRAFT,
  inputOf,
  longStageWords,
  mergeMine,
  missingOf,
  onRowsOf,
  pathOf,
  pathReducer,
  refusedStageWords,
  refusedSteps,
  stageFieldId,
  stepErrorOf,
  WORDS,
} from './path-editor';
import { countOf, PROGRAM_WORDS } from './program-words';
import type { DoorDraft, DoorErrors, DoorField } from './program-door';
import type { NextDraft, NextErrors } from './program-next';
import { nextErrorsOf, refusedNext } from './program-next';
import { doorErrorsOf, firstDoorError, isSameDoor, refusedDoor } from './program-door';
import type { StoredDraft } from './stored-draft';
import { draftKey, forgetDraft, keepDraft, readDraft } from './stored-draft';

/**
 * The version after a change of the state only. When another manager changed the program in between, it stays the old one: the
 * next save then says what they changed
 */
const versionAfter = (before: Program, answer: Program): Pick<Program, 'version'> =>
  answer.version !== undefined && answer.version === (before.version ?? 0) + 1 ? { version: answer.version } : {};

const programs = knowiiApiClient.communities.programs;

/**
 * Where the person goes to repair something, or after an action that takes their button away
 */
export type EditorPlace = Missing['at'] | keyof ProgramWords | DoorField | 'save' | { next: string } | { step: string; field: StepField };

/**
 * What the last save did
 */
export interface SaveNote {
  kind: 'saved' | 'error' | 'info';
  text: string;
  /**
   * The plan of the community does not give it, and the person can see the plans there (#1910)
   */
  planUrl?: string | undefined;
}

/**
 * The version of the server that the page shows, with its keys: what the person changed is the difference with it
 */
interface Base {
  program: Program | null;
  draft: ProgramDraft;
  /**
   * The state of that version, when the page already shows a newer one
   */
  loadedState?: ProgramState | null;
}

/**
 * The words that say why a save did not work. What the person wrote is still in the page in each case
 */
function saveRefusalText({ status, message, isRule }: Extract<ApiResult<never>, { ok: false }>, isNew: boolean): string {
  // What the server alone knows comes first, with any status: a field, a rule of the programs, a limit
  if (isRule) {
    return `Not saved: ${message}`;
  }
  switch (status) {
    case 0:
      return 'Not saved: no connection. Your changes are still here.';
    case HttpStatus.UNAUTHORIZED:
      return 'Not saved: you are signed out. Sign in again in another tab, then save here.';
    case HttpStatus.FORBIDDEN:
      return 'Not saved: you can no longer change the programs of this community. Your changes are still here.';
    case HttpStatus.NOT_FOUND:
      return isNew
        ? 'Not saved: you can no longer open this community. Your changes are still here.'
        : 'Not saved: this program is not here now. Your changes are still here.';
    default:
      return `${message} Your changes are still here.`;
  }
}

const stateOf = (program: Program | null): ProgramState | null => (program === null ? null : (program.state ?? 'draft'));

/**
 * What happened to the state of the program. The server does not say who did it: it can be another manager, this person in
 * another tab, or a request of this page whose answer was lost
 */
export const stateWords = (state: ProgramState): string =>
  state === 'draft'
    ? 'This program was set back to draft in another place.'
    : state === 'archived'
      ? 'This program was archived in another place.'
      : 'This program was published in another place.';

/**
 * Who sees the next save
 */
const NEXT_SAVE: Record<ProgramState, string> = {
  draft: 'Only the team sees your next save.',
  published: 'Your next save shows your changes to every member.',
  archived: 'Your next save shows your changes to the people who started it.',
};

const CONFLICT = 'conflict';
const VERSION_OF_NOW = 'This program was changed in another place: this is the version of now';

function firstOf(errors: ReadonlyMap<string, StepError>): EditorPlace | undefined {
  const [first] = errors;
  return first && { step: first[0], field: first[1].field };
}

export interface UseProgramDraftOptions {
  /**
   * The cuid of the person: the changes that the tab keeps are theirs only
   */
  account: string;
  community: Pick<Community, 'cuid' | 'slug'>;
  /**
   * The program of the page. Null: a new one, which the first save creates
   */
  program: Program | null;
  goTo: (place: EditorPlace) => void;
  /**
   * What the check asks before the publication (#1867). False: not now
   */
  mayPublish: (saved: Program) => Promise<boolean>;
  /**
   * The page says what the plan of the community does not give (#1910)
   */
  hasNotice?: boolean;
}

/**
 * The program while a person changes it (#1863): the words, the path with its history, and the saves. Nothing is sent before
 * the person saves, and what they wrote stays in the page after each refusal and while a save runs.
 */
export function useProgramDraft({ account, community, program, goTo, mayPublish, hasNotice = false }: UseProgramDraftOptions) {
  const { showToast } = useAppData();
  const [base, setBase] = useState<Base>(() => ({ program, draft: program === null ? EMPTY_DRAFT : draftOf(program) }));
  const form = useForm<ProgramWords>({ resolver: zodResolver(programWordsSchema), defaultValues: base.draft.words });
  const words = useWatch({ control: form.control }) as ProgramWords;
  const [path, change] = useReducer(pathReducer, base.draft, pathOf);
  const [door, setDoor] = useState(base.draft.door);
  const [next, setNext] = useState(base.draft.next);
  const [nextErrors, setNextErrors] = useState<NextErrors>(new Map());
  const [note, setNote] = useState<SaveNote | null>(null);
  const [busy, setBusy] = useState<'save' | 'publish' | null>(null);
  const [stepErrors, setStepErrors] = useState<ReadonlyMap<string, StepError>>(new Map());
  // By the id of the field
  const [stageErrors, setStageErrors] = useState<ReadonlyMap<string, string>>(new Map());
  const [doorErrors, setDoorErrors] = useState<DoorErrors>({});
  // The person asked to publish: from now on the page says what is missing
  const [asked, setAsked] = useState(false);
  // The version of another manager that refused the last save
  const [theirs, setTheirs] = useState<Program | null>(null);
  const [conflictOpen, setConflictOpen] = useState(false);
  // A save said that the program is not there: it was deleted, or the instance has the programs off now
  const [isGone, setIsGone] = useState(false);

  const draft: ProgramDraft = { words, door, next, stages: path.stages, steps: path.steps };
  const state = stateOf(base.program);
  const isPublic = state !== null && state !== 'draft';
  const dirty = changedParts(base.draft, draft).length > 0;

  // What the page holds when the answer of a save comes, and one save at a time
  const latest = useRef(draft);
  const running = useRef(false);
  useLayoutEffect(() => {
    latest.current = draft;
  });

  // `again`: the same version, saved or loaded again, so "Undo" still takes back what the person did in it
  const show = useCallback(
    (
      next: Base,
      now: ProgramDraft,
      { text, kind = 'saved', again }: { text?: string; kind?: SaveNote['kind']; again?: 'saved' | 'loaded' | undefined } = {},
    ) => {
      setBase(next);
      // The page draws it a moment later, and a request can end before that
      latest.current = now;
      if (text !== undefined) {
        setNote({ kind, text });
      }
      form.reset(now.words);
      setDoor(now.door);
      setNext(now.next);
      change(
        again === undefined ? { do: 'load', path: now } : { do: 'saved', path: now, stored: next.draft, keepsMessage: again === 'loaded' },
      );
    },
    [form],
  );

  // What the tab kept from the last time, until the person says what to do with it
  // "Save as a new program" while the tab keeps another new program: the changes stay under the program that is gone
  const [goneCuid, setGoneCuid] = useState<string | null>(null);
  const key = draftKey(account, community.cuid, base.program?.cuid ?? goneCuid);
  const [kept, setKept] = useState<StoredDraft | null>(() => {
    const found = readDraft(key);
    return found !== null && changedParts(base.draft, found.draft).length > 0 ? found : null;
  });
  const keptAt = useRef(key);
  const { stages: stagesNow, steps: stepsNow } = path;
  useEffect(() => {
    if (kept !== null) {
      return;
    }
    // The first save gives the program its own key
    if (keptAt.current !== key) {
      forgetDraft(keptAt.current);
      keptAt.current = key;
    }
    if (dirty) {
      keepDraft(key, {
        version: base.program?.version ?? null,
        state: stateOf(base.program),
        base: base.draft,
        draft: { words, door, next, stages: stagesNow, steps: stepsNow },
      });
    } else {
      forgetDraft(key);
    }
  }, [kept, key, dirty, base, words, door, next, stagesNow, stepsNow]);

  /**
   * The answer to "You have changes that are not saved". An older version goes through the window of a conflict
   */
  const answerKept = (takesBack: boolean): void => {
    setKept(null);
    if (kept === null || !takesBack) {
      return;
    }
    const [mine, before] = [onRowsOf(kept.draft, base.draft), onRowsOf(kept.base, base.draft)];
    const { program: now } = base;
    if (now === null || (changedParts(before, base.draft).length === 0 && kept.state === stateOf(now))) {
      show(base, mine);
      return;
    }
    const { state: _state, version: _version, ...rest } = now;
    show(
      {
        program: {
          ...rest,
          ...(kept.state === null ? {} : { state: kept.state }),
          ...(kept.version === null ? {} : { version: kept.version }),
        },
        draft: before,
      },
      mine,
    );
    setTheirs(now);
    setConflictOpen(true);
    setNote({ kind: 'error', text: 'Not saved: this program was changed in another place. Your changes are on this page.' });
  };

  /**
   * The address and the page of the history follow the save: a reload and "Back" show the program as it is saved.
   * `isOlder`: the page had this version before now. A free preview changes no version (#1881), so its marks can be old ones, and
   * the page asks for them again
   */
  const { slug: communitySlug } = community;
  const stayOn = useCallback(
    (saved: Program, isOlder = false) => {
      const url = route(EDIT_PROGRAM_URL, { communitySlug, programSlug: saved.slug });
      addressOfNewItem(window.location.pathname, url);
      router.replace({ url, props: (current) => ({ ...current, program: saved }), preserveState: true, preserveScroll: true });
      if (isOlder) {
        // As for `readNoticeAgain`: the page of an error never takes the place of what the person writes
        router.reload({ only: ['program'], onHttpException: () => false, onNetworkError: () => false });
      }
    },
    [communitySlug],
  );

  // The shell loads the program again after a live event. Without changes of the person, the page shows the new version. With
  // changes, nothing moves under their hands, and the next save says what another manager changed. Only the state is shown at
  // once: whether every member sees the next save is not a surprise
  const applied = useRef(program);
  useEffect(() => {
    if (program === null || program.cuid !== base.program?.cuid || running.current || theirs !== null) {
      return;
    }
    const [shown, now] = [base.program.version ?? 0, program.version ?? 0];
    if (program === base.program || now < shown) {
      applied.current = program;
      return;
    }
    const isSame = changedParts(base.draft, draftOf(program)).length === 0;
    const next = afterSave(base.draft, base.draft, draftOf(program));
    const newState = stateOf(program) === stateOf(base.program) ? null : (stateOf(program) as ProgramState);
    if (dirty) {
      if (newState !== null && now > shown) {
        // Who sees the next save changed: the rest of the page stays as it is
        show(
          isSame
            ? { program, draft: next.saved }
            : { ...base, program: { ...base.program, state: newState }, loadedState: base.loadedState ?? stateOf(base.program) },
          latest.current,
          {
            kind: 'info',
            text: `${stateWords(newState)} ${NEXT_SAVE[newState]}`,
            again: 'loaded',
          },
        );
      }
      return;
    }
    if (now === shown && applied.current === program) {
      return;
    }
    applied.current = program;
    show(
      { program, draft: next.saved },
      // Groups and a link that count for nothing now, but that this person wrote: only a save takes them away
      isSameDoor(latest.current.door, next.saved.door) ? { ...next.saved, door: latest.current.door } : next.saved,
      now === shown
        ? { again: 'loaded' }
        : {
            text: newState !== null && isSame ? stateWords(newState) : VERSION_OF_NOW,
            again: isSame ? 'loaded' : undefined,
          },
    );
    // `busy`: a version that came during a save is looked at when the save is over
  }, [program, base, dirty, busy, theirs, show]);

  // After a conflict and "Go on editing", the person can take back all that they changed. Then nothing is left to choose, and
  // the page shows the version of now and says it: "Everything is saved" is never about a version that is gone
  useEffect(() => {
    if (theirs === null || dirty || conflictOpen || running.current) {
      return;
    }
    const isNewer = program !== null && program.cuid === theirs.cuid && (program.version ?? 0) > (theirs.version ?? 0);
    const now = isNewer ? program : theirs;
    const { saved } = afterSave(base.draft, base.draft, draftOf(now));
    setTheirs(null);
    show({ program: now, draft: saved }, saved, { text: VERSION_OF_NOW });
    stayOn(now, true);
  }, [theirs, dirty, conflictOpen, busy, program, base, show, stayOn]);

  const fail = (text: string, place?: EditorPlace, planUrl?: string) => {
    setNote({ kind: 'error', text, planUrl });
    if (place !== undefined) {
      goTo(place);
    }
  };

  /**
   * What the plan of the community does not give, as it is now: the notice of the page is as old as the page, and an answer of the
   * server can know better (#1910). A reload that is refused changes nothing: the program can be gone, and the page of an error would
   * take the place of what the person writes
   */
  const readNoticeAgain = () => router.reload({ only: ['closed_gates'], onHttpException: () => false, onNetworkError: () => false });
  const isAboutThePlan = ({ status, isRule }: Extract<ApiResult<never>, { ok: false }>) =>
    status === HttpStatus.FORBIDDEN && isRule === true;

  const refused = (result: Extract<ApiResult<never>, { ok: false }>, sent: ProgramDraft, isNew: boolean) => {
    if (isAboutThePlan(result)) {
      readNoticeAgain();
    }
    const steps = refusedSteps(result.errors, sent);
    const stageWords = refusedStageWords(result.errors, sent.stages);
    const [stageWord] = stageWords;
    setStepErrors(steps);
    setStageErrors(stageWords);
    const field = WORDS.find((name) => result.errors[name]?.[0] !== undefined);
    if (field !== undefined) {
      form.setError(field, { type: 'server', message: field === 'emoji' ? 'Choose another emoji.' : (result.errors[field]?.[0] ?? '') });
    }
    const doorWords = refusedDoor(result.errors);
    setDoorErrors(doorWords);
    setIsGone(!isNew && result.status === HttpStatus.NOT_FOUND);
    const nextWords = refusedNext(result.errors, sent.next);
    setNextErrors(nextWords);
    const [first] = steps.values();
    if (field === undefined && stageWord) {
      fail(`Not saved: ${stageWord[1]}`, stageWord[0]);
      return;
    }
    const doorWord = firstDoorError(doorWords);
    if (field === undefined && first === undefined && doorWord) {
      fail(`Not saved: ${doorWord[1]}`, doorWord[0]);
      return;
    }
    const [nextWord] = nextWords;
    if (field === undefined && first === undefined && nextWord) {
      fail(`Not saved: ${nextWord[1]}`, { next: nextWord[0] });
      return;
    }
    fail(
      field === undefined && first
        ? steps.size === 1
          ? `Not saved: ${first.text}`
          : `Not saved: ${steps.size} steps need a repair.`
        : saveRefusalText(result, isNew),
      field ?? firstOf(steps),
      result.planUrl,
    );
  };

  const versionOf = ({ version }: Program) => (version === undefined ? {} : { expected_version: version });

  // Gives CONFLICT when the window of a conflict is open now
  const send = async (
    sent: ProgramDraft,
    from: Base,
    publish: boolean,
    savedText: string,
    isSecond = false,
  ): Promise<typeof CONFLICT | void> => {
    const parts = changedParts(from.draft, sent);
    const input = inputOf(sent, parts);
    const result: ApiReplaceResult<Program> =
      from.program === null
        ? await programs.create(community.cuid, { ...input, title: sent.words.title.trim() })
        : await programs.update(community.cuid, from.program.cuid, {
            ...input,
            ...versionOf(from.program),
          });

    if (!result.ok) {
      const now = result.current;
      if (result.status !== HttpStatus.CONFLICT || now === undefined) {
        refused(result, sent, from.program === null);
        return;
      }
      if (changedParts(from.draft, draftOf(now)).length === 0 && stateOf(now) === stateOf(from.program)) {
        // The other manager changed something and put it back: there is nothing to choose. One new try, never a loop
        if (isSecond) {
          fail('Not saved: this program is being saved in another place too. Your changes are still here. Try again.');
          return;
        }
        return send(sent, { program: now, draft: afterSave(from.draft, from.draft, draftOf(now)).saved }, publish, savedText, true);
      }
      setTheirs(now);
      setConflictOpen(true);
      fail('Not saved: this program was changed in another place. Your changes are still here.');
      return CONFLICT;
    }

    // Before the publication: what the person writes while it runs is then a change of the saved program
    const saved = result.data;
    const next = afterSave(sent, latest.current, draftOf(saved));
    setTheirs(null);
    setIsGone(false);
    show({ program: saved, draft: next.saved }, next.now, { again: 'saved' });
    stayOn(saved);
    if (hasNotice) {
      readNoticeAgain();
    }
    if (!publish) {
      setNote({ kind: 'saved', text: savedWords(savedText, next.saved) });
      return;
    }
    // An archived program that did not come back is archived still
    const saidSaved = stateOf(saved) === 'archived' ? 'Saved.' : 'Saved as a draft.';
    // A page can be deleted since the program was loaded: the answer of the save knows it
    const [stillMissing] = missingOf(next.saved);
    if (stillMissing) {
      setAsked(true);
      fail('Saved, but not published yet.', stillMissing.at);
      return;
    }
    if (!(await mayPublish(saved))) {
      setNote({ kind: 'saved', text: `${saidSaved} Not published yet.` });
      return;
    }
    // The version that the person saw and the check read, and no other one
    const published = await programs.publish(community.cuid, saved.cuid, versionOf(saved));
    if (!published.ok) {
      const now = published.current;
      if (published.status === HttpStatus.CONFLICT && now !== undefined) {
        setTheirs(now);
        setConflictOpen(true);
        fail(`${saidSaved} Not published: this program was changed in another place.`);
        return CONFLICT;
      }
      if (published.isRule) {
        if (isAboutThePlan(published)) {
          readNoticeAgain();
        }
        // The message of a program that cannot be published is general: its fields say what to do
        const [line] = Object.values(published.errors).flat();
        fail(`${saidSaved} Not published: ${line ?? published.message}`, undefined, published.planUrl);
        return;
      }
      fail(`${saidSaved} ${published.status === 0 ? 'Not published: no connection.' : published.message}`);
      return;
    }
    const shown: Program = {
      ...saved,
      state: published.data.state ?? 'published',
      published_at: published.data.published_at,
      ...versionAfter(saved, published.data),
    };
    setBase(({ draft: was }) => ({ program: shown, draft: was }));
    stayOn(shown);
    if (hasNotice) {
      readNoticeAgain();
    }
    setAsked(false);
    setNote({ kind: 'saved', text: savedWords('Published', next.saved) });
    // The bar has the word and the way to the page: a message would cover it. "Publish" goes away: "Save" takes its place
    goTo('save');
  };

  // The words of a save, and whether the person wrote something while it ran
  const savedWords = (text: string, saved: ProgramDraft): string =>
    changedParts(saved, latest.current).length === 0 ? text : `${text}${text.endsWith('.') ? '' : '.'} Your last changes are not saved yet`;

  const run = async (kind: 'save' | 'publish', task: () => Promise<unknown>): Promise<unknown> => {
    if (running.current) {
      return undefined;
    }
    running.current = true;
    setBusy(kind);
    setNote(null);
    setStepErrors(new Map());
    setStageErrors(new Map());
    setDoorErrors({});
    setNextErrors(new Map());
    try {
      return await task();
    } finally {
      running.current = false;
      setBusy(null);
    }
  };

  /**
   * What the page can say before it asks the server. True: the save can go
   */
  const isReady = async (publish: boolean, staysPublic = isPublic): Promise<boolean> => {
    if (publish || staysPublic) {
      const first = missingOf(draft, base.draft.door).find((line) => publish || line.onlyToPublish !== true);
      // Nothing is missing: what the person adds next is not red before they write
      setAsked(first !== undefined);
      if (first) {
        if (publish) {
          setNote(null);
          goTo(first.at);
        } else {
          fail(`Not saved: a published program needs this. ${first.text}`, first.at);
        }
        return false;
      }
    }
    if (!(await form.trigger())) {
      const field = WORDS.find((name) => programWordsSchema.shape[name].safeParse(words[name]).success === false);
      fail(
        field === 'title' && words.title.trim().length < 3 ? 'Not saved: write a title first.' : 'Not saved: a text is too long.',
        field,
      );
      return false;
    }
    const long = longStageWords(path.stages);
    setStageErrors(long);
    const [firstLong] = long.keys();
    if (firstLong !== undefined) {
      fail('Not saved: a text is too long.', firstLong);
      return false;
    }
    const wrong = new Map(
      path.steps.flatMap((step) => {
        const error = stepErrorOf(step);
        return error === null ? [] : [[step.key, error] as const];
      }),
    );
    setStepErrors(wrong);
    const firstWrong = firstOf(wrong);
    if (firstWrong !== undefined) {
      fail(wrong.size === 1 ? 'Not saved: one step needs a repair.' : `Not saved: ${wrong.size} steps need a repair.`, firstWrong);
      return false;
    }
    const wrongDoor = doorErrorsOf(door);
    setDoorErrors(wrongDoor);
    const firstOfDoor = firstDoorError(wrongDoor);
    if (firstOfDoor) {
      fail(`Not saved: ${firstOfDoor[1]}`, firstOfDoor[0]);
      return false;
    }
    const wrongNext = nextErrorsOf(next);
    setNextErrors(wrongNext);
    const [firstNext] = wrongNext;
    if (firstNext) {
      fail(`Not saved: ${firstNext[1]}`, { next: firstNext[0] });
      return false;
    }
    return true;
  };

  const save = async (publish: boolean): Promise<void> => {
    if (running.current || !(await isReady(publish))) {
      return;
    }
    if (!publish && !dirty) {
      setNote({ kind: 'saved', text: 'Everything is saved' });
      return;
    }
    await run(publish ? 'publish' : 'save', () => send(draft, base, publish, 'Saved'));
  };

  /**
   * The program is not there any more: the same words and steps again, as a new program
   */
  const saveAsNew = async (): Promise<void> => {
    if (running.current || !(await isReady(false, false))) {
      return;
    }
    const { draft: again, lost } = asNewProgram(draft);
    const from: Base = { program: null, draft: EMPTY_DRAFT };
    setGoneCuid(readDraft(draftKey(account, community.cuid, null)) === null ? null : (base.program?.cuid ?? null));
    setIsGone(false);
    show(from, again);
    const left =
      lost === 0
        ? ''
        : ` ${countOf(lost, 'step')} ${lost === 1 ? 'has' : 'have'} no page that you can open, and ${lost === 1 ? 'is' : 'are'} not in it.`;
    await run('save', () => send(again, from, false, `Saved as a new program. It is a draft.${left}`));
    goTo('save');
  };

  /**
   * The answer to a conflict: what this person changed goes on top of the version of the other manager. Without a change of
   * this person, the page only shows that version
   */
  const saveOverTheirs = async (replaces: boolean): Promise<void> => {
    if (theirs === null) {
      return;
    }
    const theirDraft = afterSave(base.draft, base.draft, draftOf(theirs)).saved;
    const from: Base = { program: theirs, draft: theirDraft };
    const { draft: merged } = mergeMine(base.draft, draft, theirDraft);
    setConflictOpen(false);
    setTheirs(null);
    show(from, merged);
    if (changedParts(theirDraft, merged).length === 0) {
      setNote({ kind: 'saved', text: 'This is the version of now' });
      stayOn(theirs, true);
    } else {
      const ended = await run('save', () =>
        send(merged, from, false, replaces ? 'Saved. Your version replaced the other one' : 'Saved, with the changes from the other place'),
      );
      if (ended === CONFLICT) {
        // The window is open again, and it has the focus
        return;
      }
    }
    goTo('save');
  };

  /**
   * Take the program away from the members. What is not saved stays in the page. The text is why it did not work
   */
  const unpublish = async (): Promise<string | undefined> => {
    const stored = base.program;
    if (stored === null || running.current) {
      return undefined;
    }
    // A version that the live event brings before the answer waits for it
    running.current = true;
    const result = await programs.unpublish(community.cuid, stored.cuid);
    running.current = false;
    if (!result.ok) {
      // A version that came in the meantime is looked at now
      setBase((was) => ({ ...was }));
      return result.status === 0 ? 'No connection. The members still see the program.' : result.message;
    }
    // The state only: another manager can have changed the rest, and the next save says it
    const draftAgain: Program = { ...stored, state: result.data.state ?? 'draft', ...versionAfter(stored, result.data) };
    setBase(({ draft: was }) => ({ program: draftAgain, draft: was }));
    setAsked(false);
    setNote(null);
    stayOn(draftAgain, true);
    return undefined;
  };

  /**
   * Nobody new can start it. The people who started it go on, so a word of the page stays as it is
   */
  const archive = async (): Promise<string | undefined> => {
    const stored = base.program;
    if (stored === null || running.current) {
      return undefined;
    }
    running.current = true;
    const result = await programs.archive(community.cuid, stored.cuid);
    running.current = false;
    if (!result.ok) {
      setBase((was) => ({ ...was }));
      return result.status === 0 ? 'No connection. The program is not archived.' : result.message;
    }
    const archived: Program = { ...stored, state: 'archived', archived: true, start_here_for: null, ...versionAfter(stored, result.data) };
    setBase(({ draft: was }) => ({ program: archived, draft: { ...was, words: { ...was.words, start_here_for: '' } } }));
    form.setValue('start_here_for', '');
    setAsked(false);
    setNote(null);
    stayOn(archived, true);
    return undefined;
  };
  const sayArchived = () => setNote((was) => was ?? { kind: 'saved', text: savedWords('Archived. Nobody new can start it.', base.draft) });

  /**
   * The bar says it, as for a publication: a message would cover the bar. What came in the meantime is newer, so it stays
   */
  const sayBackToDraft = () =>
    setNote((was) => was ?? { kind: 'saved', text: savedWords('Back to draft. The members do not see it any more.', base.draft) });

  /**
   * The text is why it did not work
   */
  const remove = async (): Promise<string | undefined> => {
    if (base.program === null) {
      return undefined;
    }
    const result = await programs.remove(community.cuid, base.program.cuid);
    if (!result.ok && result.status !== HttpStatus.NOT_FOUND) {
      return result.status === 0 ? 'No connection. Nothing was deleted.' : result.message;
    }
    forgetDraft(key);
    leaveWithoutQuestion(route(PROGRAMS_URL, { communitySlug: community.slug }), { replace: true });
    showToast(
      result.ok ? { severity: 'success', summary: 'The program is deleted.' } : { severity: 'info', summary: PROGRAM_WORDS.programGone },
    );
    return undefined;
  };

  return {
    draft,
    base,
    state,
    isPublic,
    dirty,
    path,
    note,
    busy,
    asked,
    missing: missingOf(draft, base.draft.door),
    wordErrors: form.formState.errors,
    stepErrors,
    stageErrors,
    doorErrors,
    nextErrors,
    changeNext: (now: NextDraft) => {
      setNote(null);
      setNextErrors(new Map());
      setNext(now);
    },
    archive,
    sayArchived,
    write: (word: keyof ProgramWords, value: string) => {
      setNote(null);
      form.clearErrors(word);
      form.setValue(word, value);
    },
    changeDoor: (changes: Partial<DoorDraft>) => {
      setNote(null);
      setDoorErrors((was) =>
        'who' in changes ? {} : (Object.fromEntries(Object.entries(was).filter(([field]) => !(field in changes))) as DoorErrors),
      );
      setDoor((was) => ({ ...was, ...changes }));
    },
    changePath: (action: PathAction) => {
      setNote(null);
      if ('key' in action) {
        setStepErrors((was) => (was.has(action.key) ? new Map([...was].filter(([key]) => key !== action.key)) : was));
      }
      if (action.do === 'edit stage') {
        const written = Object.keys(action.changes).map((word) => stageFieldId({ key: action.stage }, word as StageWord));
        setStageErrors((was) => new Map([...was].filter(([field]) => !written.includes(field))));
      }
      change(action);
    },
    save,
    /**
     * Undefined while the program is there
     */
    saveAsNew: isGone ? saveAsNew : undefined,
    kept: { isThere: kept !== null, answer: answerKept, forget: () => forgetDraft(key) },
    conflict: {
      open: conflictOpen,
      theirs: theirs === null ? null : draftOf(theirs),
      // Said when the state is not the one that this person began with
      stateText: theirs === null || stateOf(theirs) === (base.loadedState ?? state) ? undefined : stateWords(stateOf(theirs) ?? 'draft'),
      show: () => setConflictOpen(true),
      close: () => setConflictOpen(false),
      resolve: saveOverTheirs,
    },
    unpublish,
    sayBackToDraft,
    remove,
  };
}
