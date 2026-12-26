import { PROGRAM_WORDS } from './program-words';

export interface ProgramProgressBarProps {
  done: number;
  total: number;
}

/**
 * How far the person is in a program (#1864). The words say it, and the bar is for the eye only. A screen reader speaks them
 * again after a mark
 */
export function ProgramProgressBar({ done, total }: ProgramProgressBarProps) {
  return (
    <div className="flex w-full max-w-sm flex-col gap-1.5">
      <span aria-hidden="true" className="flex h-1.5 overflow-hidden rounded-full bg-overlay/15 forced-colors:border">
        <span
          className="rounded-full bg-success transition-[width] duration-300 motion-reduce:transition-none forced-colors:bg-[Highlight]"
          style={{ width: `${total === 0 ? 0 : (100 * done) / total}%` }}
        />
      </span>
      <p role="status" className="text-sm text-muted">
        {PROGRAM_WORDS.stepsDone(done, total)}
      </p>
    </div>
  );
}
