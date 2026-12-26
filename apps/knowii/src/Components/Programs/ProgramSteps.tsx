import { useId } from 'react';
import type { Community, ProgramStage } from '@knowii/common';
import { StepList } from '@/Components/ui';
import { shownSteps, stepListItem } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

export interface ProgramStepsProps {
  community: Pick<Community, 'slug'>;
  /**
   * The one stage of the program: it shows no title and no result, because the outcome of the program says them
   */
  stage: ProgramStage;
}

/**
 * The path of a program (#1862, design 6.2): its text, its required steps with their numbers, and the optional ones folded
 */
export function ProgramSteps({ community, stage }: ProgramStepsProps) {
  const id = useId();
  const steps = shownSteps(stage.steps);
  const items = (required: boolean) => steps.filter((step) => step.required === required).map((step) => stepListItem(community, step));
  return (
    <section aria-labelledby={id} className="flex flex-col gap-3">
      <h2 id={id} className="text-xl font-extrabold md:text-xl">
        {PROGRAM_WORDS.steps}
      </h2>
      {stage.text && (
        <p dir="auto" className="wrap-break-word whitespace-pre-line">
          {stage.text}
        </p>
      )}
      <StepList items={items(true)} optionalItems={items(false)} aria-labelledby={id} />
    </section>
  );
}
