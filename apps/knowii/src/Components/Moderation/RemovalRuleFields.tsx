import { useId, useMemo } from 'react';
import type { ModerationGround } from '@knowii/common';
import { MODERATION_GROUND_LABELS, MODERATION_GROUNDS, MODERATION_NOTE_MAX_LENGTH, moderationGroundNeedsNote } from '@knowii/common';
import { CharacterCount, InputError, InputLabel, Select, Textarea } from '@/Components/ui';
import { MODERATION_WORDS, noteLabel, ruleText } from './moderation-words';
import { useModerationRule } from './ModerationRules';

export interface RemovalRuleFieldsProps {
  /**
   * The name of the person who reads the note
   */
  name: string;
  ground: ModerationGround | null;
  onGroundChange: (ground: ModerationGround) => void;
  note: string;
  onNoteChange: (note: string) => void;
  /**
   * The note is required with every rule (the removal of a member), not only with the two rules that need one
   */
  noteAlwaysRequired?: boolean;
  noteHint?: string;
  errors: { ground?: string | undefined; note?: string | undefined };
}

/**
 * The rule that a removal applies and the note to the person who wrote the content (#1394, reports design decision 19): the
 * same two fields for a decision in the queue, a direct delete and the removal of a member. The label of the note says
 * that the person sees it, and whether it is required. Under the chosen rule, the sentence that the person reads about it
 * (#1480).
 *
 * Accessibility: each field has its label; the sentence of the rule and its error belong to the rule, and the hint, the
 * count and the error belong to the note, through `aria-describedby`; an error is `role="alert"`.
 */
export function RemovalRuleFields({
  name,
  ground,
  onGroundChange,
  note,
  onNoteChange,
  noteAlwaysRequired = false,
  noteHint = MODERATION_WORDS.noteHint,
  errors,
}: RemovalRuleFieldsProps) {
  const id = useId();
  const groundOptions = useMemo(() => MODERATION_GROUNDS.map((value) => ({ value, label: MODERATION_GROUND_LABELS[value] })), []);
  const rule = useModerationRule(ground);
  const noteRequired = noteAlwaysRequired || (ground !== null && moderationGroundNeedsNote(ground));

  return (
    <>
      <div className="flex flex-col gap-1">
        <InputLabel id={`${id}-ground-label`} htmlFor={`${id}-ground`} value={`${MODERATION_WORDS.whichRule} (required)`} />
        <Select<ModerationGround>
          id={`${id}-ground`}
          options={groundOptions}
          value={ground}
          onChange={onGroundChange}
          placeholder={MODERATION_WORDS.chooseRule}
          invalid={!!errors.ground}
          aria-describedby={
            [rule !== null ? `${id}-ground-text` : null, errors.ground ? `${id}-ground-error` : null].filter(Boolean).join(' ') || undefined
          }
        />
        {rule !== null && (
          <p id={`${id}-ground-text`} className="text-sm wrap-anywhere text-muted">
            {ruleText(name, rule)}
          </p>
        )}
        <InputError id={`${id}-ground-error`} message={errors.ground} />
      </div>

      <div className="flex flex-col gap-1">
        <InputLabel htmlFor={`${id}-note`} value={noteLabel(name, noteRequired)} />
        <p id={`${id}-note-hint`} className="text-sm text-muted">
          {noteHint}
        </p>
        <Textarea
          id={`${id}-note`}
          rows={4}
          value={note}
          onChange={(event) => onNoteChange(event.target.value)}
          invalid={!!errors.note}
          aria-describedby={[`${id}-note-hint`, `${id}-note-count`, errors.note ? `${id}-note-error` : null].filter(Boolean).join(' ')}
        />
        <CharacterCount id={`${id}-note-count`} length={note.length} max={MODERATION_NOTE_MAX_LENGTH} />
        <InputError id={`${id}-note-error`} message={errors.note} />
      </div>
    </>
  );
}
