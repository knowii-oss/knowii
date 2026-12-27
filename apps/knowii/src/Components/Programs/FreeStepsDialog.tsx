import { useId, useState } from 'react';
import type { Community, FreePreviewChange } from '@knowii/common';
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
 * A step that the server did not take, with its number and its title of that moment
 */
interface Refused {
  step: EditStep;
  number: number | null;
  text: string;
}

/**
 * Which steps are free, several at once (#1881, free-preview.md, 9.1): all changes are stored, or none. A step that the person
 * did not touch follows what another person does with it
 */
function Choice({ community, open, steps, stages, free, first, onClose, onSaved, onAfterClose }: FreeStepsDialogProps) {
  const errorId = useId();
  const isFree = (step: EditStep) => free.accessOf(step)?.access === 'free';
  // By the cuid of the page: only what the person chose, and what is chosen when it opens
  const [touched, setTouched] = useState<ReadonlyMap<string, boolean>>(() => new Map(first.map((cuid) => [cuid, true])));
  const isChosen = (step: EditStep) => touched.get(step.page?.cuid ?? '') ?? isFree(step);
  const [busy, setBusy] = useState(false);
  // The words of the button stay while it saves and while the window closes
  const [sent, setSent] = useState<FreePreviewChange[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refused, setRefused] = useState<Refused | null>(null);
  // The step that was refused keeps its row and its number, also when it is deleted now
  const all = steps.map((step) => (step.key === refused?.step.key ? refused.step : step));
  const numbers = numbersOf(all);
  const shown = all.filter((step) => !step.gone);
  const lostOf = (step: EditStep) => {
    const now = steps.find((one) => one.key === step.key);
    return now === undefined ? 'deleted' : free.lostOf(now);
  };
  const changes =
    sent ??
    shown.flatMap((step) => {
      const cuid = step.page?.cuid;
      return cuid !== undefined && lostOf(step) === null && canChange(step, free.accessOf(step)) && isFree(step) !== isChosen(step)
        ? [{ cuid, free_preview: isChosen(step) }]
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
    const lost = lostOf(step);
    return lost === 'deleted'
      ? 'It was deleted'
      : access?.access === 'members'
        ? 'Open to every member already'
        : lost === 'closed'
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
    setSent(changes);
    setError(null);
    setRefused(null);
    const refusal = await free.setMany(changes);
    setBusy(false);
    if (refusal === undefined) {
      onSaved();
      return;
    }
    setSent(null);
    setError(refusal.text);
    const at = all.findIndex((step) => refusal.cuid !== undefined && step.page?.cuid === refusal.cuid);
    const step = all[at];
    setRefused(step ? { step, number: numbers[at] ?? null, text: refusal.text } : null);
  };

  const rowsOf = (some: EditStep[], label: string) => (
    <ol aria-label={label} className="flex flex-col divide-y divide-border">
      {some.map((step) => {
        const reason = reasonOf(step);
        const number = numbers[all.indexOf(step)] ?? null;
        const cuid = step.page?.cuid ?? '';
        const isRefused = step.key === refused?.step.key;
        const space = free.accessOf(step)?.space_name;
        const about = [PROGRAM_WORDS.aboutStep(step.type, step.minutes === '' ? null : Number(step.minutes))];
        const text = (
          <span className="min-w-0 grow">
            <span className={cn('block wrap-break-word', reason === null && 'font-bold')}>
              {number !== null && `${number}. `}
              <span dir="auto">{titleOf(step)}</span>
            </span>
            <span className={cn('block text-sm', isRefused ? 'text-danger-text' : 'text-muted')}>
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
          <li key={step.key} className={cn(isRefused && 'border-l-4 border-l-danger-text pl-3')}>
            {reason === null ? (
              <label className="flex min-h-11 cursor-pointer items-start gap-3 py-2.5 hover:bg-overlay/5">
                <Checkbox
                  checked={isChosen(step)}
                  aria-invalid={isRefused || undefined}
                  aria-describedby={isRefused ? errorId : undefined}
                  onChange={(event) => {
                    if (busy) {
                      return;
                    }
                    const next = new Map(touched);
                    next.delete(cuid);
                    if (event.target.checked !== isFree(step)) {
                      next.set(cuid, event.target.checked);
                    }
                    setTouched(next);
                  }}
                />
                {text}
              </label>
            ) : (
              <div className="flex min-h-11 items-start gap-3 py-2.5">
                <span aria-hidden="true" className="flex size-6 shrink-0 items-center justify-center text-muted">
                  {isFree(step) && lostOf(step) === null ? '✓' : '–'}
                </span>
                {text}
              </div>
            )}
          </li>
        );
      })}
    </ol>
  );

  const refusalWords = () => {
    if (refused === null) {
      return error;
    }
    const { step, number, text } = refused;
    const title = titleOf(step);
    const place = number === null ? 'The optional step' : `Step ${number},`;
    const pause = number === null ? '' : ',';
    const next = changes.length > 0 ? ' Try again without it.' : '';
    switch (lostOf(step)) {
      case 'deleted':
        return sentence`${place} ${title}${pause} was deleted, so nothing changed.${next}`;
      case 'closed':
        return sentence`${place} ${title}${pause} is closed for you now, so nothing changed.${next}`;
      default:
        return sentence`${place} ${title}: ${text} Nothing changed. Take this step out of your choice, then try again.`;
    }
  };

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
          <InputError id={errorId} className="mt-3">
            {refusalWords()}
          </InputError>
        </div>
      )}
    </Dialog>
  );
}
