import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, FreePreviewChange, Program, ProgramPageAccess } from '@knowii/common';
import { HttpStatus, knowiiApiClient, useSocket } from '@knowii/common';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import type { EditStep } from './path-editor';
import { counts } from './path-editor';
import { countOf } from './program-words';

/**
 * The steps that the editor offers to make free together. WARNING: aligned with FIRST_STEPS (ProgramCheck.php)
 */
export const FIRST_FREE_STEPS = 3;

export const MAKE_FIRST_FREE = `Make the first ${FIRST_FREE_STEPS} steps free`;

export const kindOf = (step: Pick<EditStep, 'type'>): 'lesson' | 'page' | null =>
  step.type === 'lesson' || step.type === 'page' ? step.type : null;

type AccessOf = (step: EditStep) => ProgramPageAccess | undefined;

/**
 * Whether this person can make the step free, or take that back. The server says it
 */
export const canChange = (step: EditStep, access: ProgramPageAccess | undefined): boolean =>
  !step.gone && kindOf(step) !== null && step.page !== undefined && access?.can_set_free_preview === true;

/**
 * Of the first steps that count, the ones that can become free
 */
export const firstToFree = (steps: EditStep[], accessOf: AccessOf): string[] =>
  steps
    .filter(counts)
    .slice(0, FIRST_FREE_STEPS)
    .flatMap((step) => (canChange(step, accessOf(step)) && accessOf(step)?.access !== 'free' && step.page ? [step.page.cuid] : []));

/**
 * What stays when a program goes, or goes back to draft: the mark is on the lesson. Null without a free step
 */
export const staysFreeText = (steps: EditStep[], accessOf: AccessOf): string | null => {
  const kinds = new Set(steps.flatMap((step) => (!step.gone && accessOf(step)?.access === 'free' ? [kindOf(step)] : [])));
  const names = [...(kinds.has('lesson') ? ['lessons'] : []), ...(kinds.has('page') ? ['pages'] : [])].join(' and ');
  return names === '' ? null : `The free ${names} stay free. You can change this on each of them.`;
};

/**
 * What the last press on the switch of a step did
 */
export interface FreeNote {
  text: string;
  isError: boolean;
  /**
   * The space has as many as it can: the way out is in the space
   */
  isLimit?: boolean;
}

/**
 * Why a change of several did not work. `cuid`: the page that the server did not take
 */
export interface FreeRefusal {
  text: string;
  cuid?: string;
}

export interface FreePreviews {
  accessOf: AccessOf;
  /**
   * Some steps are open for a member without access, and some are not: only then a row says "open to every member"
   */
  isMixed: boolean;
  /**
   * The cuid of a page whose mark is on its way
   */
  busy: string | null;
  notes: ReadonlyMap<string, FreeNote>;
  set: (step: EditStep, isFree: boolean) => Promise<void>;
  /**
   * Several at once, all or none. When it did not work because of one page, the program of now is there with the answer
   */
  setMany: (changes: FreePreviewChange[]) => Promise<FreeRefusal | undefined>;
  /**
   * Whether the target of a step was deleted, or closed for this person, since the editor got it
   */
  lostOf: (step: EditStep) => 'deleted' | 'closed' | null;
  /**
   * What the last change of several did, with its opposite
   */
  last: { text: string; back: FreePreviewChange[]; turn: number } | null;
  /**
   * How many times a mark changed since the editor opened, here or in another place: the check is then an old one
   */
  changes: number;
  /**
   * Ask the server for the marks of the steps that are not saved
   */
  refresh: () => Promise<void>;
}

type Marks = ReadonlyMap<string, ProgramPageAccess>;
interface Known {
  of: Program | null;
  marks: Marks;
  changes: number;
}

/**
 * The page of a step, else the step: two steps never have the same page
 */
const keyOf = (step: EditStep): string => step.page?.cuid ?? step.cuid ?? step.key;

const marksIn = (program: Program | null): Marks =>
  new Map(
    (program?.stages ?? [])
      .flatMap((stage) => stage.steps)
      .flatMap((step) =>
        step.page_access ? [[step.target?.type === 'page' ? step.target.cuid : step.cuid, step.page_access] as const] : [],
      ),
  );

const withNewer = (known: Known, newer: Marks): Known => ({
  ...known,
  marks: new Map([...known.marks, ...newer]),
  changes:
    known.changes + ([...newer].some(([key, { access }]) => known.marks.has(key) && known.marks.get(key)?.access !== access) ? 1 : 0),
});

const refusalOf = ({ status, message }: Extract<ApiResult<never>, { ok: false }>): string =>
  status === HttpStatus.UNPROCESSABLE_ENTITY
    ? message
    : status === 0
      ? 'The free preview did not change: no connection. Try again.'
      : FREE_PREVIEW_WORDS.didNotChange;

/**
 * The page of a refusal: the server gives its place in the request, "pages.1"
 */
const refusedPage = ({ errors }: Extract<ApiResult<never>, { ok: false }>, changes: FreePreviewChange[]): string | undefined => {
  const place = Object.keys(errors).flatMap((field) => /^pages\.(\d+)$/.exec(field)?.[1] ?? [])[0];
  return place === undefined ? undefined : changes[Number(place)]?.cuid;
};

const LIST_LIMIT = 100;

/**
 * The free lessons and pages of a program while a person edits it (#1881, free-preview.md, 9.1). A mark belongs to the lesson and
 * acts at once, so nothing of it is in the draft, in "Undo" of the bar or in "Save". It also works for a step that is not saved.
 * What the server said last counts: the answer of a change, the program after a live event, or the list of the free previews
 */
export function useFreePreviews({
  community,
  program,
  steps,
}: {
  community: Pick<Community, 'cuid'>;
  /**
   * The program of the page: the shell loads it again after a live event
   */
  program: Program | null;
  steps: EditStep[];
}): FreePreviews {
  const [stored, setStored] = useState<Known>(() => ({ of: program, marks: marksIn(program), changes: 0 }));
  let known = stored;
  if (stored.of !== program) {
    known = { ...withNewer(stored, marksIn(program)), of: program };
    setStored(known);
  }
  const [wanted, setWanted] = useState<ReadonlyMap<string, boolean>>(new Map());
  const [notes, setNotes] = useState<ReadonlyMap<string, FreeNote>>(new Map());
  const [last, setLast] = useState<FreePreviews['last']>(null);
  const running = useRef(false);
  // Something changed in another place, and the page of after that did not come yet
  const heard = useRef(false);

  // The steps that the program of the page does not have: only the list of the free previews knows their marks
  const inProgram = useMemo(() => marksIn(program), [program]);
  const others = useRef<Marks>(new Map());
  useEffect(() => {
    others.current = new Map([
      ...steps.flatMap((step) =>
        kindOf(step) !== null && step.access && !inProgram.has(keyOf(step)) ? [[keyOf(step), step.access] as const] : [],
      ),
      ...[...known.marks].filter(([key]) => !inProgram.has(key)),
    ]);
  });
  const lastList = useRef(0);
  const refresh = async (): Promise<void> => {
    const turn = ++lastList.current;
    const free = new Set<string>();
    for (let offset = 0; ; offset += LIST_LIMIT) {
      const answer = await knowiiApiClient.communities.freePreviews.list(community.cuid, LIST_LIMIT, offset);
      if (!answer.ok || turn !== lastList.current) {
        return;
      }
      answer.data.items.forEach(({ cuid }) => free.add(cuid));
      if (answer.data.pagination.nextOffset === null) {
        break;
      }
    }
    const newer = new Map(
      [...others.current].map(([key, access]) => [
        key,
        // A mark in a space that every member opens is not in the list, and says nothing
        access.access === 'members'
          ? access
          : { ...access, access: free.has(key) ? ('free' as const) : access.access === 'free' ? ('hidden' as const) : access.access },
      ]),
    );
    setStored((was) => withNewer(was, newer));
  };

  useSocket({
    channel: { type: 'community', communityCuid: community.cuid },
    event: 'community.space_tree.changed',
    callback: () => {
      heard.current = true;
      if (others.current.size > 0) {
        void refresh();
      }
    },
  });
  useEffect(() => {
    if (!running.current) {
      heard.current = false;
    }
  }, [program]);

  const accessOf: AccessOf = (step) => {
    const key = keyOf(step);
    const access = known.marks.get(key) ?? step.access;
    const isWanted = wanted.get(key);
    return access === undefined || isWanted === undefined ? access : { ...access, access: isWanted ? 'free' : 'hidden' };
  };

  const send = async (changes: FreePreviewChange[]): ReturnType<typeof knowiiApiClient.communities.freePreviews.change> => {
    running.current = true;
    setWanted(new Map(changes.map(({ cuid, free_preview }) => [cuid, free_preview])));
    const answer = await knowiiApiClient.communities.freePreviews.change(community.cuid, changes);
    running.current = false;
    // A list that was asked before this answer does not know it
    lastList.current++;
    setWanted(new Map());
    if (answer.ok) {
      setStored((was) => withNewer(was, new Map(answer.data.map(({ cuid, page_access }) => [cuid, page_access]))));
    }
    if (heard.current) {
      // Another person changed something at the same time: the page that comes can be of before this answer, so one more after it
      heard.current = false;
      if (program !== null) {
        router.reload({ only: ['program'] });
      }
      if (others.current.size > 0) {
        void refresh();
      }
    }
    return answer;
  };

  const set = async (step: EditStep, isFree: boolean): Promise<void> => {
    const cuid = step.page?.cuid;
    const kind = kindOf(step);
    if (cuid === undefined || kind === null || running.current) {
      return;
    }
    setNotes((was) => new Map([...was].filter(([key]) => key !== cuid)));
    const answer = await send([{ cuid, free_preview: isFree }]);
    const note: FreeNote = answer.ok
      ? { text: isFree ? FREE_PREVIEW_WORDS.isFree(kind) : FREE_PREVIEW_WORDS.notFree(kind), isError: false }
      : { text: refusalOf(answer), isError: true, isLimit: 'pages' in answer.errors };
    if (answer.ok) {
      // "Undo" of an older change of several would take back more than its words say
      setLast(null);
    }
    setNotes((was) => new Map(was).set(cuid, note));
  };

  const setMany = async (changes: FreePreviewChange[]): Promise<FreeRefusal | undefined> => {
    if (running.current) {
      return { text: FREE_PREVIEW_WORDS.didNotChange };
    }
    const answer = await send(changes);
    if (!answer.ok) {
      const cuid = refusedPage(answer, changes);
      if (cuid !== undefined && program !== null) {
        await new Promise<void>((resolve) => router.reload({ only: ['program'], onFinish: () => resolve() }));
      }
      return { text: refusalOf(answer), ...(cuid === undefined ? {} : { cuid }) };
    }
    setNotes(new Map());
    const more = changes.filter((change) => change.free_preview).length;
    const less = changes.length - more;
    const are = (count: number) => `${countOf(count, 'step')} ${count === 1 ? 'is' : 'are'}`;
    setLast((was) => ({
      text: [...(more > 0 ? [`${are(more)} free now.`] : []), ...(less > 0 ? [`${are(less)} not free any more.`] : [])].join(' '),
      back: changes.map(({ cuid, free_preview }) => ({ cuid, free_preview: !free_preview })),
      turn: (was?.turn ?? 0) + 1,
    }));
    return undefined;
  };

  const ofNow = useMemo(() => new Map((program?.stages ?? []).flatMap((stage) => stage.steps).map((step) => [step.cuid, step])), [program]);
  const lostOf: FreePreviews['lostOf'] = (step) => {
    const now = step.cuid === undefined ? undefined : ofNow.get(step.cuid);
    return step.gone || now?.gone === true ? 'deleted' : !step.canOpen || now?.can_open === false ? 'closed' : null;
  };

  return {
    accessOf,
    lostOf,
    isMixed: steps.some((step) => !step.gone && accessOf(step)?.access !== 'members'),
    busy: [...wanted.keys()][0] ?? null,
    notes,
    set,
    setMany,
    last,
    changes: known.changes,
    refresh,
  };
}
