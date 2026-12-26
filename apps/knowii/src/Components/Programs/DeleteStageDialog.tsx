import { useId, useState } from 'react';
import { ConfirmDialog, Radio, sentence } from '@/Components/ui';
import type { EditStage } from './path-editor';
import { stageBeside, stageName } from './path-editor';

export interface DeleteStageDialogProps {
  /**
   * The stage to delete. Null: the window is closed
   */
  stage: EditStage | null;
  stages: EditStage[];
  /**
   * The number of its steps
   */
  steps: number;
  /**
   * Members can have started the program: their marks on the result go
   */
  hasMarks: boolean;
  onClose: () => void;
  /**
   * The window is away and gave the focus back
   */
  onAfterClose: () => void;
  onDelete: (keeps: boolean) => void;
}

/**
 * A stage with steps goes (#1865, design 3.6): the steps are not the stage, so the question is what happens to them
 */
export function DeleteStageDialog({ stage, stages, steps, hasMarks, onClose, onAfterClose, onDelete }: DeleteStageDialogProps) {
  const id = useId();
  const [keeps, setKeeps] = useState(true);
  const beside = stage && stageBeside(stages, stage.key);
  const name = stage === null ? '' : stageName(stages, stage.key);
  const close = () => {
    setKeeps(true);
    onClose();
  };
  return (
    <ConfirmDialog
      open={stage !== null}
      onClose={close}
      onAfterClose={onAfterClose}
      title={sentence`Delete ${name}?`}
      description={
        hasMarks
          ? 'Members who said that they have its result lose that mark. What they did in its steps stays.'
          : 'Its title and its result go. You can undo it until you leave the page.'
      }
      confirmLabel="Delete the stage"
      onConfirm={() => {
        onDelete(keeps);
        close();
      }}
    >
      <fieldset className="flex flex-col">
        <legend className="mb-1 font-bold">{steps === 1 ? 'Its step' : `Its ${steps} steps`}</legend>
        {[
          { value: true, text: `Keep ${steps === 1 ? 'it' : 'them'}, in ${beside ? stageName(stages, beside.key) : ''}` },
          { value: false, text: `Remove ${steps === 1 ? 'it' : 'them'} from the program too` },
        ].map(({ value, text }) => (
          <label key={text} className="flex min-h-11 cursor-pointer items-start gap-3 py-2">
            <Radio name={`${id}-steps`} checked={keeps === value} onChange={() => setKeeps(value)} />
            <span className="min-w-0 wrap-break-word">{text}</span>
          </label>
        ))}
      </fieldset>
    </ConfirmDialog>
  );
}
