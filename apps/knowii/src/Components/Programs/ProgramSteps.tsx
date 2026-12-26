import { useEffect, useId, useRef } from 'react';
import type { Community, Program, ProgramStage, ProgramStep } from '@knowii/common';
import { useAppData } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import type { StepListItem } from '@/Components/ui';
import { StepList } from '@/Components/ui';
import { KnowAlready } from './KnowAlready';
import { shownSteps, stepHref, stepListItem } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramFollow } from './use-program-progress';

export interface ProgramStepsProps {
  community: Pick<Community, 'slug'>;
  /**
   * The one stage of the program: it shows no title and no result, because the outcome of the program says them
   */
  stage: ProgramStage;
  /**
   * The progress of the person (#1864). Without a start, the list is only to read
   */
  progress?: Program['progress'];
  follow?: ProgramFollow | undefined;
}

/**
 * The path of a program (#1862, design 6.2): its text, its required steps with their numbers, and the optional ones folded.
 * For a person who started, each number marks its step
 */
export function ProgramSteps({ community, stage, progress, follow }: ProgramStepsProps) {
  const id = useId();
  const steps = shownSteps(stage.steps);
  const mine = progress?.started_at ? follow : undefined;
  const isDone = (step: ProgramStep) => mine?.pending[step.cuid] ?? step.done;

  const itemOf = (step: ProgramStep): StepListItem => {
    const item = stepListItem(community, step);
    if (!mine) {
      return item;
    }
    const done = isDone(step);
    return {
      ...item,
      done,
      isNext: step.cuid === progress?.next_step && !done,
      isNew: step.is_new,
      // A closed step that is done: the person can still take their own mark back
      onMark: step.can_open || done ? (wanted) => mine.mark(step, wanted) : undefined,
      onOpen: step.type === 'link' ? () => mine.openedLink(step) : undefined,
      hint: mine.opened === step.cuid && !done ? PROGRAM_WORDS.pressThisNumber : undefined,
    };
  };
  const items = (required: boolean) => steps.filter((step) => step.required === required).map(itemOf);
  const left = steps.filter((step) => step.required && !step.done && stepHref(community, step) !== undefined);
  const didNothing = mine !== undefined && mine.opened === null && !steps.some(isDone);

  return (
    <section aria-labelledby={id} className="flex flex-col gap-3">
      <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-6 gap-y-1">
        <h2 id={id} className="text-xl font-extrabold md:text-xl">
          {PROGRAM_WORDS.steps}
        </h2>
        {mine && <KnowAlready left={left} stageCuid={stage.cuid} follow={mine} />}
        {stage.text && (
          <p dir="auto" className="col-span-2 wrap-break-word whitespace-pre-line">
            {stage.text}
          </p>
        )}
        {didNothing && <p className="col-span-2 text-muted">{PROGRAM_WORDS.pressTheNumber}</p>}
      </div>
      <StepList items={items(true)} optionalItems={items(false)} aria-labelledby={id} />
      {mine && <CompletedLine shown={mine.justCompleted} />}
    </section>
  );
}

/**
 * The person completed the program from this list: one line at the place of the last row, where they look. The page never
 * scrolls by itself, and the focus stays on the number that they pressed. When the line is out of the screen, a message
 * says it too
 */
function CompletedLine({ shown }: { shown: boolean }) {
  const { showToast } = useAppData();
  const line = useRef<HTMLParagraphElement>(null);
  useEffect(() => {
    const place = shown ? line.current?.getBoundingClientRect() : undefined;
    if (place && (place.bottom > window.innerHeight || place.top < 0)) {
      showToast({ severity: 'success', summary: PROGRAM_WORDS.completed });
    }
  }, [shown, showToast]);
  return (
    <p ref={line} role="status" className="flex items-center gap-3 px-4 py-2 font-bold empty:hidden">
      {shown && (
        <>
          <FaCircleCheck aria-hidden="true" className="size-7 shrink-0 text-success" />
          {PROGRAM_WORDS.completed}
        </>
      )}
    </p>
  );
}
