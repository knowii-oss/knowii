import type { Community } from '@knowii/common';
import { FaPlus } from 'react-icons/fa6';
import { Button, cn, InputError } from '@/Components/ui';
import type { EditStep, StepError } from './path-editor';
import { numbersOf, untimedOf } from './path-editor';
import { PROGRAM_WORDS } from './program-words';
import type { StepEditorProps } from './StepEditor';
import { StepEditor } from './StepEditor';

// From this many steps, the keyboard gets a way past them
const LONG_PATH = 7;

export interface PathEditorProps {
  id: string;
  community: Pick<Community, 'slug'>;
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
  onOpenStep: (key: string | null) => void;
  onEdit: (step: EditStep, changes: Partial<EditStep>) => void;
  onPlace: (step: EditStep, ...place: Parameters<StepEditorProps['onPlace']>) => void;
  onRemove: (step: EditStep, index: number) => void;
  onReplace: (step: EditStep) => void;
  onAdd: () => void;
  /**
   * Go to the minutes of the first step without a time
   */
  onUntimed: (step: EditStep) => void;
}

export const addStepsId = (id: string): string => `${id}-add`;

/**
 * The steps of the program (#1863), in their order, and "Add steps" below them
 */
export function PathEditor(props: PathEditorProps) {
  const { id, community, steps, facts, openStep, errors, missing, onOpenStep, onEdit, onPlace, onRemove, onReplace, onAdd, onUntimed } =
    props;
  const numbers = numbersOf(steps);
  const untimed = untimedOf(steps);
  const optional = steps.filter((step) => !step.required && !step.gone).length;
  const [firstUntimed] = untimed;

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
                onClick={() => onUntimed(firstUntimed)}
              >
                {untimed.length === 1 ? '1 step has no time yet' : `${untimed.length} steps have no time yet`}
              </button>
            )}
            <p className="font-bold">{facts}</p>
          </div>
        )}
      </div>
      {steps.length > LONG_PATH && (
        <button
          type="button"
          className="sr-only focus:not-sr-only focus:self-start focus:rounded focus:px-2 focus:py-1 focus:underline"
          onClick={() => document.getElementById(addStepsId(id))?.focus()}
        >
          Go past the {steps.length} steps
        </button>
      )}
      {steps.length === 0 ? (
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
          <Button id={addStepsId(id)} className="h-11 w-full @md:w-auto" leftIcon={<FaPlus aria-hidden="true" />} onClick={onAdd}>
            Add steps
          </Button>
        </div>
      ) : (
        <div className="@container overflow-hidden rounded-xl border border-border bg-surface">
          <ol aria-labelledby={`${id}-steps`} className="flex flex-col divide-y divide-border">
            {steps.map((step, index) => (
              <StepEditor
                key={step.key}
                community={community}
                step={step}
                index={index}
                number={numbers[index] ?? null}
                steps={steps}
                open={openStep === step.key}
                error={errors.get(step.key)}
                onOpen={(open) => onOpenStep(open ? step.key : null)}
                onEdit={(changes) => onEdit(step, changes)}
                onPlace={(to, by) => onPlace(step, to, by)}
                onRemove={() => onRemove(step, index)}
                onReplace={() => onReplace(step)}
              />
            ))}
          </ol>
          <div className="border-t border-border p-2">
            <Button
              id={addStepsId(id)}
              variant="ghost"
              className="h-11 w-full justify-start px-3 text-secondary-text"
              leftIcon={<FaPlus aria-hidden="true" className="mr-1 ml-1 size-3.5" />}
              onClick={onAdd}
            >
              Add steps
            </Button>
          </div>
        </div>
      )}
      {optional > 0 && (
        <p className="text-sm text-muted">Members see the optional {optional === 1 ? 'step' : 'steps'} folded, after the others.</p>
      )}
    </section>
  );
}
