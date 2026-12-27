import { useState } from 'react';
import type { Community } from '@knowii/common';
import { Button, Checkbox, cn, Dialog, DialogCloseButton, InputError, sentence } from '@/Components/ui';
import type { EditStage, EditStep } from './path-editor';
import { numbersOf, stepsIn, titleOf } from './path-editor';
import { countOf, PROGRAM_WORDS } from './program-words';
import type { FreePreviews } from './use-free-previews';
import { canChange, kindOf } from './use-free-previews';

interface FreeStepsDialogProps {
  community: Pick<Community, 'name'>;
  open: boolean;
  steps: EditStep[];
  stages: EditStage[];
  free: FreePreviews;
  /**
   * The pages that are chosen when it opens, with the ones that are free
   */
  first: string[];
  onClose: () => void;
  onSaved: () => void;
  onAfterClose: () => void;
}

export function FreeStepsDialog({ open, onAfterClose, ...rest }: FreeStepsDialogProps) {
  // Each opening starts from what is free then
  const [turn, setTurn] = useState(0);
  const [was, setWas] = useState(open);
  if (was !== open) {
    setWas(open);
    if (open) {
      setTurn(turn + 1);
    }
  }
  const [kept, setKept] = useState(rest.first);
  if (open && kept !== rest.first && kept.join() !== rest.first.join()) {
    setKept(rest.first);
  }
  return <Choice key={turn} {...rest} open={open} first={open ? rest.first : kept} onAfterClose={onAfterClose} />;
}

const NOT_FREE: Partial<Record<EditStep['type'], string>> = {
  course: 'A course cannot be free',
  event: 'An event cannot be free',
  resource: 'A resource cannot be free',
  space: 'A space cannot be free',
};

/**
 * Which steps are free, several at once (#1881, free-preview.md, 9.1): all changes are stored, or none
 */
function Choice({ community, open, steps, stages, free, first, onClose, onSaved, onAfterClose }: FreeStepsDialogProps) {
  const isFree = (step: EditStep) => free.accessOf(step)?.access === 'free';
  const [before] = useState(() => new Set(steps.flatMap((step) => (step.page && isFree(step) ? [step.page.cuid] : []))));
  const [chosen, setChosen] = useState<ReadonlySet<string>>(() => new Set([...before, ...first]));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const numbers = numbersOf(steps);
  const shown = steps.filter((step) => !step.gone);
  const changes = shown.flatMap((step) => {
    const cuid = step.page?.cuid;
    return cuid !== undefined && canChange(step, free.accessOf(step)) && before.has(cuid) !== chosen.has(cuid)
      ? [{ cuid, free_preview: chosen.has(cuid) }]
      : [];
  });
  const more = changes.filter((change) => change.free_preview).length;
  const less = changes.length - more;
  const action =
    changes.length === 0
      ? 'Done'
      : less === 0
        ? `Make ${countOf(more, 'step')} free`
        : more === 0
          ? `Take ${countOf(less, 'free preview')} away`
          : `Make ${more} free, take ${less} away`;
  const reasonOf = (step: EditStep): string | null => {
    const access = free.accessOf(step);
    return access?.access === 'members'
      ? 'Open to every member already'
      : !step.canOpen
        ? 'You cannot open this step'
        : kindOf(step) === null
          ? (NOT_FREE[step.type] ?? null)
          : canChange(step, access)
            ? null
            : 'In a space that you cannot open';
  };
  const save = async () => {
    if (busy) {
      return;
    }
    if (changes.length === 0) {
      onClose();
      return;
    }
    setBusy(true);
    setError(null);
    const refusal = await free.setMany(changes);
    setBusy(false);
    if (refusal === undefined) {
      onSaved();
    } else {
      setError(refusal);
    }
  };

  const rowsOf = (some: EditStep[], label: string) => (
    <ol aria-label={label} className="flex flex-col divide-y divide-border">
      {some.map((step) => {
        const reason = reasonOf(step);
        const number = numbers[steps.indexOf(step)] ?? null;
        const cuid = step.page?.cuid ?? '';
        const space = free.accessOf(step)?.space_name;
        const about = [PROGRAM_WORDS.aboutStep(step.type, step.minutes === '' ? null : Number(step.minutes))];
        const text = (
          <span className="min-w-0 grow">
            <span className={cn('block wrap-break-word', reason === null && 'font-bold')}>
              {number !== null && `${number}. `}
              <span dir="auto">{titleOf(step)}</span>
            </span>
            <span className="block text-sm text-muted">
              {reason ?? (
                <>
                  {about}
                  {space !== undefined && <>, {sentence`in ${space}`}</>}
                </>
              )}
              {number === null && !step.required && '. Optional'}
            </span>
          </span>
        );
        return (
          <li key={step.key}>
            {reason === null ? (
              <label className="flex min-h-11 cursor-pointer items-start gap-3 py-2.5 hover:bg-overlay/5">
                <Checkbox
                  checked={chosen.has(cuid)}
                  onChange={(event) => {
                    const next = new Set(chosen);
                    if (event.target.checked) {
                      next.add(cuid);
                    } else {
                      next.delete(cuid);
                    }
                    setChosen(next);
                  }}
                />
                {text}
              </label>
            ) : (
              <div className="flex min-h-11 items-start gap-3 py-2.5">
                <span aria-hidden="true" className="flex size-6 shrink-0 items-center justify-center text-muted">
                  {isFree(step) ? '✓' : '–'}
                </span>
                {text}
              </div>
            )}
          </li>
        );
      })}
    </ol>
  );

  return (
    <Dialog
      open={open}
      onClose={() => !busy && onClose()}
      onAfterClose={onAfterClose}
      size="md"
      title="Choose the free steps"
      description={sentence`Every member of ${community.name} can open a free lesson, also in its course and in other programs. They see the name of its space.`}
      footer={
        <>
          <DialogCloseButton variant="ghost" disabled={busy}>
            Cancel
          </DialogCloseButton>
          <Button autoFocus loading={busy} onClick={() => void save()}>
            {action}
          </Button>
        </>
      }
    >
      {stages.length === 1 ? (
        rowsOf(shown, 'Steps')
      ) : (
        <div className="flex flex-col gap-5">
          {stages.map((stage, at) => {
            const mine = stepsIn(shown, stage.key);
            const name = `Stage ${at + 1}${stage.title.trim() === '' ? '' : `: ${stage.title.trim()}`}`;
            return mine.length === 0 ? null : (
              <section key={stage.key}>
                <h3 className="text-base font-extrabold md:text-base">{name}</h3>
                {rowsOf(mine, name)}
              </section>
            );
          })}
        </div>
      )}
      {/* Under a long list, the reason comes into view above the buttons */}
      {error !== null && (
        <div key={error} ref={(element) => element?.scrollIntoView({ block: 'nearest' })}>
          <InputError className="mt-3" message={error} />
        </div>
      )}
    </Dialog>
  );
}
