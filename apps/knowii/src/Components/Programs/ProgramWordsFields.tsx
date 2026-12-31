import type { ReactNode } from 'react';
import { useRef, useState } from 'react';
import type { ProgramWords } from '@knowii/common';
import {
  characterCount,
  MAX_LENGTH_PROGRAM_DESCRIPTION,
  MAX_LENGTH_PROGRAM_OUTCOME,
  MAX_LENGTH_PROGRAM_START_HERE_FOR,
  MAX_LENGTH_PROGRAM_TITLE,
} from '@knowii/common';
import { FaFaceSmile, FaPlus } from 'react-icons/fa6';
import { EmojiPicker } from '@/Components/Emoji/EmojiPicker';
import { Button, CharacterCount, cn, InputError, InputLabel, Textarea } from '@/Components/ui';
import { LineField } from './LineField';
import { PROGRAM_WORDS } from './program-words';

export type OptionalWord = 'description' | 'start_here_for';

export const isOptionalWord = (word: string): word is OptionalWord => word === 'description' || word === 'start_here_for';

export interface ProgramWordsFieldsProps {
  /**
   * The start of the ids of the fields: `<id>-title`
   */
  id: string;
  words: ProgramWords;
  errors: Partial<Record<keyof ProgramWords, string | undefined>>;
  /**
   * The person starts here: the focus is in the title
   */
  isNew: boolean;
  /**
   * The optional fields that the person asked for. One with words always shows
   */
  added: readonly OptionalWord[];
  /**
   * False for an archived program (#1868): nobody new starts there
   */
  canStartHere: boolean;
  onAdd: (word: OptionalWord) => void;
  onChange: (word: keyof ProgramWords, value: string) => void;
}

/**
 * What the program promises (#1863), in the place and the size that the members see
 */
export function ProgramWordsFields({ id, words, errors, isNew, added, canStartHere, onAdd, onChange }: ProgramWordsFieldsProps) {
  const length = characterCount(words.description);
  const shows = (word: OptionalWord) => words[word] !== '' || added.includes(word);
  return (
    <section aria-label="What the program promises" className="flex flex-col gap-5">
      <div>
        <div className="flex items-start gap-3 large-text:flex-col large-text:items-stretch @xl:gap-4">
          <EmojiField
            id={`${id}-emoji`}
            value={words.emoji}
            describedBy={errors.emoji ? `${id}-emoji-error` : undefined}
            onChange={(emoji) => onChange('emoji', emoji)}
          />
          <LineField
            id={`${id}-title`}
            label="Title"
            help="For example: Notes that work"
            value={words.title}
            max={MAX_LENGTH_PROGRAM_TITLE}
            autoFocus={isNew}
            error={errors.title}
            className="text-2xl leading-tight font-extrabold tracking-tight @xl:text-3xl @xl:leading-tight"
            onChange={(title) => onChange('title', title)}
          />
        </div>
        <InputError id={`${id}-emoji-error`} className="mt-1" message={errors.emoji} />
      </div>
      <LineField
        id={`${id}-outcome`}
        label={PROGRAM_WORDS.outcomeLabel}
        inline
        help="What the person has when all is done. For example: a small set of notes that you use each day"
        value={words.outcome}
        max={MAX_LENGTH_PROGRAM_OUTCOME}
        error={errors.outcome}
        className="text-xl leading-snug"
        onChange={(outcome) => onChange('outcome', outcome)}
      />
      {shows('description') && (
        <div>
          <InputLabel htmlFor={`${id}-description`}>Description (optional)</InputLabel>
          <Textarea
            id={`${id}-description`}
            wrapperClassName="mt-1"
            rows={3}
            className="field-sizing-content"
            invalid={errors.description !== undefined}
            value={words.description}
            aria-describedby={`${errors.description === undefined ? '' : `${id}-description-error `}${id}-description-help ${id}-description-count`}
            onChange={(event) => onChange('description', event.target.value)}
          />
          <InputError id={`${id}-description-error`} className="mt-1" message={errors.description} />
          <p id={`${id}-description-help`} className="mt-1 text-xs text-muted">
            For whom it is, and what they need before they start.
          </p>
          <CharacterCount
            id={`${id}-description-count`}
            length={length}
            max={MAX_LENGTH_PROGRAM_DESCRIPTION}
            className={length < MAX_LENGTH_PROGRAM_DESCRIPTION * 0.8 ? 'sr-only' : undefined}
          />
        </div>
      )}
      {shows('start_here_for') && (
        <LineField
          id={`${id}-start_here_for`}
          label={PROGRAM_WORDS.startHereFor}
          help={PROGRAM_WORDS.startHereHelp}
          value={words.start_here_for}
          max={MAX_LENGTH_PROGRAM_START_HERE_FOR}
          error={errors.start_here_for}
          className="text-base"
          onChange={(text) => onChange('start_here_for', text)}
        />
      )}
      {!(shows('description') && shows('start_here_for')) && (
        <div className="-ml-3 flex flex-wrap gap-x-2">
          {!shows('description') && <AddButton onClick={() => onAdd('description')}>Add a description</AddButton>}
          {canStartHere && !shows('start_here_for') && (
            <AddButton onClick={() => onAdd('start_here_for')}>{PROGRAM_WORDS.markStartHere}</AddButton>
          )}
        </div>
      )}
    </section>
  );
}

function AddButton({ children, onClick }: { children: ReactNode; onClick: () => void }) {
  return (
    <Button variant="ghost" className="touch-target px-3" leftIcon={<FaPlus aria-hidden="true" className="size-3.5" />} onClick={onClick}>
      {children}
    </Button>
  );
}

function EmojiField({
  id,
  value,
  describedBy,
  onChange,
}: {
  id: string;
  value: string;
  describedBy: string | undefined;
  onChange: (emoji: string) => void;
}): ReactNode {
  const [open, setOpen] = useState(false);
  const button = useRef<HTMLButtonElement>(null);
  const words = value === '' ? 'Choose an emoji' : 'Change the emoji';
  return (
    <div className="relative pt-6">
      <button
        ref={button}
        id={id}
        type="button"
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-label={value === '' ? words : `${words}: ${value}`}
        aria-describedby={describedBy}
        title={words}
        className={cn(
          'flex size-13 cursor-pointer items-center justify-center rounded-lg border border-border-strong bg-well text-4xl leading-none hover:border-overlay/60 @xl:size-14',
          value === '' && 'text-2xl text-muted',
        )}
        onClick={() => setOpen(!open)}
      >
        {value === '' ? <FaFaceSmile aria-hidden="true" /> : value}
      </button>
      {open && (
        <EmojiPicker
          label="Choose an emoji for the program"
          opener={button}
          reacted={new Set(value === '' ? [] : [value])}
          removeNote="remove it"
          onPick={(emoji) => {
            onChange(emoji === value ? '' : emoji);
            setOpen(false);
            button.current?.focus();
          }}
          onClose={(reason) => {
            setOpen(false);
            if (reason !== 'focus') {
              button.current?.focus();
            }
          }}
        />
      )}
    </div>
  );
}
