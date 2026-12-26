import type { RefObject } from 'react';
import { useEffect, useRef, useState } from 'react';
import type { ProgramStep } from '@knowii/common';
import { useFocusAfterRender } from '@/Components/ui';
import type { WayOut } from './program-steps';
import { pathOf, requiredLeft, wayOut } from './program-steps';
import type { ProgramBeside } from './use-program-beside';
import type { Marks } from './use-marks';
import { useMarks } from './use-marks';
import type { ProgramEnd } from './use-program-end';
import { useProgramEnd } from './use-program-end';

export interface StepWay extends Pick<ProgramEnd, 'isFinished' | 'isOnlyLeft' | 'settle'>, Pick<Marks, 'wanted' | 'goingOn' | 'goOn'> {
  /**
   * The step that the end is about: the one of this page, or the web address that the person opened from it
   */
  here: ProgramStep;
  /**
   * That web address: its page is in another tab. Null: the end is about this page
   */
  opened: ProgramStep | null;
  /**
   * The way on from `here`. It never leads back to this page
   */
  way: WayOut;
  /**
   * Nothing comes after `here`, or it is the only step that is left
   */
  isAtTheEnd: boolean;
  /**
   * At the end, and `here` still waits for its mark. An optional step does not keep the program from its end
   */
  isEndHere: boolean;
  isDone: (step: ProgramStep) => boolean;
  /**
   * The steps whose mark the server refused, and that are not in that state in another way
   */
  refusals: ProgramStep[];
  ask: (cuid: string, done: boolean) => void;
  /**
   * The link opens its tab itself, so no browser stops it. This page stays, and its end becomes the one of that step
   */
  openOutside: (step: ProgramStep) => void;
}

/**
 * What takes the focus, the first one that is there: the way on, the mark of the end, then the bar of a whole space
 */
const CONTROLS = ['[data-next-step]', '[data-step-control]', '[data-bar-control]'];

/**
 * The marks and the way on at the end of a step, one rule for the page of each kind of step (#1866, #1865, design 6.3).
 *
 * A step to a web address has no page here. Its page opens in another tab, from this end, and this end then becomes the one of
 * that step. To open it marks nothing.
 *
 * @param box Where the focus stays when the control that had it goes away with its state
 * @param lesson The lesson of this page, when the step is a whole course: it has a mark of its own
 */
export function useStepWay(
  { program, step, follow }: ProgramBeside,
  box: RefObject<HTMLElement | null>,
  lesson?: { cuid: string; mark: (done: boolean) => Promise<boolean> },
): StepWay {
  const { isFinished, isOnlyLeft, settle } = useProgramEnd(program);
  const [openedCuid, setOpenedCuid] = useState<string | null>(null);
  // The program of the last answer, for the wishes that come between two renders
  const stored = useRef(program);
  // A step can leave the program while its mark waits: the server then says it
  const known = useRef(new Map<string, ProgramStep>());
  useEffect(() => {
    stored.current = program;
    pathOf(program).forEach((one) => known.current.set(one.cuid, one));
  }, [program]);
  const focusAfterRender = useFocusAfterRender();
  const keepFocus = (places = CONTROLS) =>
    focusAfterRender(() =>
      document.activeElement === document.body
        ? places.map((place) => box.current?.querySelector<HTMLElement>(place)).find((control) => control)
        : null,
    );
  const save = async (cuid: string, done: boolean): Promise<boolean | 'stay'> => {
    if (cuid === lesson?.cuid) {
      return lesson.mark(done);
    }
    const before = stored.current;
    const one = pathOf(before).find((other) => other.cuid === cuid) ?? known.current.get(cuid);
    if (one === undefined || one.done === done) {
      return true;
    }
    const after = await follow.mark(one, done);
    stored.current = after ?? before;
    return after !== null && (settle(before, after) ? 'stay' : true);
  };
  const { wanted, refused, goingOn, ask: askMark, goOn } = useMarks(save, (worked) => keepFocus(worked ? CONTROLS : CONTROLS.slice(1)));

  const path = pathOf(program);
  const outside = path.find((other) => other.cuid === openedCuid);
  // After the web address, this step can be the only one that is left
  const here =
    outside === undefined || (outside.done && !step.done && (wayOut(program, outside, step).goesOn === null || isOnlyLeft(step)))
      ? step
      : outside;
  const way = wayOut(program, here, step);
  const isAtTheEnd = way.goesOn === null || isFinished || isOnlyLeft(here);

  return {
    here,
    opened: here === step ? null : here,
    way,
    isAtTheEnd,
    // Until the answer: the end says only what is stored
    isEndHere: isAtTheEnd && !isFinished && !here.done && !(here === step && requiredLeft(program).length === 0),
    isFinished,
    isOnlyLeft,
    settle,
    isDone: (one) => wanted[one.cuid] ?? one.done,
    refusals: path.filter(({ cuid, done }) => cuid in refused && refused[cuid] !== done),
    wanted,
    goingOn,
    goOn,
    ask: (cuid, done) => {
      if (!done) {
        setOpenedCuid(null);
      }
      askMark(cuid, done);
    },
    openOutside: (one) => {
      setOpenedCuid(one.cuid);
      keepFocus();
    },
  };
}
