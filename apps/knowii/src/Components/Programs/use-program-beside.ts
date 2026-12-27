import { useEffect, useRef } from 'react';
import { router } from '@inertiajs/react';
import type { Community, Page, Program, ProgramStep } from '@knowii/common';
import { useAppData } from '@knowii/common';
import { pageTitle } from '@/page-title';
import { showWhyGone } from './mark-refusal';
import type { Place } from './program-steps';
import { isTried, stepOfPage } from './program-steps';
import type { ProgramFollow } from './use-program-progress';
import { useProgramProgress } from './use-program-progress';

/**
 * The program that a person follows, on the page of one of its steps (#1866)
 */
export interface ProgramBeside {
  program: Program;
  step: ProgramStep;
  follow: ProgramFollow;
  /**
   * The lessons of the course, when the step is a whole course (#1865). `current` is the lesson of this page: null on the page of
   * the course itself
   */
  course?: { lessons: Page[]; completed: readonly string[]; current: string | null } | undefined;
}

// Nobody started it, so nothing is read again. The page keeps its state when a program comes or goes
const NO_PROGRAM: Program = {
  cuid: '',
  title: '',
  slug: '',
  emoji: '',
  outcome: null,
  description: null,
  published_at: null,
  start_here_for: null,
  created_at: new Date(0),
  updated_at: new Date(0),
  counts: { stages: 0, steps: 0, minutes: null },
};

/**
 * The program that the person tries on the page that is open (#1881). It is not in the state of the page: when the person gets the
 * access, the same address shows another component
 */
let tried: { address: string; program: string } | null = null;

let titleOf: string | null = null;
/**
 * The page at this address starts with the focus on its title (free-preview.md, 9.8): for "Try the first lesson" and "Done, next:"
 */
export const startAtTitle = (href: string): void => {
  titleOf = new URL(href, window.location.href).pathname;
};

/**
 * The program beside the page, with what the person did now. Null without one: the page is then the page of its space. A
 * program can go while the page is open: a manager took the step out or the person left it in another tab. For a person who tries
 * it (#1881), it also goes when they get the access: they can start it then
 *
 * @param loaded The program of the address, as the server gives it
 */
export function useProgramBeside(
  community: Pick<Community, 'cuid' | 'slug'>,
  loaded: Program | null,
  place: Place,
  course?: ProgramBeside['course'],
): ProgramBeside | null {
  const { showToast } = useAppData();
  const withLessons = course !== undefined && loaded !== null && stepOfPage(loaded, place)?.type === 'course';
  const { program: shown, follow } = useProgramProgress(community, loaded ?? NO_PROGRAM, withLessons);
  // The state follows the props one render later
  const program = loaded !== null && shown.cuid === loaded.cuid ? shown : loaded;
  // In another tab. The message about it comes with the change that the server refused
  const isTrying = isTried(program);
  const hasLeft = program !== null && !program.progress?.started_at && !isTrying;
  const step = program === null || hasLeft ? null : stepOfPage(program, place);

  useEffect(() => {
    if (titleOf === window.location.pathname) {
      pageTitle()?.focus({ preventScroll: true });
    }
    titleOf = null;
  }, []);

  const triedCuid = isTrying && step !== null ? program?.cuid : undefined;
  const isGone = loaded === null;
  useEffect(() => {
    const address = window.location.href;
    if (isGone && tried?.address === address) {
      void showWhyGone(showToast, community, tried.program, true);
    }
    tried = triedCuid === undefined ? null : { address, program: triedCuid };
  }, [isGone, triedCuid, showToast, community]);

  const isBeside = step !== null;
  const wasBeside = useRef(isBeside);
  const wasTrying = useRef(isTrying);
  const programCuid = program?.cuid;
  const lastCuid = useRef('');
  useEffect(() => {
    // Not after "Back" to the same page without the program in its address
    if (wasBeside.current && !isBeside && new URLSearchParams(window.location.search).has('program')) {
      // The words for a person who tried it are above
      if (!hasLeft && !wasTrying.current) {
        void showWhyGone(showToast, community, lastCuid.current);
      }
      // The program had the progress of the lesson, and the own mark of a free one (`done`)
      router.reload({ only: ['progress', 'done', 'inProgram'] });
      // The outline and the end of the step are gone, with the focus that they had
      if (document.activeElement === document.body) {
        pageTitle()?.focus();
      }
    }
    wasBeside.current = isBeside;
    wasTrying.current = isTrying;
    lastCuid.current = programCuid ?? lastCuid.current;
  }, [isBeside, isTrying, hasLeft, showToast, community, programCuid]);

  return program === null || step === null ? null : { program, step, follow, ...(step.type === 'course' && course ? { course } : {}) };
}
