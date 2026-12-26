import type { ProgramStage } from '@knowii/common';
import { Checkbox, cn } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramFollow } from './use-program-progress';

export interface ResultMarkProps {
  stage: ProgramStage;
  follow: ProgramFollow;
  /**
   * The words beside the box: "I have the result", or the result itself in a list of results
   */
  words?: 'mark' | 'result';
  className?: string | undefined;
}

/**
 * The person says that they have the result of a stage (#1865, design 6.2). It is a mark for themselves: nothing waits for it
 */
export function ResultMark({ stage, follow, words = 'mark', className }: ResultMarkProps) {
  const checked = follow.pending[stage.cuid] ?? stage.has_result;
  return (
    <label className={cn('flex min-h-11 cursor-pointer items-start gap-3', className)}>
      <Checkbox className="mt-px" checked={checked} onChange={(event) => void follow.markResult(stage, event.target.checked)} />
      {words === 'mark' ? (
        <span className="flex min-w-0 flex-col">
          <span className="font-bold">
            {PROGRAM_WORDS.haveResult}
            <span className="sr-only">: {stage.result}.</span>
          </span>{' '}
          <span className="text-sm text-muted">{PROGRAM_WORDS.onlyYouSeeThis}</span>
        </span>
      ) : (
        <span dir="auto" className="min-w-0 wrap-break-word">
          {stage.result}
        </span>
      )}
    </label>
  );
}
