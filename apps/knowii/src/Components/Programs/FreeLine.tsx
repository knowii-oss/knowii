import { useState } from 'react';
import { FaRotateLeft } from 'react-icons/fa6';
import { Button } from '@/Components/ui';
import type { EditStep } from './path-editor';
import { counts } from './path-editor';
import { countOf } from './program-words';
import type { FreePreviews } from './use-free-previews';
import { canChange, FIRST_FREE_STEPS, firstToFree, MAKE_FIRST_FREE } from './use-free-previews';

export const freeLineId = (id: string): string => `${id}-free`;

interface FreeLineProps {
  id: string;
  steps: EditStep[];
  free: FreePreviews;
  onFirst: () => void;
  onChoose: () => void;
}

/**
 * Above the path (#1881, free-preview.md, 9.1): how many steps are free, and the way to change several at once
 */
export function FreeLine({ id, steps, free, onFirst, onChoose }: FreeLineProps) {
  const [undoing, setUndoing] = useState(false);
  // Of the last change that "Undo" could not take back: a newer change has its own words
  const [failed, setFailed] = useState<{ turn: number; text: string } | null>(null);
  const { last } = free;
  const counting = steps.filter(counts);
  const isFree = (step: EditStep) => !step.gone && free.accessOf(step)?.access === 'free';
  const required = counting.filter(isFree).length;
  const optional = steps.filter((step) => !step.required && isFree(step)).length;
  const others = counting.filter((step) => free.accessOf(step)?.access === 'members').length;
  const changeable = steps.some((step) => canChange(step, free.accessOf(step)));
  if (required + optional === 0 && !changeable) {
    return null;
  }
  const verb = (count: number) => (count === 1 ? 'is' : 'are');
  const optionalWords = `${countOf(optional, 'optional step')} ${verb(optional)}`;
  const words =
    required > 0
      ? `${required} of ${countOf(counting.length, 'step')} ${required === 1 ? 'is a free preview' : 'are a free preview'}${optional > 0 ? `, ${optionalWords} too` : ''}${others > 0 ? `, and ${others} more ${verb(others)} open to every member` : ''}.`
      : optional > 0
        ? `${optionalWords} a free preview.`
        : null;
  // Of a short path, the first steps are the whole program
  const offersFirst = words === null && counting.length > FIRST_FREE_STEPS && firstToFree(steps, free.accessOf).length > 0;
  const undo = async () => {
    if (last === null || undoing) {
      return;
    }
    setUndoing(true);
    const refusal = await free.setMany(last.back);
    setFailed(refusal === undefined ? null : { turn: last.turn, text: refusal.text });
    setUndoing(false);
  };
  return (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
      {words !== null && (
        <p id={freeLineId(id)} tabIndex={-1} className="min-w-0 rounded">
          {words}
        </p>
      )}
      {changeable && (
        <Button
          id={words === null ? freeLineId(id) : undefined}
          variant="secondary"
          size="sm"
          className="touch-target"
          onClick={offersFirst ? onFirst : onChoose}
        >
          {words !== null ? (
            <>
              Change <span className="sr-only">the free steps</span>
            </>
          ) : offersFirst ? (
            MAKE_FIRST_FREE
          ) : (
            'Choose the free steps'
          )}
        </Button>
      )}
      <div className={last === null ? 'sr-only' : 'flex w-full flex-wrap items-center gap-x-2'}>
        <p role="status" className="font-bold">
          {last && <span key={last.turn}>{failed?.turn === last.turn ? failed.text : last.text}</span>}
        </p>
        {last && (
          <Button
            variant="ghost"
            size="sm"
            className="touch-target"
            aria-busy={undoing || undefined}
            leftIcon={<FaRotateLeft aria-hidden="true" className="size-3" />}
            onClick={() => void undo()}
          >
            Undo <span className="sr-only">the change of the free steps</span>
          </Button>
        )}
      </div>
    </div>
  );
}
