import { useId, useState } from 'react';
import type { Cohort, Program } from '@knowii/common';
import { Button, Checkbox, ConfirmDialog } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { COHORT_WORDS } from './cohort-words';
import { quietButton } from './KnowAlready';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramFollow } from './use-program-progress';

/**
 * The dialog gives the focus back to the button that opened it 250 ms after the close. That button is gone after a leave
 */
const AFTER_THE_DIALOG_MS = 300;

/**
 * The end of the page of a started program (#1864, design 4.4): who sees the progress, and the way out
 */
export function LeaveProgram({ program, follow, cohort }: { program: Program; follow: ProgramFollow; cohort?: Cohort | undefined }) {
  const id = useId();
  const [asking, setAsking] = useState(false);
  const [forget, setForget] = useState(false);
  const isStarted = Boolean(program.progress?.started_at);
  const completedAt = program.progress?.completed_at ?? null;
  return (
    <>
      {isStarted && (
        <div className="flex flex-wrap items-center justify-between gap-x-6 border-t border-border pt-4 text-sm text-muted">
          <p>{cohort ? COHORT_WORDS.seen(cohort) : PROGRAM_WORDS.onlyYou}</p>
          <Button
            variant="ghost"
            size="sm"
            className={quietButton}
            onClick={() => {
              setForget(false);
              setAsking(true);
            }}
          >
            {PROGRAM_WORDS.leave}
          </Button>
        </div>
      )}
      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        onAfterClose={() => {
          if (!isStarted) {
            setTimeout(() => pageTitle()?.focus(), AFTER_THE_DIALOG_MS);
          }
        }}
        title={PROGRAM_WORDS.leaveTitle(program.title)}
        description={program.archived ? PROGRAM_WORDS.leaveArchivedText : PROGRAM_WORDS.leaveText(completedAt)}
        confirmLabel={PROGRAM_WORDS.leaveConfirm}
        confirmVariant="primary"
        onConfirm={async () => {
          const error = await follow.leave(forget);
          if (error === undefined) {
            setAsking(false);
          }
          return error;
        }}
      >
        <label className="flex cursor-pointer items-start gap-3">
          <Checkbox checked={forget} aria-describedby={id} onChange={(event) => setForget(event.target.checked)} />
          <span>{PROGRAM_WORDS.forget}</span>
        </label>
        <p id={id} className="mt-1 ml-9 text-sm text-muted">
          {PROGRAM_WORDS.forgetHelp}
        </p>
      </ConfirmDialog>
    </>
  );
}
