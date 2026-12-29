import { useEffect, useRef } from 'react';
import type { UseFormReturn } from 'react-hook-form';
import { useFieldArray, useWatch } from 'react-hook-form';
import type { LockScreenForm } from '@knowii/common';
import {
  characterCount,
  MAX_LENGTH_SPACE_URL,
  MAX_LENGTH_WAY_IN_NAME,
  MAX_LENGTH_WAY_IN_TEXT,
  MAX_LOCK_SCREEN_WAYS_IN,
} from '@knowii/common';
import { FaArrowDown, FaArrowUp, FaPlus, FaTrash } from 'react-icons/fa6';
import { Button, CharacterCount, EmptyState, InputError, InputLabel, TextInput, useFocusAfterRender } from '@/Components/ui';

export const WAYS_IN_WORDS = {
  legend: 'Ways in',
  description: 'The ways to get access to this space, in their order. A member without access sees each one as a link.',
  emptyTitle: 'No way in yet',
  emptyText: 'Without one, the lock screen tells members to ask the team.',
  add: 'Add a way in',
  full: `You can add ${MAX_LOCK_SCREEN_WAYS_IN} ways in at most. Remove one to add another.`,
  urlHint:
    'Any address that starts with http:// or https://. If it is an invite link of this community, a member who opens it joins what the link gives.',
} as const;

// 44 px on small screens (Front-end rule 9), the size of the toolkit from md
const ICON_BUTTON_TOUCH = 'size-11 md:size-10';

export interface WaysInFieldsProps {
  form: UseFormReturn<LockScreenForm>;
}

/**
 * The ways in of the lock screen editor (#1421, design 6.4 points 3 and 4, 6.5 point 3): up to five groups of a name, a
 * short text and a link, in their order. Each group has "Move up", "Move down" and "Remove": no drag, so every move
 * works with the keyboard, and the focus follows the moved item (as `data-move` does in `SpaceTreeEditor`). A move
 * button stays in the tab order at the ends of the list (`aria-disabled`). "Add a way in" puts the focus on the new name;
 * at five it stays in the page, `aria-disabled`, with the reason as text.
 */
export function WaysInFields({ form }: WaysInFieldsProps) {
  const { fields, append, remove, move } = useFieldArray({ control: form.control, name: 'ways_in' });
  const values = useWatch({ control: form.control, name: 'ways_in' });
  const errors = form.formState.errors.ways_in;
  const list = useRef<HTMLOListElement>(null);
  const addButton = useRef<HTMLButtonElement>(null);
  // The move button to focus again after a move: React moves its DOM node, and the browser drops the focus
  const movedButton = useRef<string | null>(null);
  const focusAfterRender = useFocusAfterRender();
  const full = fields.length >= MAX_LOCK_SCREEN_WAYS_IN;

  useEffect(() => {
    if (movedButton.current !== null) {
      list.current?.querySelector<HTMLButtonElement>(`[data-move="${movedButton.current}"]`)?.focus();
      movedButton.current = null;
    }
  }, [fields]);

  const moveItem = (index: number, by: -1 | 1, id: string) => {
    const target = index + by;
    if (target < 0 || target >= fields.length) {
      return;
    }
    movedButton.current = `${id}:${by}`;
    move(index, target);
  };

  const removeItem = (index: number) => {
    const next = fields[index + 1] ?? fields[index - 1];
    remove(index);
    // The name of the way in that takes its place, else of the one before, else "Add a way in"
    focusAfterRender(() => (next ? document.getElementById(`way-in-${next.id}-name`) : addButton.current));
  };

  const add = () => {
    if (full) {
      return;
    }
    append({ name: '', text: '', url: '' }, { shouldFocus: true });
  };

  const describedBy = (...ids: (string | false | undefined)[]) => ids.filter(Boolean).join(' ') || undefined;

  return (
    <fieldset aria-describedby="ways-in-description" className="flex flex-col gap-3">
      <legend className="text-sm font-bold text-primary">{WAYS_IN_WORDS.legend}</legend>
      <p id="ways-in-description" className="text-xs text-muted">
        {WAYS_IN_WORDS.description}
      </p>

      {fields.length === 0 ? (
        <EmptyState size="inline" title={WAYS_IN_WORDS.emptyTitle} description={WAYS_IN_WORDS.emptyText} />
      ) : (
        <ol ref={list} className="flex flex-col gap-3">
          {fields.map((field, index) => {
            const number = index + 1;
            const base = `way-in-${field.id}`;
            const itemErrors = errors?.[index];
            const value = values[index] ?? { name: '', text: '', url: '' };
            return (
              <li key={field.id}>
                <fieldset className="flex flex-col gap-3 rounded-lg border border-border bg-well p-3">
                  <legend className="px-1 text-sm font-bold">{`Way in ${number}`}</legend>
                  <div>
                    <InputLabel htmlFor={`${base}-name`}>Name</InputLabel>
                    <TextInput
                      id={`${base}-name`}
                      wrapperClassName="mt-1"
                      required
                      invalid={!!itemErrors?.name}
                      aria-describedby={describedBy(itemErrors?.name && `${base}-name-error`, `${base}-name-count`)}
                      {...form.register(`ways_in.${index}.name`)}
                    />
                    <CharacterCount
                      id={`${base}-name-count`}
                      length={characterCount(value.name)}
                      max={MAX_LENGTH_WAY_IN_NAME}
                      className="mt-1"
                    />
                    <InputError id={`${base}-name-error`} className="mt-1" message={itemErrors?.name?.message} />
                  </div>
                  <div>
                    <InputLabel htmlFor={`${base}-text`}>Short text</InputLabel>
                    <TextInput
                      id={`${base}-text`}
                      wrapperClassName="mt-1"
                      invalid={!!itemErrors?.text}
                      aria-describedby={describedBy(itemErrors?.text && `${base}-text-error`, `${base}-text-count`)}
                      {...form.register(`ways_in.${index}.text`)}
                    />
                    <CharacterCount
                      id={`${base}-text-count`}
                      length={characterCount(value.text)}
                      max={MAX_LENGTH_WAY_IN_TEXT}
                      className="mt-1"
                    />
                    <InputError id={`${base}-text-error`} className="mt-1" message={itemErrors?.text?.message} />
                  </div>
                  <div>
                    <InputLabel htmlFor={`${base}-url`}>Link</InputLabel>
                    <TextInput
                      id={`${base}-url`}
                      type="url"
                      inputMode="url"
                      wrapperClassName="mt-1"
                      placeholder="https://example.com"
                      maxLength={MAX_LENGTH_SPACE_URL}
                      required
                      invalid={!!itemErrors?.url}
                      aria-describedby={describedBy(itemErrors?.url && `${base}-url-error`, `${base}-url-hint`)}
                      {...form.register(`ways_in.${index}.url`)}
                    />
                    <p id={`${base}-url-hint`} className="mt-1 text-xs text-muted">
                      {WAYS_IN_WORDS.urlHint}
                    </p>
                    <InputError id={`${base}-url-error`} className="mt-1" message={itemErrors?.url?.message} />
                  </div>
                  <div className="flex flex-wrap justify-end gap-1">
                    <Button
                      variant="ghost"
                      iconOnly
                      className={ICON_BUTTON_TOUCH}
                      data-move={`${field.id}:-1`}
                      aria-label={`Move way in ${number} up`}
                      // aria-disabled, not disabled: a disabled button loses the focus at the ends of the list (#1564)
                      aria-disabled={index === 0 || undefined}
                      onClick={() => moveItem(index, -1, field.id)}
                    >
                      <FaArrowUp aria-hidden="true" />
                    </Button>
                    <Button
                      variant="ghost"
                      iconOnly
                      className={ICON_BUTTON_TOUCH}
                      data-move={`${field.id}:1`}
                      aria-label={`Move way in ${number} down`}
                      aria-disabled={index === fields.length - 1 || undefined}
                      onClick={() => moveItem(index, 1, field.id)}
                    >
                      <FaArrowDown aria-hidden="true" />
                    </Button>
                    <Button
                      variant="ghost"
                      iconOnly
                      className={ICON_BUTTON_TOUCH}
                      aria-label={`Remove way in ${number}`}
                      onClick={() => removeItem(index)}
                    >
                      <FaTrash aria-hidden="true" />
                    </Button>
                  </div>
                </fieldset>
              </li>
            );
          })}
        </ol>
      )}

      <InputError message={errors?.message ?? errors?.root?.message} />

      <div className="flex flex-col items-start gap-1">
        <Button
          ref={addButton}
          variant="secondary"
          className="h-11 md:h-10"
          leftIcon={<FaPlus aria-hidden="true" />}
          aria-disabled={full || undefined}
          aria-describedby={full ? 'ways-in-full' : undefined}
          onClick={add}
        >
          {WAYS_IN_WORDS.add}
        </Button>
        {full && (
          <p id="ways-in-full" className="text-xs text-muted">
            {WAYS_IN_WORDS.full}
          </p>
        )}
      </div>
    </fieldset>
  );
}
