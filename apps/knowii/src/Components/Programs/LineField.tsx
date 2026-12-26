import type { ReactNode } from 'react';
import { characterCount } from '@knowii/common';
import { CharacterCount, cn, InputError, InputLabel, Textarea } from '@/Components/ui';

// The count shows near the limit only: a person who writes a title does not need a number
const COUNT_FROM = 0.8;

export interface LineFieldProps {
  id: string;
  label: string;
  /**
   * The label stands before the text, in its size, as a member reads it: "At the end: ..."
   */
  inline?: boolean;
  help?: ReactNode;
  value: string;
  max: number;
  autoFocus?: boolean;
  error?: string | undefined;
  /**
   * The size of the text: the one that the members see
   */
  className: string;
  onChange: (value: string) => void;
}

/**
 * A text without line breaks that grows with its words (#1863)
 */
export function LineField({ id, label, inline = false, help, value, max, autoFocus = false, error, className, onChange }: LineFieldProps) {
  const length = characterCount(value);
  return (
    <div data-block className="min-w-0 grow">
      {!inline && <InputLabel htmlFor={id}>{label}</InputLabel>}
      <div className="mt-1 flex flex-col gap-x-3 gap-y-1 @xl:flex-row @xl:items-baseline">
        {inline && (
          <label htmlFor={id} className={cn('shrink-0 font-bold', className)}>
            {label}
          </label>
        )}
        <Textarea
          id={id}
          rows={1}
          autoFocus={autoFocus}
          invalid={error !== undefined}
          // The label above it stays in view when the field gets the focus at the top of the window
          className={cn('field-sizing-content min-h-0 scroll-mt-14 resize-none', className)}
          value={value}
          aria-describedby={`${error === undefined ? '' : `${id}-error `}${id}-help ${id}-count`}
          onKeyDown={(event) => {
            if (event.key === 'Enter') {
              event.preventDefault();
            }
          }}
          onChange={(event) => onChange(event.target.value.replace(/\s*\n\s*/g, ' '))}
        />
      </div>
      <InputError id={`${id}-error`} className="mt-1" message={error} />
      {/* Not in the way once the person wrote something */}
      <p id={`${id}-help`} className={cn('mt-1 text-xs text-muted', value !== '' && 'sr-only')}>
        {help}
      </p>
      <CharacterCount id={`${id}-count`} length={length} max={max} className={length >= max * COUNT_FROM ? 'mt-1' : 'sr-only'} />
    </div>
  );
}
