import type { KeyboardEvent, ReactNode } from 'react';
import { useId } from 'react';
import type { Community } from '@knowii/common';
import { characterCount, MAX_LENGTH_PROGRAM_STEP_ONLY_IF, MAX_LENGTH_PROGRAM_STEP_TITLE, PAGE_URL } from '@knowii/common';
import { FaArrowDown, FaArrowUp, FaArrowUpRightFromSquare, FaChevronDown, FaLock, FaTrash, FaTriangleExclamation } from 'react-icons/fa6';
import { Button, CharacterCount, Checkbox, cn, InputError, InputLabel, Select, TextInput } from '@/Components/ui';
import type { EditStep, StepError, StepField } from './path-editor';
import { nameOf, titleOf, webAddressIn } from './path-editor';
import { hostOf } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

/**
 * A title of this many characters fits beside the buttons of its row on a phone of 360 px
 */
const SHORT_TITLE = 15;

export interface StepEditorProps {
  community: Pick<Community, 'slug'>;
  step: EditStep;
  index: number;
  /**
   * The number that the members see. Null for an optional step, and for one that lost its page
   */
  number: number | null;
  steps: EditStep[];
  open: boolean;
  error: StepError | undefined;
  onOpen: (open: boolean) => void;
  onEdit: (changes: Partial<EditStep>) => void;
  onPlace: (to: number, by: 'up' | 'down' | 'place') => void;
  onRemove: () => void;
  onReplace: () => void;
}

export const stepTitleId = (step: Pick<EditStep, 'key'>): string => `step-title-${step.key}`;
export const stepMoveId = (step: Pick<EditStep, 'key'>, by: 'up' | 'down'): string => `step-${by}-${step.key}`;
export const stepFieldId = (step: Pick<EditStep, 'key'>, field: StepField): string => `step-field-${field}-${step.key}`;

const block = 'flex flex-col';
const help = 'mt-1 text-xs text-muted';
// Above the button that covers the row
const above = 'relative z-10';
const small = 'h-11 @xl:h-9';

/**
 * One step of the path (#1863), as the members see it, with the buttons that move it. The whole row opens its words in place.
 */
export function StepEditor({
  community,
  step,
  index,
  number,
  steps,
  open,
  error,
  onOpen,
  onEdit,
  onPlace,
  onRemove,
  onReplace,
}: StepEditorProps) {
  const panelId = useId();
  const title = titleOf(step);
  const isPage = step.type !== 'link';
  // The host of a web address, as the members read it
  const host = isPage ? null : hostOf(webAddressIn(step.url) ?? '');
  const about = step.gone
    ? PROGRAM_WORDS.aboutStep(step.type, null)
    : `${PROGRAM_WORDS.aboutStep(step.type, step.minutes === '' ? null : Number(step.minutes), host)}${step.minutes === '' ? ', no time yet' : ''}`;
  const isShort = characterCount(title) <= SHORT_TITLE;

  const move = (by: 'up' | 'down'): ReactNode => (
    <Button
      variant="ghost"
      iconOnly
      id={stepMoveId(step, by)}
      className="size-11 @xl:size-9"
      aria-label={`Move ${by}: ${nameOf(step)}`}
      aria-disabled={(by === 'up' ? index === 0 : index === steps.length - 1) || undefined}
      onClick={() => onPlace(index + (by === 'up' ? -1 : 1), by)}
    >
      {by === 'up' ? <FaArrowUp aria-hidden="true" /> : <FaArrowDown aria-hidden="true" />}
    </Button>
  );

  return (
    <li data-step={step.key} className={cn('scroll-mt-4', open && 'bg-overlay/3')}>
      <div
        className={cn(
          'relative grid grid-cols-[1.75rem_minmax(0,1fr)_auto] items-start gap-x-3 px-3 pt-3 pb-1 @xl:grid-cols-[1.75rem_minmax(0,1fr)_auto_auto] @xl:items-center @xl:px-4 @xl:py-2',
          isShort && 'pb-3',
          !open && 'transition-colors hover:bg-overlay/5',
        )}
      >
        <span
          aria-hidden="true"
          className={cn(
            'mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full text-sm font-bold @xl:mt-0',
            step.gone ? 'text-warning' : !step.canOpen ? 'text-muted' : number !== null && 'border border-border-strong',
          )}
        >
          {step.gone ? <FaTriangleExclamation className="size-4" /> : step.canOpen ? number : <FaLock className="size-3.5" />}
        </span>
        <div className={cn('min-w-0 pt-0.5 @xl:col-span-1 @xl:pt-0', !isShort && 'col-span-2')}>
          <button
            type="button"
            id={stepTitleId(step)}
            aria-expanded={open}
            aria-controls={open ? panelId : undefined}
            className="max-w-full cursor-pointer rounded text-left font-bold wrap-break-word after:absolute after:inset-0 after:content-['']"
            onClick={() => onOpen(!open)}
          >
            <span dir="auto">{title}</span>
            {!isPage && <FaArrowUpRightFromSquare aria-hidden="true" className="mb-0.5 ml-1.5 inline size-3 text-muted" />}
            {!step.required && (
              <>
                {' '}
                <span className="sr-only">(optional)</span>
              </>
            )}
          </button>
          {step.gone && <p className="text-sm">The page of this step was deleted. Members do not see the step.</p>}
          {!step.gone && !step.canOpen && step.ownTitle.trim() === '' && <p className="text-sm text-muted">Another manager added it.</p>}
          {!step.required && (
            <p className="text-sm text-muted">
              Optional
              {step.onlyIf.trim() !== '' && (
                <>
                  : <span dir="auto">{step.onlyIf}</span>
                </>
              )}
            </p>
          )}
          {error !== undefined && !open && <p className="text-sm text-danger-text">{error.text}</p>}
        </div>
        <p className="col-start-2 self-center text-sm wrap-anywhere text-muted @xl:col-start-3 @xl:row-start-1">{about}</p>
        <div
          className={cn(
            above,
            '-mr-1 flex items-center @xl:col-start-4 @xl:row-start-1',
            isShort && 'col-start-3 row-span-2 row-start-1 -mt-1 @xl:row-span-1 @xl:mt-0',
          )}
        >
          {move('up')}
          {move('down')}
          <FaChevronDown
            aria-hidden="true"
            className={cn(
              'pointer-events-none mx-2 size-3 text-muted transition-transform motion-reduce:transition-none',
              open && 'rotate-180',
            )}
          />
        </div>
        {step.gone && !open && (
          <div className={cn(above, 'col-span-2 col-start-2 flex flex-wrap gap-2 pt-1 pb-2')}>
            <Button size="sm" variant="secondary" className={small} onClick={onReplace}>
              Choose another <span className="sr-only">page for: {nameOf(step)}</span>
            </Button>
            <Button size="sm" variant="ghost" className={small} onClick={onRemove}>
              Remove<span className="sr-only">: {nameOf(step)}</span>
            </Button>
          </div>
        )}
      </div>
      {open && (
        <StepFields
          panelId={panelId}
          community={community}
          step={step}
          index={index}
          steps={steps}
          error={error}
          onClose={() => onOpen(false)}
          onEdit={onEdit}
          onPlace={onPlace}
          onRemove={onRemove}
          onReplace={onReplace}
        />
      )}
    </li>
  );
}

type StepFieldsProps = Omit<StepEditorProps, 'open' | 'number' | 'onOpen'> & { panelId: string; onClose: () => void };

/**
 * The words of the open step. Escape closes them, and the focus goes back to the title of the step
 */
function StepFields({ panelId, community, step, index, steps, error, onClose, onEdit, onPlace, onRemove, onReplace }: StepFieldsProps) {
  const isPage = step.type !== 'link';
  const kind = step.type === 'lesson' ? 'lesson' : step.type;
  const id = (field: StepField) => stepFieldId(step, field);
  const errorOf = (field: StepField) => (error?.field === field ? error.text : undefined);
  const describedBy = (field: StepField, ...ids: string[]) =>
    [...(errorOf(field) === undefined ? [] : [`${id(field)}-error`]), ...ids].join(' ') || undefined;
  const others = steps.filter((other) => other.key !== step.key);
  const places = [
    { value: '0', label: 'First' },
    ...others.map((other, at) => ({ value: String(at + 1), label: `After: ${nameOf(other)}` })),
  ];
  const hasNumber = /\b(step|part|lesson|stage)\s*\d|^\s*\d+\s*[.):-]/i.test(step.ownTitle);
  const titleLength = characterCount(step.ownTitle);
  const openHref =
    step.page !== undefined
      ? route(PAGE_URL, { communitySlug: community.slug, spaceSlug: step.page.space.slug, pageSlug: step.page.slug })
      : isPage
        ? null
        : webAddressIn(step.url);

  const onKeyDown = (event: KeyboardEvent) => {
    if (event.key === 'Escape' && !event.defaultPrevented) {
      onClose();
      document.getElementById(stepTitleId(step))?.focus();
    }
  };

  return (
    <div
      id={panelId}
      role="group"
      aria-label={`Change: ${nameOf(step)}`}
      className="flex flex-col gap-4 px-3 pt-2 pb-4 @xl:pr-4 @xl:pl-14"
      onKeyDown={onKeyDown}
    >
      {!isPage && (
        <div className={block}>
          <InputLabel htmlFor={id('url')}>Address</InputLabel>
          <TextInput
            id={id('url')}
            type="url"
            inputMode="url"
            wrapperClassName="mt-1"
            invalid={errorOf('url') !== undefined}
            value={step.url}
            aria-describedby={describedBy('url')}
            onChange={(event) => onEdit({ url: event.target.value })}
          />
          <InputError id={`${id('url')}-error`} className="mt-1" message={errorOf('url')} />
        </div>
      )}
      <div className={block}>
        <InputLabel htmlFor={id('title')}>Title in this program</InputLabel>
        <TextInput
          id={id('title')}
          dir="auto"
          wrapperClassName="mt-1"
          invalid={errorOf('title') !== undefined}
          value={step.ownTitle}
          placeholder={step.pageTitle ?? ''}
          aria-describedby={describedBy('title', `${id('title')}-help`, `${id('title')}-count`)}
          onChange={(event) => onEdit({ ownTitle: event.target.value })}
        />
        <InputError id={`${id('title')}-error`} className="mt-1" message={errorOf('title')} />
        <p id={`${id('title')}-help`} className={help}>
          Members read this title, also when they cannot open the step.{isPage && !step.gone && ` Empty: the title of the ${kind}.`}
        </p>
        <CharacterCount
          id={`${id('title')}-count`}
          length={titleLength}
          max={MAX_LENGTH_PROGRAM_STEP_TITLE}
          className={titleLength < MAX_LENGTH_PROGRAM_STEP_TITLE * 0.8 ? 'sr-only' : undefined}
        />
        <p role="status" className={cn(help, 'text-primary', !hasNumber && 'mt-0')}>
          {hasNumber && 'Write names, not numbers: the order can change.'}
        </p>
      </div>
      <div className="grid grid-cols-1 gap-4 @md:grid-cols-[10rem_minmax(0,1fr)]">
        <div className={block}>
          <InputLabel htmlFor={id('minutes')}>Minutes</InputLabel>
          <TextInput
            id={id('minutes')}
            inputMode="numeric"
            allowedCharacters={/^\d+$/}
            maxLength={4}
            wrapperClassName="mt-1"
            invalid={errorOf('minutes') !== undefined}
            value={step.minutes}
            aria-describedby={describedBy('minutes', `${id('minutes')}-help`)}
            onChange={(event) => onEdit({ minutes: event.target.value })}
          />
          <InputError id={`${id('minutes')}-error`} className="mt-1" message={errorOf('minutes')} />
          <p id={`${id('minutes')}-help`} className={help}>
            {step.textMinutes === null
              ? 'Its text does not say how long it takes: write it here.'
              : step.textMinutes === undefined
                ? 'To read it and to do it.'
                : `About ${step.textMinutes} min to read. Add the time to do it.`}
          </p>
        </div>
        <div className={block}>
          <InputLabel>Place</InputLabel>
          <div className="mt-1">
            <Select
              aria-label={`Place of: ${nameOf(step)}`}
              options={places}
              value={String(index)}
              onChange={(value) => onPlace(Number(value), 'place')}
            />
          </div>
        </div>
      </div>
      <div className="flex flex-col gap-3">
        <label className="flex min-h-11 cursor-pointer items-center gap-3">
          <Checkbox checked={!step.required} onChange={(event) => onEdit({ required: !event.target.checked })} />
          <span>Optional: members can leave it out</span>
        </label>
        {!step.required && (
          <div className={block}>
            <InputLabel htmlFor={id('onlyIf')}>For whom</InputLabel>
            <TextInput
              id={id('onlyIf')}
              dir="auto"
              wrapperClassName="mt-1"
              invalid={errorOf('onlyIf') !== undefined}
              value={step.onlyIf}
              aria-describedby={describedBy('onlyIf', `${id('onlyIf')}-help`, `${id('onlyIf')}-count`)}
              onChange={(event) => onEdit({ onlyIf: event.target.value })}
            />
            <InputError id={`${id('onlyIf')}-error`} className="mt-1" message={errorOf('onlyIf')} />
            <p id={`${id('onlyIf')}-help`} className={help}>
              For example: Only if you use a tablet
            </p>
            <CharacterCount
              id={`${id('onlyIf')}-count`}
              length={characterCount(step.onlyIf)}
              max={MAX_LENGTH_PROGRAM_STEP_ONLY_IF}
              className={characterCount(step.onlyIf) < MAX_LENGTH_PROGRAM_STEP_ONLY_IF * 0.8 ? 'sr-only' : undefined}
            />
          </div>
        )}
      </div>
      {/* A page that is gone, or closed, since it was chosen */}
      <InputError id={`${id('target')}-error`} message={errorOf('target')} />
      <div className="flex flex-wrap items-center gap-2">
        {openHref !== null && (
          <a
            href={openHref}
            target="_blank"
            rel="noopener noreferrer"
            className="mr-auto inline-flex min-h-11 items-center text-sm text-secondary-text underline underline-offset-2 @xl:min-h-0"
          >
            Open the {kind} in a new tab
          </a>
        )}
        {isPage && (
          <Button
            id={id('target')}
            size="sm"
            variant="secondary"
            className={small}
            aria-describedby={describedBy('target')}
            onClick={onReplace}
          >
            Choose another page
          </Button>
        )}
        <Button size="sm" variant="secondary" className={small} leftIcon={<FaTrash aria-hidden="true" />} onClick={onRemove}>
          Remove
        </Button>
      </div>
    </div>
  );
}
