import type { ReactNode } from 'react';
import { useState } from 'react';
import type { Community } from '@knowii/common';
import { MAX_STAGES_PER_PROGRAM } from '@knowii/common';
import { FaPlus } from 'react-icons/fa6';
import { Button, cn, InputError } from '@/Components/ui';
import type { EditStage, EditStep, StageWord, StepError } from './path-editor';
import { addStepsPlace, numbersOf, stageFieldId, stepsIn, untimedOf } from './path-editor';
import { PROGRAM_WORDS } from './program-words';
import type { StepEditorProps } from './StepEditor';
import { StageEditor } from './StageEditor';
import { StageText } from './StageText';
import { StepEditor } from './StepEditor';
import type { FreePreviews } from './use-free-previews';

// From this many steps, the keyboard gets a way past them
const LONG_PATH = 7;

export interface PathEditorProps {
  id: string;
  community: Pick<Community, 'slug' | 'name'>;
  /**
   * The free lessons and pages of the program (#1881)
   */
  free: FreePreviews;
  /**
   * Under the title: how many steps are free, and the way to change them
   */
  freeLine: ReactNode;
  isDraft: boolean;
  stages: EditStage[];
  steps: EditStep[];
  /**
   * "7 steps, about 1 h 30 min", as the members read it
   */
  facts: string;
  openStep: string | null;
  errors: ReadonlyMap<string, StepError>;
  /**
   * The program needs a step, and the person asked to publish
   */
  missing: string | undefined;
  /**
   * What is missing in a field of a stage, by the id of the field
   */
  missingAt: (place: string) => string | undefined;
  /**
   * "4 steps, about 1 h", of one stage
   */
  factsOf: (stage: string) => string;
  onOpenStep: (key: string | null) => void;
  onEdit: (step: EditStep, changes: Partial<EditStep>) => void;
  onMove: (step: EditStep, by: 'up' | 'down') => void;
  onPlace: (step: EditStep, ...place: Parameters<StepEditorProps['onPlace']>) => void;
  onSplit: (step: EditStep) => void;
  onEditStage: (stage: EditStage, changes: Partial<Pick<EditStage, StageWord>>) => void;
  onMoveStage: (stage: EditStage, by: 'up' | 'down') => void;
  onDeleteStage: (stage: EditStage) => void;
  onAddStage: () => void;
  onRemove: (step: EditStep, index: number) => void;
  onReplace: (step: EditStep) => void;
  onAdd: (stage: string) => void;
  /**
   * Go to the minutes of the first step without a time
   */
  onUntimed: (step: EditStep) => void;
}

export const addStepsId = (id: string, stage: string): string => `${id}-add-${stage}`;
export const addStageId = (id: string): string => `${id}-add-stage`;

/**
 * The steps of the program (#1863), in their order, and "Add steps" below them. With several stages (#1865), one block for each
 */
export function PathEditor(props: PathEditorProps) {
  const { id, community, stages, steps, facts, openStep, errors, missing, missingAt, factsOf } = props;
  const numbers = numbersOf(steps);
  const untimed = untimedOf(steps);
  const optional = steps.filter((step) => !step.required && !step.gone).length;
  const [firstUntimed] = untimed;
  const [firstStage] = stages;
  const isOne = stages.length === 1;
  // The members read the text of the only stage too. Its field stays while the person empties it
  const [withText, setWithText] = useState<string | null>(null);
  if (isOne && firstStage && firstStage.text !== '' && withText !== firstStage.key) {
    setWithText(firstStage.key);
  }

  const rowsOf = (stage: EditStage) => {
    const labelledBy = isOne ? { 'aria-labelledby': `${id}-steps` } : { 'aria-label': `Steps of stage ${stages.indexOf(stage) + 1}` };
    const mine = stepsIn(steps, stage.key);
    const noStep = missingAt(addStepsPlace(stage.key));
    return (
      <>
        {mine.length > 0 && (
          <ol {...labelledBy} className="flex flex-col divide-y divide-border">
            {mine.map((step) => {
              const index = steps.indexOf(step);
              return (
                <StepEditor
                  key={step.key}
                  community={community}
                  step={step}
                  index={index}
                  number={numbers[index] ?? null}
                  steps={steps}
                  stages={stages}
                  open={openStep === step.key}
                  error={errors.get(step.key)}
                  onOpen={(open) => props.onOpenStep(open ? step.key : null)}
                  onEdit={(changes) => props.onEdit(step, changes)}
                  onMove={(by) => props.onMove(step, by)}
                  onPlace={(...place) => props.onPlace(step, ...place)}
                  onSplit={() => props.onSplit(step)}
                  onRemove={() => props.onRemove(step, index)}
                  onReplace={() => props.onReplace(step)}
                  free={props.free}
                  isDraft={props.isDraft}
                />
              );
            })}
          </ol>
        )}
        <div className={cn('p-2', mine.length > 0 && 'border-t border-border')}>
          <InputError className="px-2 pt-1" message={noStep} />
          <Button
            id={addStepsId(id, stage.key)}
            variant="ghost"
            className="h-11 w-full justify-start px-3 text-secondary-text"
            leftIcon={<FaPlus aria-hidden="true" className="mr-1 ml-1 size-3.5" />}
            onClick={() => props.onAdd(stage.key)}
          >
            Add steps {!isOne && <span className="sr-only">to stage {stages.indexOf(stage) + 1}</span>}
          </Button>
        </div>
      </>
    );
  };

  return (
    <section aria-labelledby={`${id}-steps`} className="flex flex-col gap-3">
      <div className="flex flex-wrap items-baseline justify-between gap-x-4">
        <h2 id={`${id}-steps`} className="text-xl font-extrabold md:text-xl">
          {PROGRAM_WORDS.steps}
        </h2>
        {steps.length > 0 && (
          <div className="flex flex-wrap items-baseline gap-x-3 text-sm">
            {firstUntimed && (
              <button
                type="button"
                className="min-h-8 cursor-pointer text-secondary-text underline underline-offset-2 max-md:min-h-11"
                onClick={() => props.onUntimed(firstUntimed)}
              >
                {untimed.length === 1 ? '1 step has no time yet' : `${untimed.length} steps have no time yet`}
              </button>
            )}
            <p className="font-bold">{facts}</p>
          </div>
        )}
      </div>
      {props.freeLine}
      {steps.length > LONG_PATH && (
        <button
          type="button"
          className="sr-only focus:not-sr-only focus:self-start focus:rounded focus:px-2 focus:py-1 focus:underline"
          onClick={() => {
            // With as many stages as a program can have, there is no "Add a stage": the end is "Add steps" of the last one
            const last = stages.at(-1);
            const isFull = stages.length >= MAX_STAGES_PER_PROGRAM;
            document.getElementById(last && (isOne || isFull) ? addStepsId(id, last.key) : addStageId(id))?.focus();
          }}
        >
          Go past the {steps.length} steps
        </button>
      )}
      {isOne && firstStage && withText === firstStage.key && (
        <StageText
          stage={firstStage}
          error={missingAt(stageFieldId(firstStage, 'text'))}
          onChange={(text) => props.onEditStage(firstStage, { text })}
        />
      )}
      {steps.length === 0 && isOne ? (
        <div
          className={cn(
            'flex flex-col items-start gap-4 rounded-xl border border-dashed border-border-strong p-5',
            missing !== undefined && 'border-danger-text',
          )}
        >
          <p>
            A step points at something that this community already has: a course or one lesson of it, a page, an event, a resource, a whole
            space, or a web address. Nothing is copied.
          </p>
          <InputError message={missing} />
          <Button
            id={addStepsId(id, firstStage?.key ?? '')}
            className="h-11 w-full @md:w-auto"
            leftIcon={<FaPlus aria-hidden="true" />}
            onClick={() => props.onAdd(firstStage?.key ?? '')}
          >
            Add steps
          </Button>
        </div>
      ) : isOne && firstStage ? (
        <div className="@container overflow-hidden rounded-xl border border-border bg-surface">{rowsOf(firstStage)}</div>
      ) : (
        <ol className="flex flex-col gap-4">
          {stages.map((stage, index) => (
            <StageEditor
              key={stage.key}
              stage={stage}
              index={index}
              count={stages.length}
              facts={factsOf(stage.key)}
              errorOf={(word) => missingAt(stageFieldId(stage, word))}
              onEdit={(changes) => props.onEditStage(stage, changes)}
              onMove={(by) => props.onMoveStage(stage, by)}
              onDelete={() => props.onDeleteStage(stage)}
            >
              {rowsOf(stage)}
            </StageEditor>
          ))}
        </ol>
      )}
      {optional > 0 && (
        <p className="text-sm text-muted">Members see the optional {optional === 1 ? 'step' : 'steps'} folded, after the others.</p>
      )}
      {steps.length > 0 && stages.length < MAX_STAGES_PER_PROGRAM && (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
          <Button
            id={addStageId(id)}
            variant="secondary"
            className="h-11 @md:h-10"
            leftIcon={<FaPlus aria-hidden="true" />}
            onClick={props.onAddStage}
          >
            {isOne ? 'Add a second stage' : 'Add a stage'}
          </Button>
          {isOne && (
            <p className="min-w-0 basis-60 grow text-sm text-muted">A long program is easier in stages. Each stage ends with a result.</p>
          )}
        </div>
      )}
    </section>
  );
}
