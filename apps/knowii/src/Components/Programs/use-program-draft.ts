import { useCallback, useEffect, useLayoutEffect, useReducer, useRef, useState } from 'react';
import { zodResolver } from '@hookform/resolvers/zod';
import { router } from '@inertiajs/react';
import type { ApiReplaceResult, ApiResult, Community, Program, ProgramState, ProgramWords } from '@knowii/common';
import { EDIT_PROGRAM_URL, HttpStatus, knowiiApiClient, PROGRAM_URL, PROGRAMS_URL, programWordsSchema, useAppData } from '@knowii/common';
import { useForm, useWatch } from 'react-hook-form';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import { addressOfNewItem } from '@/same-page';
import type { Missing, PathAction, ProgramDraft, StepError, StepField } from './path-editor';
import {
  afterSave,
  changedParts,
  draftOf,
  EMPTY_DRAFT,
  inputOf,
  mergeMine,
  missingOf,
  pathOf,
  pathReducer,
  refusedSteps,
  stepErrorOf,
} from './path-editor';

const programs = knowiiApiClient.communities.programs;

/**
 * Where the person goes to repair something, or after an action that takes their button away
 */
export type EditorPlace = Missing['at'] | 'emoji' | 'description' | 'save' | { step: string; field: StepField };

/**
 * What the last save did
 */
export interface SaveNote {
  kind: 'saved' | 'error';
  text: string;
}

/**
 * The version of the server that the page shows, with its keys: what the person changed is the difference with it
 */
interface Base {
  program: Program | null;
  draft: ProgramDraft;
}

/**
 * The words that say why a save did not work. What the person wrote is still in the page in each case
 */
function refusalText({ status, message }: Extract<ApiResult<never>, { ok: false }>): string {
  switch (status) {
    case 0:
      return 'Not saved: no connection. Your changes are still here.';
    case HttpStatus.UNAUTHORIZED:
      return 'Not saved: you are signed out. Sign in again in another tab, then save here.';
    case HttpStatus.FORBIDDEN:
      return 'Not saved: you can no longer change the programs of this community. Your changes are still here.';
    case HttpStatus.NOT_FOUND:
      return 'Not saved: this program was deleted. Your changes are still here.';
    default:
      return `Not saved: ${message}`;
  }
}

function firstOf(errors: ReadonlyMap<string, StepError>): EditorPlace | undefined {
  const [first] = errors;
  return first && { step: first[0], field: first[1].field };
}

export interface UseProgramDraftOptions {
  community: Pick<Community, 'cuid' | 'slug'>;
  /**
   * The program of the page. Null: a new one, which the first save creates
   */
  program: Program | null;
  goTo: (place: EditorPlace) => void;
}

/**
 * The program while a person changes it (#1863): the words, the path with its history, and the saves. Nothing is sent before
 * the person saves, and what they wrote stays in the page after each refusal and while a save runs.
 */
export function useProgramDraft({ community, program, goTo }: UseProgramDraftOptions) {
  const { showToast } = useAppData();
  const [base, setBase] = useState<Base>(() => ({ program, draft: program === null ? EMPTY_DRAFT : draftOf(program) }));
  const form = useForm<ProgramWords>({ resolver: zodResolver(programWordsSchema), defaultValues: base.draft.words });
  const words = useWatch({ control: form.control }) as ProgramWords;
  const [path, change] = useReducer(pathReducer, base.draft.steps, pathOf);
  const [note, setNote] = useState<SaveNote | null>(null);
  const [busy, setBusy] = useState<'save' | 'publish' | null>(null);
  const [stepErrors, setStepErrors] = useState<ReadonlyMap<string, StepError>>(new Map());
  // The person asked to publish: from now on the page says what is missing
  const [asked, setAsked] = useState(false);
  // The version of another manager that refused the last save
  const [theirs, setTheirs] = useState<Program | null>(null);
  const [conflictOpen, setConflictOpen] = useState(false);

  const draft: ProgramDraft = { words, steps: path.steps };
  const state: ProgramState | null = base.program === null ? null : (base.program.state ?? 'draft');
  const isPublic = state !== null && state !== 'draft';
  const dirty = changedParts(base.draft, draft).length > 0;

  // What the page holds when the answer of a save comes, and one save at a time
  const latest = useRef(draft);
  const running = useRef(false);
  useLayoutEffect(() => {
    latest.current = draft;
  });

  const show = useCallback(
    (next: Base, now: ProgramDraft, text?: string) => {
      setBase(next);
      if (text !== undefined) {
        setNote({ kind: 'saved', text });
      }
      form.reset(now.words);
      change({ do: 'load', steps: now.steps });
    },
    [form],
  );

  /**
   * The address and the page of the history follow the save: a reload and "Back" show the program as it is saved
   */
  const stayOn = (saved: Program) => {
    const url = route(EDIT_PROGRAM_URL, { communitySlug: community.slug, programSlug: saved.slug });
    addressOfNewItem(window.location.pathname, url);
    router.replace({ url, props: (current) => ({ ...current, program: saved }), preserveState: true, preserveScroll: true });
  };

  // The shell loads the program again after a live event. Without changes of the person, the page shows the new version. With
  // changes, nothing moves under their hands: the next save says what another manager changed
  const applied = useRef(program);
  useEffect(() => {
    const isKnown = applied.current === program;
    applied.current = program;
    const [shown, now] = [base.program?.version ?? 0, program?.version ?? 0];
    if (isKnown || program === null || running.current || dirty || program === base.program || now < shown) {
      return;
    }
    const next = afterSave(base.draft, base.draft, draftOf(program));
    show(
      { program, draft: next.saved },
      next.saved,
      now > shown ? 'Another manager changed this program: this is the version of now' : undefined,
    );
  }, [program, base, dirty, show]);

  const fail = (text: string, place?: EditorPlace) => {
    setNote({ kind: 'error', text });
    if (place !== undefined) {
      goTo(place);
    }
  };

  const refused = (result: Extract<ApiResult<never>, { ok: false }>, sent: ProgramDraft) => {
    const steps = refusedSteps(result.errors, sent.steps);
    setStepErrors(steps);
    const field = (['title', 'emoji', 'outcome', 'description'] as const).find((name) => result.errors[name]?.[0] !== undefined);
    if (field !== undefined) {
      form.setError(field, { type: 'server', message: field === 'emoji' ? 'Choose another emoji.' : (result.errors[field]?.[0] ?? '') });
    }
    fail(refusalText(result), field ?? firstOf(steps));
  };

  const send = async (sent: ProgramDraft, from: Base, publish: boolean, savedText: string, isSecond = false): Promise<void> => {
    const parts = changedParts(from.draft, sent);
    const input = inputOf(sent, parts, from.program?.stages?.[0]?.cuid);
    const result: ApiReplaceResult<Program> =
      from.program === null
        ? await programs.create(community.cuid, { ...input, title: sent.words.title.trim() })
        : await programs.update(community.cuid, from.program.cuid, {
            ...input,
            ...(from.program.version === undefined ? {} : { expected_version: from.program.version }),
          });

    if (!result.ok) {
      const now = result.current;
      if (result.status !== HttpStatus.CONFLICT || now === undefined) {
        refused(result, sent);
        return;
      }
      if (changedParts(from.draft, draftOf(now)).length === 0) {
        // The other manager changed something and put it back: there is nothing to choose. One new try, never a loop
        if (isSecond) {
          fail('Not saved: another manager is saving this program too. Your changes are still here. Try again.');
          return;
        }
        await send(sent, { program: now, draft: afterSave(from.draft, from.draft, draftOf(now)).saved }, publish, savedText, true);
        return;
      }
      setTheirs(now);
      setConflictOpen(true);
      fail('Not saved: another manager changed this program. Your changes are still here.');
      return;
    }

    const next = afterSave(sent, latest.current, draftOf(result.data));
    let saved = result.data;
    const settle = () => {
      setTheirs(null);
      show({ program: saved, draft: next.saved }, next.now);
      stayOn(saved);
    };
    if (!publish) {
      settle();
      setNote({ kind: 'saved', text: savedText });
      return;
    }
    // A page can be deleted since the program was loaded: the answer of the save knows it
    const [stillMissing] = missingOf(next.saved);
    if (stillMissing) {
      settle();
      fail('Saved, but not published yet.', stillMissing.at);
      return;
    }
    const published = await programs.publish(community.cuid, saved.cuid);
    if (published.ok) {
      saved = { ...saved, state: published.data.state ?? 'published', published_at: published.data.published_at };
    }
    settle();
    if (!published.ok) {
      const [line] = Object.values(published.errors).flat();
      fail(
        published.status === 0
          ? 'Saved as a draft. Not published: no connection.'
          : `Saved as a draft. Not published: ${line ?? published.message}`,
      );
      return;
    }
    setAsked(false);
    setNote({ kind: 'saved', text: 'Published' });
    showToast({
      severity: 'success',
      summary: 'Published. Every member can see it now.',
      action: { label: 'Open the program', href: route(PROGRAM_URL, { communitySlug: community.slug, programSlug: saved.slug }) },
    });
    // "Publish" goes away: "Save" takes its place
    goTo('save');
  };

  const run = async (kind: 'save' | 'publish', task: () => Promise<void>): Promise<void> => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(kind);
    setNote(null);
    setStepErrors(new Map());
    try {
      await task();
    } finally {
      running.current = false;
      setBusy(null);
    }
  };

  /**
   * What the page can say before it asks the server. True: the save can go
   */
  const isReady = async (publish: boolean): Promise<boolean> => {
    if (publish || isPublic) {
      setAsked(true);
      const first = missingOf(draft).find((line) => publish || line.onlyToPublish !== true);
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
      const field = (['title', 'emoji', 'outcome', 'description'] as const).find(
        (name) => programWordsSchema.shape[name].safeParse(words[name]).success === false,
      );
      fail(
        field === 'title' && words.title.trim().length < 3 ? 'Not saved: write a title first.' : 'Not saved: a text is too long.',
        field,
      );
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
    latest.current = merged;
    if (changedParts(theirDraft, merged).length === 0) {
      setNote({ kind: 'saved', text: 'This is the version of the other manager' });
      stayOn(theirs);
    } else {
      await run('save', () =>
        send(merged, from, false, replaces ? 'Saved. Your version replaced theirs' : 'Saved, with the changes of the other manager'),
      );
    }
    goTo('save');
  };

  /**
   * Take the program away from the members. What is not saved stays in the page
   */
  const unpublish = async (): Promise<void> => {
    const stored = base.program;
    if (stored === null || running.current) {
      return;
    }
    const result = await programs.unpublish(community.cuid, stored.cuid);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.status === 0 ? 'No connection. The members still see the program.' : result.message });
      return;
    }
    // The state only: another manager can have changed the rest, and the next save says it
    const draftAgain: Program = { ...stored, state: result.data.state ?? 'draft' };
    setBase((was) => ({ ...was, program: draftAgain }));
    setAsked(false);
    setNote(null);
    stayOn(draftAgain);
    showToast({ severity: 'success', summary: 'Back to draft. The members do not see it any more.' });
  };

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
    leaveWithoutQuestion(route(PROGRAMS_URL, { communitySlug: community.slug }), { replace: true });
    showToast({ severity: 'success', summary: 'The program is deleted.' });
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
    missing: missingOf(draft),
    wordErrors: form.formState.errors,
    stepErrors,
    write: (word: keyof ProgramWords, value: string) => {
      setNote(null);
      form.clearErrors(word);
      form.setValue(word, value);
    },
    changePath: (action: PathAction) => {
      setNote(null);
      if ('key' in action) {
        setStepErrors((was) => (was.has(action.key) ? new Map([...was].filter(([key]) => key !== action.key)) : was));
      }
      change(action);
    },
    save,
    conflict: {
      open: conflictOpen,
      theirs: theirs === null ? null : draftOf(theirs),
      show: () => setConflictOpen(true),
      close: () => setConflictOpen(false),
      resolve: saveOverTheirs,
    },
    unpublish,
    remove,
  };
}
