import { useCallback, useRef, useState } from 'react';
import type { Community, Program, ProgramCheckLine } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { FaCheck, FaChevronDown, FaTriangleExclamation } from 'react-icons/fa6';
import { Button, ConfirmDialog, Spinner } from '@/Components/ui';
import { countOf } from './program-words';
import { MAKE_FIRST_FREE } from './use-free-previews';

/**
 * What the check of the program says. `failed`: nobody knows, which is not "nothing to look at"
 */
export type CheckResult = ProgramCheckLine[] | 'loading' | 'failed';

/**
 * The check of the version that is saved (#1867): at the opening of the editor, after each save, and before the publication
 */
export function useProgramCheck({ cuid }: Pick<Community, 'cuid'>) {
  const [result, setResult] = useState<CheckResult>('loading');
  const [asked, setAsked] = useState<ProgramCheckLine | null>(null);
  const waiting = useRef<((yes: boolean) => void) | null>(null);
  // The last question to the server: an older answer that comes later says nothing
  const last = useRef<{ version: string; marks: number; turn: number }>({ version: '', marks: 0, turn: 0 });

  const load = useCallback(
    async (program: Pick<Program, 'cuid' | 'version'>): Promise<ProgramCheckLine[]> => {
      const turn = last.current.turn + 1;
      last.current = { ...last.current, version: versionOf(program), turn };
      const answer = await knowiiApiClient.communities.programs.check(cuid, program.cuid);
      if (last.current.turn === turn) {
        setResult(answer.ok ? answer.data : 'failed');
      }
      return answer.ok ? answer.data : [];
    },
    [cuid],
  );

  /**
   * The version that the page shows now. The publication can have asked for it already. A free preview changes no version, but
   * it changes what a person can try (#1881): `marks` counts these changes
   */
  const follow = useCallback(
    (program: Pick<Program, 'cuid' | 'version'>, marks: number): void => {
      if (last.current.version !== versionOf(program) || last.current.marks !== marks) {
        last.current.marks = marks;
        void load(program);
      }
    },
    [load],
  );

  /**
   * One question at most, and only when nobody could complete the program. A check that did not load stops nobody
   */
  const mayPublish = async (saved: Program): Promise<boolean> => {
    const question = (await load(saved)).find((line) => line.asks);
    if (question === undefined) {
      return true;
    }
    setAsked(question);
    return new Promise((resolve) => {
      waiting.current = resolve;
    });
  };
  const answer = (yes: boolean): void => {
    setAsked(null);
    waiting.current?.(yes);
    waiting.current = null;
  };

  return { result, asked, load, follow, mayPublish, answer };
}

const versionOf = ({ cuid, version }: Pick<Program, 'cuid' | 'version'>): string => `${cuid}:${version ?? 0}`;

// What the line leads to, under its words (#1881)
const WAYS: Partial<Record<ProgramCheckLine['code'], string>> = {
  nothing_to_try: MAKE_FIRST_FREE,
  closed_start: 'Go to the switch of step 1',
};

const isWarning = (line: ProgramCheckLine): boolean => line.asks || line.code === 'no_group';

const ROW =
  'flex min-h-11 w-full cursor-pointer items-start gap-2.5 px-4 py-2.5 text-left text-sm hover:bg-overlay/5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary';
const TITLE = 'flex min-h-11 items-center gap-2.5 px-4 py-2.5';

export interface CheckBoxProps {
  result: CheckResult;
  /**
   * The page has changes that the check did not see
   */
  dirty: boolean;
  onGo: (line: ProgramCheckLine) => void;
  onRetry: () => void;
}

/**
 * What the managers should know before people start (#1867, design 6.5). It stops nothing. Beside the path on a wide page, and
 * a closed box above it on a narrow one
 */
export function CheckBox({ result, dirty, onGo, onRetry }: CheckBoxProps) {
  const lines = typeof result === 'string' ? [] : result;
  const title =
    result === 'loading'
      ? 'Checking the program'
      : result === 'failed'
        ? 'The check did not load'
        : lines.length === 0
          ? 'The check found nothing'
          : `${countOf(lines.length, 'thing')} to look at`;
  const note = dirty
    ? 'This is about the version that is saved. Save, and the check runs again.'
    : lines.length === 0
      ? null
      : lines[0]?.code === 'no_group'
        ? 'People who started it go on.'
        : 'None of this stops you.';
  const mark =
    result === 'loading' ? (
      <span aria-hidden="true">
        <Spinner size="sm" />
      </span>
    ) : result === 'failed' || lines.some(isWarning) ? (
      <FaTriangleExclamation aria-hidden="true" className="size-4 shrink-0 text-warning" />
    ) : lines.length === 0 ? (
      <FaCheck aria-hidden="true" className="size-4 shrink-0 text-success" />
    ) : null;
  const body =
    result === 'loading' ? null : result === 'failed' ? (
      <div className="flex flex-col items-start gap-2 px-4 py-3 text-sm">
        <p>You can still save and publish.</p>
        <Button variant="secondary" size="sm" className="touch-target" onClick={onRetry}>
          Try again
        </Button>
      </div>
    ) : lines.length === 0 && note === null ? null : (
      <>
        {lines.length > 0 && (
          <ul className="flex flex-col divide-y divide-border">
            {lines.map((line, at) => (
              // Two lines can have the same words
              <li key={at}>
                <button type="button" className={ROW} onClick={() => onGo(line)}>
                  {isWarning(line) ? (
                    <FaTriangleExclamation aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-warning" />
                  ) : (
                    <span aria-hidden="true" className="mx-1.25 mt-2 size-1.5 shrink-0 rounded-full bg-overlay/60" />
                  )}
                  <span className="min-w-0 wrap-anywhere">
                    {line.text}
                    {WAYS[line.code] !== undefined && (
                      <span className="mt-1 block text-secondary-text underline underline-offset-2">{WAYS[line.code]}</span>
                    )}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
        {note !== null && <p className="border-t border-border px-4 py-2.5 text-xs text-muted first:border-t-0">{note}</p>}
      </>
    );

  return (
    <aside aria-label="Check of the program" className="readable-width min-w-0 @4xl:col-start-2 @4xl:row-start-2 @4xl:row-end-5">
      {body === null ? (
        <p className={`${TITLE} rounded-xl border border-border bg-surface font-bold @4xl:hidden`}>
          {mark}
          {title}
        </p>
      ) : (
        <details className="group rounded-xl border border-border bg-surface @4xl:hidden">
          <summary className={`${TITLE} cursor-pointer list-none rounded-xl font-bold select-none [&::-webkit-details-marker]:hidden`}>
            {mark}
            <span className="grow">{title}</span>
            <FaChevronDown
              aria-hidden="true"
              className="size-3 text-muted transition-transform group-open:rotate-180 motion-reduce:transition-none"
            />
          </summary>
          <div className="border-t border-border">{body}</div>
        </details>
      )}
      <div className="sticky top-4 hidden max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-xl border border-border bg-surface @4xl:block">
        <h2 className={`${TITLE} border-border text-base font-extrabold not-last:border-b md:text-base`}>
          {mark}
          {title}
        </h2>
        {body}
      </div>
    </aside>
  );
}

/**
 * The one question before the publication. With "Go back to the steps" the program stays a draft, which is saved.
 *
 * The answer comes when the window is away: before that, the page behind it takes no focus
 */
export function PublishAnyway({ asked, onAnswer }: { asked: ProgramCheckLine | null; onAnswer: (yes: boolean) => void }) {
  const [choice, setChoice] = useState<boolean | null>(null);
  return (
    <ConfirmDialog
      open={asked !== null && choice === null}
      size="md"
      title="Publish it with closed steps?"
      description={asked?.text}
      cancelLabel="Go back to the steps"
      confirmLabel="Publish it"
      confirmVariant="primary"
      onClose={() => setChoice(false)}
      onConfirm={() => setChoice(true)}
      onAfterClose={() => {
        // The window gives the focus back in this turn
        window.setTimeout(() => {
          setChoice(null);
          onAnswer(choice === true);
        }, 0);
      }}
    >
      <p className="text-sm">
        They can start it and do the other steps. To let them complete it, make the closed steps optional, choose others, or open their
        spaces for them.
      </p>
    </ConfirmDialog>
  );
}
