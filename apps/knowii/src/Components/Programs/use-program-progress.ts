import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, Program, ProgramStage, ProgramStep } from '@knowii/common';
import { COMMUNITY_URL, knowiiApiClient, PROGRAM_CONTINUE_URL, useAppData } from '@knowii/common';
import type { RefusedAnswer } from '@/Components/Spaces/refused-reload';
import { handleRefusedReload, reloadWorked } from '@/Components/Spaces/refused-reload';
import { useFocusAfterRender } from '@/Components/ui';
import { cameFromHistory } from '@/history-moves';
import type { Refusal } from './mark-refusal';
import {
  isOutdated,
  isProgramClosed,
  leftProgram,
  leftToast,
  markRefusalToast,
  programAction,
  refusalText,
  refusalToast,
  showRefusal,
  triedToast,
} from './mark-refusal';
import { isComplete, isTried, nextStepOf, numberOf } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

/**
 * The steps that "I know this already" marked, and the lessons of the whole courses among them (#1865), by cuid
 */
export interface StageMarks {
  steps: string[];
  lessons: string[];
}

/**
 * What the page of a program does for the person who follows it (#1864). Every call is about their own progress
 */
export interface ProgramFollow {
  /**
   * The steps whose mark is on its way, by cuid, with the state that the person asked for: the circle answers at once
   */
  pending: Readonly<Record<string, boolean>>;
  /**
   * The step to a web address that the person opened from this page: its page is in another tab
   */
  opened: string | null;
  openedLink: (step: ProgramStep) => void;
  /**
   * What the last mark of the person on this page ended: the program, or everything that is open for them. Null: nothing
   */
  ended: 'program' | 'open' | null;
  /**
   * "Continue" waits for the marks that are on their way: it then leads past the step that the person just did
   */
  goingOn: boolean;
  /**
   * True when it waits, so the press does not open the address now
   */
  goOn: () => boolean;
  starting: boolean;
  start: () => Promise<void>;
  /**
   * Gives the program after the mark. Null: it did not work, and the person has the message
   */
  mark: (step: ProgramStep, done: boolean) => Promise<Program | null>;
  /**
   * Reads the program again: the person did something that the answer of another call holds
   */
  refresh: () => void;
  /**
   * Gives what this call marked: an undo takes back these marks only
   */
  markStage: (stageCuid: string) => Promise<ApiResult<StageMarks>>;
  unmarkStage: (stageCuid: string, marks: StageMarks) => Promise<boolean>;
  /**
   * "I have the result" of a stage (#1865). It waits in `pending` under the cuid of the stage. It ends nothing. "Continue"
   * waits for its answer, as for each change that runs, and goes to the same step with and without it. A press that comes
   * before the answer waits for it: the last wish of the person wins, as for the marks of the steps (`useMarks`)
   */
  markResult: (stage: ProgramStage, has: boolean) => Promise<void>;
  /**
   * Marks a lesson of a whole course (#1865) in the same row of changes: the program is read after it, also by the page that the
   * person opened meanwhile. False: it did not work, and the person has the message
   *
   * @param name "Lesson 3"
   */
  markLesson: (name: string, done: boolean, change: () => Promise<ApiResult<unknown>>) => Promise<boolean>;
  /**
   * Gives the message of a refusal
   */
  leave: (forget: boolean) => Promise<string | undefined>;
}

/**
 * The person started, the program is not complete, and no step is left that they can open
 */
const isAllOpenDone = (program: Program): boolean =>
  Boolean(program.progress?.started_at) && !isComplete(program) && nextStepOf(program) === null;

/**
 * The person has marks of their own to keep right: they started the program, or they try it (#1881)
 */
const isFollowed = (program: Program): boolean => Boolean(program.progress?.started_at) || isTried(program);

const isSame = (one: Program, other: Program): boolean => one === other || JSON.stringify(one) === JSON.stringify(other);

/**
 * The title of the steps: it takes the focus when the control that had it went away with its step
 */
const stepsTitle = () => document.querySelector<HTMLElement>('[data-program-steps]');

const stillEnded = (ended: ProgramFollow['ended'], now: Program): ProgramFollow['ended'] =>
  (ended === 'program' && isComplete(now)) || (ended === 'open' && isAllOpenDone(now)) ? ended : null;

/**
 * A person can open another page while a change runs, and the server can read that page before it stores the change. So the
 * page that opens reads the program again once, and also at each answer that comes after the page that asked is gone
 */
const openPages = new Set<() => void>();
let leftDuringChange = false;

/**
 * The program of the page and the progress of the person in it. The answer of the server to each change replaces the program:
 * the numbers and "Next" are always its own. The page reads the program again when the window gets the focus and when it comes
 * from the history of the tab: the person may have done a step on its own page, or in another tab. A read that began before a
 * change never takes the place of its answer.
 *
 * @param withLessons The page shows the lessons of a whole course: they are read with the program
 */
export function useProgramProgress(
  community: Pick<Community, 'cuid' | 'slug'>,
  loaded: Program,
  withLessons = false,
): { program: Program; follow: ProgramFollow } {
  const { showToast } = useAppData();
  const { programs } = knowiiApiClient.communities;
  const [program, setProgram] = useState(loaded);
  const [pending, setPending] = useState<Record<string, boolean>>({});
  const [opened, setOpened] = useState<string | null>(null);
  const [ended, setEnded] = useState<ProgramFollow['ended']>(null);
  const [goingOn, setGoingOn] = useState(false);
  const [starting, setStarting] = useState(false);
  const focusAfterRender = useFocusAfterRender();
  const mounted = useRef(true);
  // One change after the other: each answer then holds the changes before it
  const queue = useRef<Promise<unknown>>(Promise.resolve());
  const waiting = useRef(new Map<string, Promise<Program | null>>());
  // The last wish for each result whose mark is on its way
  const results = useRef(new Map<string, boolean>());
  const running = useRef(0);
  // What the page shows, for the answers that come between two renders
  const now = useRef(loaded);
  const followed = useRef(loaded);
  // How many changes began, and how many had begun when the last read of this page did
  const changes = useRef(0);
  const readAt = useRef(0);
  const reading = useRef<{ cancel: () => void } | null>(null);
  // Something is newer on the server: read it when the last change is answered
  const isStale = useRef(false);
  const lostStep = useRef(false);
  const failed = useRef(false);

  const lessonsToo = useRef(withLessons);
  useEffect(() => {
    lessonsToo.current = withLessons;
  }, [withLessons]);

  const hasMarks = isFollowed(program);
  const readAgain = useCallback(() => {
    if (running.current > 0 || !mounted.current) {
      return;
    }
    isStale.current = false;
    readAt.current = changes.current;
    const path = window.location.pathname;
    router.reload({
      only: lessonsToo.current ? ['program', 'progress'] : ['program'],
      onCancelToken: (token) => {
        reading.current = token;
      },
      onSuccess: reloadWorked,
      // The space of the page can close before its live event comes
      onHttpException: (response: RefusedAnswer) =>
        handleRefusedReload(response, { homeHref: route(COMMUNITY_URL, { communitySlug: community.slug }), path, showToast }),
      onFinish: () => {
        reading.current = null;
      },
    });
  }, [community.slug, showToast]);
  useEffect(() => {
    mounted.current = true;
    // The page has the content of the time when the person left it
    if (isFollowed(now.current) && (cameFromHistory() || leftDuringChange)) {
      readAgain();
    }
    leftDuringChange = false;
    return () => {
      mounted.current = false;
    };
  }, [readAgain]);
  // During a change, the page reads it when the change is answered
  const refresh = useCallback(() => {
    isStale.current = true;
    readAgain();
  }, [readAgain]);
  const follow = useCallback(
    (next: Program) => {
      if (isSame(next, now.current)) {
        return;
      }
      // A read that the shell began, or this page before a change: it can be older than the answer that the page shows
      if (changes.current !== readAt.current) {
        isStale.current = true;
        readAgain();
        return;
      }
      now.current = next;
      setProgram(next);
      setEnded((before) => stillEnded(before, next));
      if (lostStep.current) {
        lostStep.current = false;
        focusAfterRender(() => (document.activeElement === document.body ? stepsTitle() : null));
      }
    },
    [readAgain, focusAfterRender],
  );
  useEffect(() => {
    if (loaded !== followed.current) {
      followed.current = loaded;
      follow(loaded);
    }
  }, [loaded, follow]);
  useEffect(() => {
    if (!hasMarks) {
      return;
    }
    window.addEventListener('focus', readAgain);
    openPages.add(refresh);
    return () => {
      window.removeEventListener('focus', readAgain);
      openPages.delete(refresh);
    };
  }, [hasMarks, readAgain, refresh]);
  useEffect(
    () =>
      hasMarks
        ? router.on('start', ({ detail: { visit } }) => {
            // Not a reload of this page
            if (running.current > 0 && visit.only.length === 0) {
              leftDuringChange = true;
            }
          })
        : undefined,
    [hasMarks],
  );

  const show = (next: Program) => {
    // The person opened another page meanwhile: its props are not the ones of this program
    if (!mounted.current) {
      return;
    }
    const before = now.current;
    now.current = next;
    setProgram(next);
    setEnded((was) =>
      isComplete(next) && !isComplete(before)
        ? 'program'
        : isAllOpenDone(next) && nextStepOf(before) !== null
          ? 'open'
          : stillEnded(was, next),
    );
    // The history of the tab holds the state of now too
    router.replaceProp('program', next);
  };
  const run = <T>(change: () => Promise<T>): Promise<T> => {
    running.current += 1;
    changes.current += 1;
    if (reading.current) {
      // It would bring the program of before this change
      reading.current.cancel();
      isStale.current = true;
    }
    const result = queue.current.then(change).finally(() => {
      running.current -= 1;
      if (!mounted.current) {
        openPages.forEach((read) => read());
      } else if (isStale.current) {
        readAgain();
      }
    });
    queue.current = result.catch(() => undefined);
    return result;
  };

  // The person left the program in another tab: the page shows that, and the way back. A person who tried it can start it now
  const showLeft = async (refusal: Refusal): Promise<boolean> => {
    const wasTried = isTried(now.current);
    const left = await leftProgram(community.cuid, loaded.cuid, refusal);
    if (left === null) {
      return false;
    }
    show(left);
    showToast(wasTried ? triedToast(community, left) : leftToast(community, left));
    return true;
  };

  const mark = (step: ProgramStep, done: boolean): Promise<Program | null> => {
    // A second press before the answer changes nothing
    const first = waiting.current.get(step.cuid);
    if (first !== undefined) {
      return first;
    }
    setPending((all) => ({ ...all, [step.cuid]: done }));
    const answer = run(async () => {
      const result = await (done ? programs.markStep : programs.unmarkStep)(community.cuid, loaded.cuid, step.cuid);
      waiting.current.delete(step.cuid);
      if (mounted.current) {
        setPending(({ [step.cuid]: _answered, ...others }) => others);
      }
      if (result.ok) {
        show(result.data);
        return result.data;
      }
      failed.current = true;
      if (await showLeft(result)) {
        return null;
      }
      if (await isProgramClosed(community.cuid, loaded.cuid, result)) {
        // The step did not go: the page reads the program again, and says what happened
        isStale.current = true;
        return null;
      }
      const name = PROGRAM_WORDS.thisStep(numberOf(now.current, step));
      const toast = markRefusalToast(result, done ? PROGRAM_WORDS.notMarked(name) : PROGRAM_WORDS.stillMarked(name), step);
      // The page of the program has the way to get access
      const wayIn = isOutdated(result) && isTried(now.current) ? programAction(community, now.current) : {};
      void showRefusal(showToast, result, { ...toast, ...wayIn });
      if (isOutdated(result)) {
        isStale.current = true;
        lostStep.current = true;
      }
      return null;
    });
    waiting.current.set(step.cuid, answer);
    return answer;
  };

  const sendResult = (stageCuid: string, has: boolean) =>
    (has ? programs.markResult : programs.unmarkResult)(community.cuid, loaded.cuid, stageCuid);

  const goOnLater = async () => {
    setGoingOn(true);
    failed.current = false;
    // The person can press another number meanwhile
    for (let last: Promise<unknown> | null = null; last !== queue.current;) {
      last = queue.current;
      await last;
    }
    if (!mounted.current) {
      return;
    }
    const next = nextStepOf(now.current);
    if (failed.current || next === null || next.type === 'link') {
      // A web address opens after a press only, and the button leads to it now
      setGoingOn(false);
      return;
    }
    router.visit(route(PROGRAM_CONTINUE_URL, { communitySlug: community.slug, programSlug: now.current.slug }), {
      onFinish: () => mounted.current && setGoingOn(false),
    });
  };

  const start = async () => {
    if (starting) {
      return;
    }
    setStarting(true);
    const result = await run(() => programs.start(community.cuid, loaded.cuid));
    if (!mounted.current) {
      return;
    }
    if (!result.ok) {
      setStarting(false);
      void showRefusal(showToast, result, refusalToast(result, PROGRAM_WORDS.notStarted));
      return;
    }
    const next = nextStepOf(result.data);
    show(result.data);
    if (next !== null && next.type !== 'link') {
      router.visit(route(PROGRAM_CONTINUE_URL, { communitySlug: community.slug, programSlug: result.data.slug }), {
        onFinish: () => mounted.current && setStarting(false),
      });
      return;
    }
    // A web address opens after a press of the person only. "Start" is gone: the next action takes the focus
    setStarting(false);
    focusAfterRender(() => document.querySelector<HTMLElement>('[data-program-action] a, [data-program-action] button'));
  };

  return {
    program,
    follow: {
      pending,
      opened,
      openedLink: (step) => setOpened(step.cuid),
      ended,
      goingOn,
      goOn: () => {
        if (running.current === 0) {
          return goingOn;
        }
        if (!goingOn) {
          void goOnLater();
        }
        return true;
      },
      starting,
      start,
      mark,
      refresh,
      markLesson: (name, done, change) =>
        run(async () => {
          const result = await change();
          // The answer is about the lesson: the program is read after it
          isStale.current ||= result.ok || isOutdated(result);
          if (!result.ok) {
            const toast = refusalToast(result, done ? PROGRAM_WORDS.notMarked(name) : PROGRAM_WORDS.stillMarked(name));
            void showRefusal(showToast, result, isOutdated(result) ? { severity: 'error', summary: PROGRAM_WORDS.lessonGone } : toast);
          }
          return result.ok;
        }),
      markStage: async (stageCuid) => {
        const result = await run(() => programs.markStage(community.cuid, loaded.cuid, stageCuid));
        if (!result.ok) {
          if (isOutdated(result)) {
            readAgain();
            return { ...result, message: PROGRAM_WORDS.programChanged };
          }
          return { ...result, message: (await showLeft(result)) ? PROGRAM_WORDS.youLeft : refusalText(result) };
        }
        show(result.data.data);
        return {
          ok: true,
          message: result.message,
          data: { steps: result.data.metadata.marked, lessons: result.data.metadata.marked_lessons },
        };
      },
      unmarkStage: async (stageCuid, marks) => {
        const result = await run(() => programs.unmarkStage(community.cuid, loaded.cuid, stageCuid, marks));
        if (result.ok) {
          show(result.data);
        } else if (isOutdated(result)) {
          showToast({ severity: 'error', summary: PROGRAM_WORDS.programChanged });
          readAgain();
        } else {
          void showRefusal(showToast, result, refusalToast(result, PROGRAM_WORDS.stepsStillMarked));
        }
        return result.ok;
      },
      markResult: async ({ cuid }, has) => {
        const isOnItsWay = results.current.has(cuid);
        results.current.set(cuid, has);
        setPending((all) => ({ ...all, [cuid]: has }));
        if (isOnItsWay) {
          return;
        }
        await run(async () => {
          let wish = has;
          let result = await sendResult(cuid, wish);
          // What the server holds, for the words of a refusal: a refused mark is not still marked
          let isMarked = result.ok ? wish : !has;
          for (let last = results.current.get(cuid); last !== undefined && last !== wish; last = results.current.get(cuid)) {
            // A newer wish takes the place of this answer, also of a refusal
            if (result.ok) {
              show(result.data);
            }
            wish = last;
            result = await sendResult(cuid, wish);
            isMarked = result.ok ? wish : isMarked;
          }
          results.current.delete(cuid);
          if (mounted.current) {
            setPending(({ [cuid]: _answered, ...others }) => others);
          }
          if (result.ok) {
            show(result.data);
            return;
          }
          if (await showLeft(result)) {
            return;
          }
          const toast = refusalToast(result, isMarked ? PROGRAM_WORDS.resultStillMarked : PROGRAM_WORDS.resultNotMarked);
          void showRefusal(showToast, result, isOutdated(result) ? { severity: 'error', summary: PROGRAM_WORDS.stageGone } : toast);
          if (isOutdated(result)) {
            isStale.current = true;
          }
        });
      },
      leave: async (forget) => {
        const result = await run(() => programs.leave(community.cuid, loaded.cuid, forget));
        if (!result.ok) {
          return refusalText(result);
        }
        // What is left of the marks is the answer of the server. Without one, the page says at least that the person left
        const read = await programs.get(community.cuid, loaded.cuid);
        const left = now.current;
        show(
          read.ok
            ? read.data
            : { ...left, progress: { done: 0, next_step: null, new_steps: 0, ...left.progress, started_at: null, completed_at: null } },
        );
        showToast({ severity: 'success', summary: PROGRAM_WORDS.left(loaded.title) });
        return undefined;
      },
    },
  };
}
