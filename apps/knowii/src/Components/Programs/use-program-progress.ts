import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, Program, ProgramStep } from '@knowii/common';
import { knowiiApiClient, PROGRAM_CONTINUE_URL, useAppData } from '@knowii/common';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { useFocusAfterRender } from '@/Components/ui';
import { nextStepOf } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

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
   * The person completed the program on this page now
   */
  justCompleted: boolean;
  starting: boolean;
  start: () => Promise<void>;
  mark: (step: ProgramStep, done: boolean) => void;
  /**
   * The cuids of the steps that this call marked
   */
  markStage: (stageCuid: string) => Promise<ApiResult<string[]>>;
  unmarkStage: (stageCuid: string, steps: string[]) => Promise<boolean>;
  /**
   * Gives the message of a refusal
   */
  leave: (forget: boolean) => Promise<string | undefined>;
}

type Refusal = Extract<ApiResult<never>, { ok: false }>;

/**
 * Without an answer, the message of the call says only what did not work: say what to do, as the rest of the application does
 */
const reasonOf = ({ status, message }: Refusal): string =>
  status === 0 ? `${LOST_CONNECTION.summary}. ${LOST_CONNECTION.detail}` : message;

const isComplete = (program: Program): boolean => Boolean(program.progress?.completed_at);

/**
 * The program of the page and the progress of the person in it. The answer of the server to each change replaces the program:
 * the numbers and "Next" are always its own. The page reads the program again when the window gets the focus and when the
 * person comes back to it: they may have done a step on its own page, or in another tab.
 */
export function useProgramProgress(
  community: Pick<Community, 'cuid' | 'slug'>,
  loaded: Program,
): { program: Program; follow: ProgramFollow } {
  const { showToast } = useAppData();
  const { programs } = knowiiApiClient.communities;
  const [program, setProgram] = useState(loaded);
  const [followed, setFollowed] = useState(loaded);
  const [pending, setPending] = useState<Record<string, boolean>>({});
  const [opened, setOpened] = useState<string | null>(null);
  const [justCompleted, setJustCompleted] = useState(false);
  const [starting, setStarting] = useState(false);
  const focusAfterRender = useFocusAfterRender();
  const mounted = useRef(true);
  // One change after the other: each answer then holds the changes before it
  const queue = useRef<Promise<unknown>>(Promise.resolve());
  const waiting = useRef(new Set<string>());
  const running = useRef(0);
  const now = useRef(loaded);

  if (loaded !== followed) {
    setFollowed(loaded);
    setProgram(loaded);
    if (!isComplete(loaded)) {
      setJustCompleted(false);
    }
  }
  useEffect(() => {
    now.current = program;
  }, [program]);

  const isStarted = Boolean(program.progress?.started_at);
  const readAgain = useCallback(() => {
    if (running.current === 0) {
      router.reload({ only: ['program'] });
    }
  }, []);
  useEffect(() => {
    mounted.current = true;
    // The page comes from the history of the tab with the program of that time
    if (now.current.progress?.started_at) {
      readAgain();
    }
    return () => {
      mounted.current = false;
    };
  }, [readAgain]);
  useEffect(() => {
    if (!isStarted) {
      return;
    }
    window.addEventListener('focus', readAgain);
    return () => window.removeEventListener('focus', readAgain);
  }, [isStarted, readAgain]);

  const show = (next: Program) => {
    // The person opened another page meanwhile: its props are not the ones of this program
    if (!mounted.current) {
      return;
    }
    const wasComplete = isComplete(now.current);
    now.current = next;
    setProgram(next);
    setJustCompleted((before) => isComplete(next) && (before || !wasComplete));
    // The history of the tab holds the state of now too
    router.replaceProp('program', next);
  };
  const run = <T>(change: () => Promise<T>): Promise<T> => {
    running.current += 1;
    const result = queue.current.then(change).finally(() => {
      running.current -= 1;
    });
    queue.current = result.catch(() => undefined);
    return result;
  };
  const say = (refusal: Refusal) => showToast({ severity: 'error', summary: reasonOf(refusal) });

  const mark = (step: ProgramStep, done: boolean) => {
    // A second press before the answer changes nothing
    if (waiting.current.has(step.cuid)) {
      return;
    }
    waiting.current.add(step.cuid);
    setPending((all) => ({ ...all, [step.cuid]: done }));
    void run(async () => {
      const result = await (done ? programs.markStep : programs.unmarkStep)(community.cuid, loaded.cuid, step.cuid);
      waiting.current.delete(step.cuid);
      if (mounted.current) {
        setPending(({ [step.cuid]: _answered, ...others }) => others);
      }
      if (result.ok) {
        show(result.data);
      } else {
        say(result);
      }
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
      say(result);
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
      justCompleted,
      starting,
      start,
      mark,
      markStage: async (stageCuid) => {
        const result = await run(() => programs.markStage(community.cuid, loaded.cuid, stageCuid));
        if (!result.ok) {
          return { ...result, message: reasonOf(result) };
        }
        show(result.data.data);
        return { ok: true, message: result.message, data: result.data.metadata.marked };
      },
      unmarkStage: async (stageCuid, steps) => {
        const result = await run(() => programs.unmarkStage(community.cuid, loaded.cuid, stageCuid, steps));
        if (result.ok) {
          show(result.data);
        } else {
          say(result);
        }
        return result.ok;
      },
      leave: async (forget) => {
        const result = await run(() => programs.leave(community.cuid, loaded.cuid, forget));
        if (!result.ok) {
          return reasonOf(result);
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
