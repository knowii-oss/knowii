import { characterCount, MAX_LENGTH_PROGRAM_STAGE_TEXT } from '@knowii/common';
import { CharacterCount, InputError, InputLabel, Textarea } from '@/Components/ui';
import type { EditStage } from './path-editor';
import { stageFieldId } from './path-editor';

export interface StageTextProps {
  stage: EditStage;
  autoFocus?: boolean;
  error: string | undefined;
  onChange: (text: string) => void;
}

/**
 * The text of a stage before its steps (#1865). It keeps its lines, as the page of the members does
 */
export function StageText({ stage, autoFocus = false, error, onChange }: StageTextProps) {
  const id = stageFieldId(stage, 'text');
  const length = characterCount(stage.text);
  return (
    <div>
      <InputLabel htmlFor={id}>Text before the steps (optional)</InputLabel>
      <Textarea
        id={id}
        wrapperClassName="mt-1"
        rows={2}
        className="field-sizing-content"
        autoFocus={autoFocus}
        invalid={error !== undefined}
        value={stage.text}
        aria-describedby={`${error === undefined ? '' : `${id}-error `}${id}-count`}
        onChange={(event) => onChange(event.target.value)}
      />
      <InputError id={`${id}-error`} className="mt-1" message={error} />
      <CharacterCount
        id={`${id}-count`}
        length={length}
        max={MAX_LENGTH_PROGRAM_STAGE_TEXT}
        className={length < MAX_LENGTH_PROGRAM_STAGE_TEXT * 0.8 ? 'sr-only' : undefined}
      />
    </div>
  );
}
