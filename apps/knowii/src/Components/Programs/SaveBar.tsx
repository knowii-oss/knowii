import type { ReactNode } from 'react';
import { useEffect, useRef } from 'react';
import { Link } from '@inertiajs/react';
import { FaCheck, FaCircleExclamation, FaCircleInfo, FaRotateLeft } from 'react-icons/fa6';
import { PLAN_REFUSAL_WORDS } from '@/Components/Communities/plan-refusal-words';
import { Button, cn } from '@/Components/ui';
import type { Missing } from './path-editor';
import { PROGRAM_WORDS } from './program-words';
import type { SaveNote } from './use-program-draft';

const lineLink = 'min-h-8 cursor-pointer text-left text-sm text-secondary-text underline underline-offset-2 max-md:min-h-11';

export interface SaveBarProps {
  /**
   * The members see the program: one button, "Save"
   */
  isPublic: boolean;
  /**
   * An archived program: "Save" keeps it so, and "Publish again" brings it back
   */
  isArchived: boolean;
  isNew: boolean;
  dirty: boolean;
  hasSteps: boolean;
  busy: 'save' | 'publish' | null;
  note: SaveNote | null;
  /**
   * What the last change of the path did, with a number that changes each time
   */
  message: { text: string; turn: number };
  /**
   * The lines to repair, once the person asked to publish
   */
  missing: Missing[];
  /**
   * What "Undo" takes back. Undefined: nothing
   */
  undoText: string | undefined;
  saveId: string;
  onUndo: () => void;
  onRepair: (line: Missing) => void;
  onSave: () => void;
  onPublish: () => void;
  /**
   * The person can look at the changes of the other manager again
   */
  onShowConflict: (() => void) | undefined;
  /**
   * The program is not there any more
   */
  onSaveAsNew: (() => void) | undefined;
  /**
   * The page of a program that the members see
   */
  programHref: string | undefined;
  /**
   * A question about older changes waits for its answer
   */
  inert: boolean;
}

/**
 * The end of the editor (#1863): what happened last, "Undo", what is missing, and the save. It stays in view on a screen of
 * some height, and there the browser scrolls a field that gets the focus to a place above it
 */
export function SaveBar(props: SaveBarProps) {
  const {
    isPublic,
    isArchived,
    isNew,
    dirty,
    hasSteps,
    busy,
    note,
    message,
    missing,
    undoText,
    saveId,
    onUndo,
    onRepair,
    onSave,
    onPublish,
    onShowConflict,
    onSaveAsNew,
    programHref,
    inert,
  } = props;
  const bar = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const element = bar.current;
    if (!element) {
      return;
    }
    const root = document.documentElement;
    const makeRoom = () => {
      const isSticky = getComputedStyle(element).position === 'sticky';
      root.style.scrollPaddingBottom = isSticky ? `${Math.ceil(element.offsetHeight + 16)}px` : '';
    };
    const observer = new ResizeObserver(makeRoom);
    observer.observe(element);
    window.addEventListener('resize', makeRoom);
    return () => {
      observer.disconnect();
      window.removeEventListener('resize', makeRoom);
      root.style.scrollPaddingBottom = '';
    };
  }, []);

  const isError = note?.kind === 'error';
  // What to do comes after a sentence: below it
  const wraps = isError || onShowConflict !== undefined;
  const status: ReactNode =
    note !== null ? (
      <>
        {note.kind === 'saved' ? (
          <FaCheck aria-hidden="true" className="mt-1 size-3.5 shrink-0 text-success" />
        ) : note.kind === 'info' ? (
          <FaCircleInfo aria-hidden="true" className="mt-1 size-3.5 shrink-0 text-muted" />
        ) : (
          <FaCircleExclamation aria-hidden="true" className="mt-1 size-3.5 shrink-0 text-danger-text" />
        )}
        <span>{note.text}</span>
      </>
    ) : message.text !== '' ? (
      // Another element each time: the same words twice are said twice
      <span dir="auto" key={message.turn} className="line-clamp-2">
        {message.text}
      </span>
    ) : (
      <span className="text-muted">{dirty || isNew ? 'Not saved yet' : 'Everything is saved'}</span>
    );

  return (
    <div
      ref={bar}
      role="group"
      inert={inert}
      aria-label="Save the program"
      className="z-20 col-start-1 -mx-4 max-w-3xl min-w-0 border-y border-border bg-surface-elevated px-4 py-3 shadow-up large-text:-mx-[16px] large-text:px-[16px] sm:mx-0 sm:rounded-xl sm:border-x [@media(min-height:37.5rem)]:sticky [@media(min-height:37.5rem)]:bottom-0"
    >
      {missing.length > 0 && (
        <div className="mb-3 max-h-[33dvh] overflow-y-auto border-b border-border pb-3">
          <p className="text-sm font-bold">
            {missing.length === 1
              ? 'One thing is missing before you can publish:'
              : `${missing.length} things are missing before you can publish:`}
          </p>
          <ul className="mt-1 flex flex-wrap gap-x-5">
            {missing.map((line) => (
              <li key={line.text}>
                <button type="button" className={lineLink} onClick={() => onRepair(line)}>
                  {line.text}
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 in-[[inert]]:opacity-50">
        {/* A sentence has its own line from sm up. The buttons are then in one row with "Save" */}
        <div
          className={cn(
            'flex min-h-8 min-w-0 grow basis-60 items-center gap-x-3 text-sm large-text:flex-wrap',
            wraps && 'flex-wrap sm:contents',
          )}
        >
          <p role="status" className={cn('flex min-w-0 items-start gap-2 wrap-anywhere', wraps && 'flex-1 basis-40 sm:basis-full')}>
            {status}
          </p>
          {undoText !== undefined && (
            <Button
              size="sm"
              variant="ghost"
              className={cn('touch-target -my-1.5 ml-auto', wraps && 'sm:my-0 sm:-ml-3')}
              leftIcon={<FaRotateLeft aria-hidden="true" className="size-3" />}
              aria-keyshortcuts="Control+Z Meta+Z"
              onClick={onUndo}
            >
              {/* Beside an error, the bar does not say the last change any more: "Undo" says what it takes back */}
              <span className="max-w-72 truncate">
                Undo<span className={isError ? 'max-sm:sr-only' : 'sr-only'}>: {undoText}</span>
              </span>
            </Button>
          )}
          {onShowConflict !== undefined && (
            <button type="button" className={`${lineLink} shrink-0`} onClick={onShowConflict}>
              See what changed
            </button>
          )}
          {/* In a new tab: what is not saved stays here */}
          {note?.planUrl !== undefined && (
            <a href={note.planUrl} target="_blank" rel="noreferrer" className={cn(lineLink, 'inline-flex shrink-0 items-center')}>
              {PLAN_REFUSAL_WORDS.seePlans} <span className="sr-only">{PLAN_REFUSAL_WORDS.inNewTab}</span>
            </a>
          )}
          {onSaveAsNew !== undefined && (
            <button type="button" className={`${lineLink} shrink-0`} onClick={onSaveAsNew}>
              Save as a new program
            </button>
          )}
          {/* With changes, it would ask what to do with them */}
          {programHref !== undefined && !dirty && (
            <Link href={programHref} className={cn(lineLink, 'inline-flex shrink-0 items-center', undoText === undefined && 'ml-auto')}>
              {PROGRAM_WORDS.openProgram}
            </Link>
          )}
        </div>
        <div className={cn('flex flex-wrap gap-2 max-sm:w-full', wraps && 'sm:ml-auto')}>
          <Button
            id={saveId}
            variant={isPublic && dirty ? 'primary' : 'secondary'}
            className="touch-target max-sm:grow"
            aria-keyshortcuts="Control+S Meta+S"
            loading={busy === 'save'}
            onClick={onSave}
          >
            {isPublic ? 'Save' : 'Save the draft'}
          </Button>
          {(!isPublic || isArchived) && (
            <Button
              variant={hasSteps && !(isArchived && dirty) ? 'primary' : 'secondary'}
              className="touch-target max-sm:grow"
              loading={busy === 'publish'}
              onClick={onPublish}
            >
              {isArchived ? PROGRAM_WORDS.publishAgain : 'Publish'}
            </Button>
          )}
        </div>
      </div>
    </div>
  );
}
