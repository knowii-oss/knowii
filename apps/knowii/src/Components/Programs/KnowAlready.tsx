import { useState } from 'react';
import type { ProgramStep } from '@knowii/common';
import { Button, cn, ConfirmDialog } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramFollow, StageMarks } from './use-program-progress';

/**
 * A quiet control of the page of a program: 44 px high on a phone, and its words start where the text does
 */
export const quietButton = '-mx-3 min-h-11 text-muted underline underline-offset-2 hover:text-primary md:min-h-8';

export interface KnowAlreadyProps {
  /**
   * The required steps of the stage that the person can mark and did not do
   */
  left: ProgramStep[];
  stageCuid: string;
  /**
   * The title of the stage, when the program has several (#1865): it tells the buttons of the page apart
   */
  stageTitle?: string | null;
  follow: ProgramFollow;
}

/**
 * "I know this already" (#1864, design 4.1): marks what is left in one action, after a question that says what happens.
 * "Undo" takes the place of the button and takes back these marks only. One control for both words, so the focus stays on it
 */
export function KnowAlready({ left, stageCuid, stageTitle, follow }: KnowAlreadyProps) {
  const [asking, setAsking] = useState(false);
  const [marked, setMarked] = useState<StageMarks | null>(null);
  const [undoing, setUndoing] = useState(false);
  // One step has its number to press
  if (marked === null && left.length < 2 && !asking) {
    return null;
  }

  const undo = async (marks: StageMarks) => {
    setUndoing(true);
    if (await follow.unmarkStage(stageCuid, marks)) {
      setMarked(null);
    }
    setUndoing(false);
  };
  return (
    <div className="flex flex-wrap items-center text-sm">
      <p role="status" className={cn(marked !== null && 'mr-3')}>
        {marked !== null && PROGRAM_WORDS.markedAsDone(marked.steps.length)}
      </p>
      <Button
        variant="ghost"
        size="sm"
        className={quietButton}
        loading={undoing}
        onClick={() => (marked === null ? setAsking(true) : void undo(marked))}
      >
        {marked === null ? PROGRAM_WORDS.knowAlready : PROGRAM_WORDS.undo}
        {stageTitle && <span className="sr-only">: {stageTitle}</span>}
      </Button>
      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        title={PROGRAM_WORDS.knowTitle(left.length, stageTitle !== undefined)}
        description={PROGRAM_WORDS.knowText}
        confirmLabel={PROGRAM_WORDS.knowConfirm(left.length)}
        confirmVariant="primary"
        onConfirm={async () => {
          const result = await follow.markStage(stageCuid);
          if (!result.ok) {
            return result.message;
          }
          setMarked(result.data.steps.length > 0 ? result.data : null);
          setAsking(false);
          return undefined;
        }}
      />
    </div>
  );
}
