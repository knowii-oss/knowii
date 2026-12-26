import { useEffect, useRef, useState } from 'react';
import type { Program, ProgramStep } from '@knowii/common';
import { useAppData } from '@knowii/common';
import { endOf, openLeft } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

/**
 * The programs with a step left on the page that is open. Such a page reads its program again after a change that began on another
 * page, so it shows the end by itself
 */
const openWithToDo = new Set<string>();

export interface ProgramEnd {
  /**
   * Nothing is left that the person can do now, and something was left before on this page
   */
  isFinished: boolean;
  /**
   * Every other step that the person can do now is done
   */
  isOnlyLeft: (step: ProgramStep) => boolean;
  /**
   * Takes the program before and after a mark. True: the mark was the last one, so the page stays and shows the end. When the
   * person opened another page meanwhile, that page shows it, else a message says it
   */
  settle: (before: Program, after: Program) => boolean;
}

/**
 * The end of a program, one rule for the page of each kind of step (#1866, #1865, design 6.3): it shows where the last mark was
 * made, wherever the step is in the path
 */
export function useProgramEnd(program: Program): ProgramEnd {
  const { showToast } = useAppData();
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);
  const toDo = openLeft(program);
  const hasToDo = toDo.length > 0;
  // Not on each page that the person reads again after the end: only where a step was left before
  const [hadToDo, setHadToDo] = useState(hasToDo);
  if (hasToDo && !hadToDo) {
    setHadToDo(true);
  }
  useEffect(() => {
    if (!hasToDo) {
      return undefined;
    }
    openWithToDo.add(program.cuid);
    return () => {
      openWithToDo.delete(program.cuid);
    };
  }, [hasToDo, program.cuid]);

  return {
    isFinished: hadToDo && !hasToDo,
    isOnlyLeft: (step) => toDo.length === 1 && toDo[0]?.cuid === step.cuid,
    settle: (before, after) => {
      if (openLeft(after).length > 0 || openLeft(before).length === 0) {
        return false;
      }
      if (!mounted.current && !openWithToDo.has(program.cuid)) {
        showToast({ severity: 'success', summary: PROGRAM_WORDS[endOf(after)] });
      }
      return true;
    },
  };
}
