import type { KeyboardEvent, ReactNode } from 'react';
import { useId } from 'react';
import type { Community, ProgramStep } from '@knowii/common';
import {
  characterCount,
  MAX_LENGTH_PROGRAM_STEP_ONLY_IF,
  MAX_LENGTH_PROGRAM_STEP_TITLE,
  MAX_STAGES_PER_PROGRAM,
  PAGE_URL,
} from '@knowii/common';
import { FaArrowDown, FaArrowUp, FaArrowUpRightFromSquare, FaChevronDown, FaLock, FaTrash, FaTriangleExclamation } from 'react-icons/fa6';
import {
  Badge,
  Button,
  CharacterCount,
  Checkbox,
  cn,
  InputError,
  InputLabel,
  Select,
  TextInput,
  useAccountTimeZone,
} from '@/Components/ui';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { FreePreviewField } from './FreePreviewField';
import type { EditStage, EditStep, StepError, StepField } from './path-editor';
import { aboutTarget, isOnHold, nameOf, numbersOf, stepsIn, titleOf } from './path-editor';
import { webAddressIn } from './web-address';
import { aboutOf, eventState, hostOf, hrefOfTarget } from './program-steps';
import { PROGRAM_WORDS, timeText } from './program-words';
import type { FreePreviews } from './use-free-previews';

export interface StepEditorProps {
  community: Pick<Community, 'slug' | 'name'>;
  free: FreePreviews;
  isDraft: boolean;
  step: EditStep;
  index: number;
  /**
   * The number that the members see. Null for an optional step, and for one that nobody can do now or that lost its target
   */
  number: number | null;
  steps: EditStep[];
  stages: EditStage[];
  open: boolean;
  error: StepError | undefined;
  onOpen: (open: boolean) => void;
  onEdit: (changes: Partial<EditStep>) => void;
  onMove: (by: 'up' | 'down') => void;
  /**
   * To a place in a stage. `from` is the list that the person used: after a new stage, it keeps the focus, because "Place" is
   * beside it
   */
  onPlace: (stage: string, at: number, from: 'stage' | 'place') => void;
  /**
   * A new stage begins with this step
   */
  onSplit: () => void;
  onRemove: () => void;
  onReplace: () => void;
}

export const stepTitleId = (step: Pick<EditStep, 'key'>): string => `step-title-${step.key}`;
export const stepMoveId = (step: Pick<EditStep, 'key'>, by: 'up' | 'down'): string => `step-${by}-${step.key}`;
export const stepStageId = (step: Pick<EditStep, 'key'>): string => `step-stage-${step.key}`;
export const stepFieldId = (step: Pick<EditStep, 'key'>, field: StepField): string => `step-field-${field}-${step.key}`;

const block = 'flex flex-col';
const help = 'mt-1 text-xs text-muted';
// Above the button that covers the row
const above = 'relative z-10';
const small = 'touch-target md:h-9';

/**
 * One step of the path (#1863), as the members see it, with the buttons that move it. The whole row opens its words in place.
 */
export function StepEditor({
  community,
  step,
  index,
  number,
  steps,
  stages,
  open,
  error,
  onOpen,
  onEdit,
  onMove,
  onPlace,
  onSplit,
  onRemove,
  onReplace,
  free,
  isDraft,
}: StepEditorProps) {
  const panelId = useId();
  const title = titleOf(step);
  const isPage = step.type !== 'link';
  // The host of a web address, as the members read it
  const host = isPage ? null : hostOf(webAddressIn(step.url) ?? '');
  const minutes = step.minutes === '' ? null : Number(step.minutes);
  const zone = useAccountTimeZone();
  const about = step.gone
    ? PROGRAM_WORDS.aboutStep(step.type, null)
    : `${step.target ? aboutOf(asShown(step, minutes), { zone }) : PROGRAM_WORDS.aboutStep(step.type, minutes, host)}${minutes === null ? ', no time yet' : ''}`;
  const stageAt = stages.findIndex((stage) => stage.key === step.stage);
  const access = step.gone ? undefined : free.accessOf(step)?.access;

  const move = (by: 'up' | 'down'): ReactNode => (
    <Button
      variant="ghost"
      iconOnly
      id={stepMoveId(step, by)}
      className="size-11 md:@xl:size-9"
      aria-label={`Move ${by}: ${nameOf(step)}`}
      aria-disabled={
        (by === 'up' ? index === 0 && stageAt === 0 : index === steps.length - 1 && stageAt === stages.length - 1) || undefined
      }
      onClick={() => onMove(by)}
    >
      {by === 'up' ? <FaArrowUp aria-hidden="true" /> : <FaArrowDown aria-hidden="true" />}
    </Button>
  );

  return (
    <li data-step={step.key} className={cn('scroll-mt-4', open && 'bg-overlay/3')}>
      <div
        className={cn(
          'relative grid grid-cols-[1.75rem_minmax(0,1fr)_auto] items-start gap-x-3 px-3 pt-3 pb-1 @xl:grid-cols-[1.75rem_minmax(0,1fr)_auto_auto] @xl:items-center @xl:px-4 @xl:py-2',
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
        <div className="col-span-2 min-w-0 pt-0.5 @xl:col-span-1 @xl:pt-0">
          <button
            type="button"
            id={stepTitleId(step)}
            aria-expanded={open}
            aria-controls={open ? panelId : undefined}
            className="max-w-full scroll-mt-14 cursor-pointer rounded text-left font-bold wrap-break-word after:absolute after:inset-0 after:content-['']"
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
          {step.gone && <p className="text-sm">What this step points at was deleted. Members do not see the step.</p>}
          {!step.gone && isOnHold(step) && <p className="text-sm">{holdText(step)}</p>}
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
        <p className="col-start-2 self-center text-sm wrap-anywhere text-muted @xl:col-start-3 @xl:row-start-1 @xl:max-w-56 @xl:text-right">
          {access === 'free' ? (
            <span className="flex flex-wrap items-center gap-x-2 gap-y-0.5 @xl:justify-end">
              <span>
                {about}
                <span className="sr-only">, </span>
              </span>
              <Badge variant="success">{FREE_PREVIEW_WORDS.label}</Badge>
            </span>
          ) : (
            <>
              {about}
              {free.isMixed && access === 'members' && (
                <span className="@xl:block">
                  <span className="@xl:sr-only">, </span>open to every member
                </span>
              )}
            </>
          )}
        </p>
        {/* On a narrow list, below the title: each row is then the same, whatever the length of its title */}
        <div className={cn(above, '-mr-1 flex items-center @xl:col-start-4 @xl:row-start-1')}>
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
              Choose another <span className="sr-only">target for: {nameOf(step)}</span>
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
          steps={steps}
          stages={stages}
          error={error}
          onClose={() => onOpen(false)}
          onEdit={onEdit}
          onPlace={onPlace}
          onSplit={onSplit}
          onRemove={onRemove}
          onReplace={onReplace}
          free={free}
          isDraft={isDraft}
        />
      )}
    </li>
  );
}

/**
 * A step with another target than a page, as its row shows it to the members
 */
const asShown = (step: EditStep, minutes: number | null): ProgramStep => ({
  cuid: step.key,
  type: step.type,
  title: titleOf(step),
  minutes,
  required: step.required,
  only_if: null,
  can_open: step.canOpen,
  done: false,
  is_new: false,
  ...(step.target ? { target: step.target } : {}),
  ...aboutTarget(step),
});

/**
 * Why nobody can do the step now, and what the members see of it
 */
const holdText = (step: EditStep): string =>
  step.event?.state === 'draft'
    ? 'The event is a draft. Members do not see the step.'
    : step.lessons === 0
      ? 'The course has no lesson yet. Members do not wait for it.'
      : eventState(step) === 'cancelled'
        ? 'Members do not wait for it.'
        : 'Members do not wait for it, until it has a replay.';

/**
 * Where the time of a new step comes from
 */
function timeHelp({ type, textMinutes }: EditStep): string {
  if (textMinutes === undefined) {
    return 'To read it and to do it.';
  }
  if (type === 'space') {
    return 'How long the task in this space takes: write it here.';
  }
  if (textMinutes === null) {
    return type === 'course'
      ? 'Not every lesson says how long it takes: write the time here.'
      : 'Nothing says how long it takes: write it here.';
  }
  if (type === 'event') {
    return `The event takes ${timeText(textMinutes)}.`;
  }
  return `About ${timeText(textMinutes)} to read. Add the time to do it.`;
}

type StepFieldsProps = Omit<StepEditorProps, 'open' | 'number' | 'onOpen' | 'onMove' | 'index'> & { panelId: string; onClose: () => void };

/**
 * The words of the open step. Escape closes them, and the focus goes back to the title of the step
 */
function StepFields({
  panelId,
  community,
  step,
  steps,
  stages,
  error,
  onClose,
  onEdit,
  onPlace,
  onSplit,
  onRemove,
  onReplace,
  free,
  isDraft,
}: StepFieldsProps) {
  const isPage = step.type !== 'link';
  const id = (field: StepField) => stepFieldId(step, field);
  const errorOf = (field: StepField) => (error?.field === field ? error.text : undefined);
  const describedBy = (field: StepField, ...ids: string[]) =>
    [...(errorOf(field) === undefined ? [] : [`${id(field)}-error`]), ...ids].join(' ') || undefined;
  // With the number that the members see, a step is easy to find in a long list
  const numbers = numbersOf(steps);
  const inStage = stepsIn(steps, step.stage);
  const place = inStage.findIndex((other) => other.key === step.key);
  const others = steps.flatMap((other, at) =>
    other.key === step.key || other.stage !== step.stage ? [] : [{ name: nameOf(other), number: numbers[at] ?? null }],
  );
  const places = [
    { value: '0', label: 'First' },
    ...others.map(({ name, number }, at) => ({ value: String(at + 1), label: `After: ${number === null ? '' : `${number}. `}${name}` })),
  ];
  const hasNumber = /\b(step|part|lesson|stage)\s*\d|^\s*\d+\s*[.):-]/i.test(step.ownTitle);
  const titleLength = characterCount(step.ownTitle);
  const openHref =
    step.target !== undefined
      ? (hrefOfTarget(community, step.target) ?? null)
      : step.page !== undefined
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
          Members read this title, also when they cannot open the step.{isPage && !step.gone && ` Empty: the title of the ${step.type}.`}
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
      <div
        className={cn(
          // A long title in "Place" must not make the fields wider than the row
          'grid grid-cols-[minmax(0,1fr)] items-start gap-4',
          stages.length > 1 ? '@xl:grid-cols-[9rem_minmax(0,2fr)_minmax(0,3fr)]' : '@xl:grid-cols-[10rem_minmax(0,1fr)]',
        )}
      >
        <div className={block}>
          <InputLabel htmlFor={id('minutes')}>Minutes</InputLabel>
          <TextInput
            id={id('minutes')}
            inputMode="numeric"
            allowedCharacters={/^\d+$/}
            maxLength={4}
            wrapperClassName="mt-1"
            // The label above it stays in view when the check of the program gives it the focus
            className="scroll-mt-14"
            invalid={errorOf('minutes') !== undefined}
            value={step.minutes}
            aria-describedby={describedBy('minutes', `${id('minutes')}-help`)}
            onChange={(event) => onEdit({ minutes: event.target.value })}
          />
          <InputError id={`${id('minutes')}-error`} className="mt-1" message={errorOf('minutes')} />
          <p id={`${id('minutes')}-help`} className={help}>
            {timeHelp(step)}
          </p>
        </div>
        {stages.length > 1 && (
          <div className={block}>
            <InputLabel>Stage</InputLabel>
            <div className="mt-1">
              <Select
                id={stepStageId(step)}
                aria-label={`Stage of: ${nameOf(step)}`}
                options={stages.map((stage, at) => ({ value: stage.key, label: `${at + 1}. ${stage.title.trim() || 'No title yet'}` }))}
                value={step.stage}
                // At the end of the other stage: "Place" is beside, for another place in it
                onChange={(stage) => stage !== step.stage && onPlace(stage, stepsIn(steps, stage).length, 'stage')}
              />
            </div>
          </div>
        )}
        <div className={block}>
          <InputLabel>Place</InputLabel>
          <div className="mt-1">
            <Select
              aria-label={`Place of: ${nameOf(step)}`}
              options={places}
              value={String(place)}
              onChange={(value) => onPlace(step.stage, Number(value), 'place')}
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
      <FreePreviewField id={id('free')} community={community} step={step} free={free} isDraft={isDraft} />
      {/* A target that is gone, or closed, since it was chosen */}
      <InputError id={`${id('target')}-error`} message={errorOf('target')} />
      <div className="flex flex-wrap items-center gap-2">
        {openHref !== null && (
          <a
            href={openHref}
            target="_blank"
            rel="noopener noreferrer"
            className="touch-target mr-auto text-sm text-secondary-text underline underline-offset-2"
          >
            Open the {step.type} in a new tab
          </a>
        )}
        {place > 0 && stages.length < MAX_STAGES_PER_PROGRAM && (
          <Button size="sm" variant="secondary" className={small} onClick={onSplit}>
            Start a new stage here
          </Button>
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
            Choose another target
          </Button>
        )}
        <Button size="sm" variant="secondary" className={small} leftIcon={<FaTrash aria-hidden="true" />} onClick={onRemove}>
          Remove
        </Button>
      </div>
    </div>
  );
}
