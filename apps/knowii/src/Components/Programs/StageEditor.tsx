import type { ReactNode } from 'react';
import { useState } from 'react';
import { MAX_LENGTH_PROGRAM_STAGE_RESULT, MAX_LENGTH_PROGRAM_STAGE_TITLE } from '@knowii/common';
import { FaArrowDown, FaArrowUp, FaEllipsis } from 'react-icons/fa6';
import { Button, buttonClasses, cn, DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses } from '@/Components/ui';
import { LineField } from './LineField';
import type { EditStage, StageWord } from './path-editor';
import { stageFieldId } from './path-editor';
import { StageText } from './StageText';

export interface StageEditorProps {
  stage: EditStage;
  index: number;
  count: number;
  /**
   * "4 steps, about 1 h"
   */
  facts: string;
  /**
   * What is wrong or missing in a field
   */
  errorOf: (word: StageWord) => string | undefined;
  onEdit: (changes: Partial<Pick<EditStage, StageWord>>) => void;
  onMove: (by: 'up' | 'down') => void;
  onDelete: () => void;
  /**
   * The steps of the stage and "Add steps"
   */
  children: ReactNode;
}

export const stageMoveId = (stage: Pick<EditStage, 'key'>, by: 'up' | 'down'): string => `stage-${by}-${stage.key}`;

const item = cn(dropdownMenuItemClasses, 'touch-target');

/**
 * One stage of the path (#1865, design 6.5): its title, what the person has at its end, and its steps. The words come in the
 * order in which a member reads them
 */
export function StageEditor({ stage, index, count, facts, errorOf, onEdit, onMove, onDelete, children }: StageEditorProps) {
  const [wantsText, setWantsText] = useState(false);
  const hasText = wantsText || stage.text !== '';
  const name = `Stage ${index + 1}`;
  const move = (by: 'up' | 'down') => (
    <Button
      variant="ghost"
      iconOnly
      id={stageMoveId(stage, by)}
      className="size-11 md:size-9"
      aria-label={`Move ${by}: ${name.toLowerCase()}`}
      aria-disabled={(by === 'up' ? index === 0 : index === count - 1) || undefined}
      onClick={() => onMove(by)}
    >
      {by === 'up' ? <FaArrowUp aria-hidden="true" /> : <FaArrowDown aria-hidden="true" />}
    </Button>
  );
  return (
    <li
      data-stage={stage.key}
      aria-label={name}
      className="@container scroll-mt-4 overflow-hidden rounded-xl border border-border bg-surface [&_textarea]:scroll-mt-14"
    >
      <div className="flex flex-col gap-3 px-3 pt-2 pb-4 @xl:px-4">
        <div className="flex items-center gap-2 large-text:flex-wrap">
          <div className="flex min-w-0 grow flex-col gap-x-2 @xl:flex-row @xl:items-baseline">
            <h3 className="text-base leading-snug font-extrabold md:text-base">{name}</h3>
            <p className="text-sm text-muted">{facts}</p>
          </div>
          <div className="-mr-1 flex items-center large-text:ml-auto">
            {move('up')}
            {move('down')}
            <DropdownMenu
              label={`More for ${name.toLowerCase()}`}
              trigger={<FaEllipsis aria-hidden="true" />}
              triggerClassName={cn(buttonClasses({ variant: 'ghost', iconOnly: true }), 'size-11 rounded-lg md:size-9')}
            >
              {!hasText && (
                <DropdownMenuItem>
                  <button type="button" className={item} onClick={() => setWantsText(true)}>
                    Add a text
                  </button>
                </DropdownMenuItem>
              )}
              <DropdownMenuItem>
                <button type="button" className={item} onClick={onDelete}>
                  Delete the stage
                </button>
              </DropdownMenuItem>
            </DropdownMenu>
          </div>
        </div>
        <LineField
          id={stageFieldId(stage, 'title')}
          label="Title"
          help="One or two words that say what they do. For example: Collect"
          value={stage.title}
          max={MAX_LENGTH_PROGRAM_STAGE_TITLE}
          error={errorOf('title')}
          className="font-bold"
          onChange={(title) => onEdit({ title })}
        />
        <LineField
          id={stageFieldId(stage, 'result')}
          label="At the end of this stage, they have"
          help="A thing that they can look at. For example: ten notes that lead to each other"
          value={stage.result}
          max={MAX_LENGTH_PROGRAM_STAGE_RESULT}
          error={errorOf('result')}
          className=""
          onChange={(result) => onEdit({ result })}
        />
        {hasText && (
          <StageText
            stage={stage}
            autoFocus={wantsText && stage.text === ''}
            error={errorOf('text')}
            onChange={(text) => onEdit({ text })}
          />
        )}
      </div>
      <div className="border-t border-border">{children}</div>
    </li>
  );
}
