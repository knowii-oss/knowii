import type { ComponentProps, KeyboardEvent, ReactNode } from 'react';
import { useRef } from 'react';
import { Listbox, ListboxButton, ListboxOption, ListboxOptions, Portal } from '@headlessui/react';
import { FaCheck, FaChevronDown } from 'react-icons/fa';
import { activeEntryClasses } from './active-entry';
import { cn } from './cn';
import type { FormControlSize } from './form-field';
import { formControlClasses, formControlSizeClasses } from './form-field';
import { useLandmarkPortalTarget } from './landmark-portal';

export interface SelectOption<V extends string> {
  value: V;
  label: string;
  /**
   * Decorative icon shown before the label
   */
  icon?: ReactNode;
}

export interface SelectProps<V extends string> {
  /**
   * Id of the button. A <label htmlFor={id}> names it.
   */
  id?: string;
  options: readonly SelectOption<V>[];
  /**
   * Selected value. A value that matches no option shows the placeholder.
   */
  value: V | null;
  onChange: (value: V) => void;
  placeholder?: string;
  disabled?: boolean;
  invalid?: boolean;
  size?: FormControlSize;
  className?: string;
  /**
   * The name without a label on the page. The button adds the chosen option to it, because this name takes the place of the words that it
   * shows: "Role of Ada: Admin"
   */
  'aria-label'?: string;
  /**
   * Ids of the texts that describe the select: its hint, its error
   */
  'aria-describedby'?: string | undefined;
}

/**
 * The button of the select. Headless UI gives its button its own aria-describedby (empty without its Description
 * component), over the one of the props: this button takes the ids under another name (#1651).
 *
 * Headless UI sends the form with Enter on the closed button. Here Enter opens the list, as Space does: the button gets
 * a Space key instead. A key that stays down opens nothing again, and chooses nothing in the list that it opened.
 */
function SelectButton({ describedBy, onKeyDown, ...props }: ComponentProps<'button'> & { describedBy?: string | undefined }) {
  const openWithEnter = (event: KeyboardEvent<HTMLButtonElement>) => {
    if (event.key !== 'Enter') {
      onKeyDown?.(event);
      return;
    }
    event.preventDefault();
    if (!event.repeat) {
      event.currentTarget.dispatchEvent(new window.KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true }));
    }
  };
  return <button {...props} onKeyDown={openWithEnter} aria-describedby={describedBy} />;
}

/**
 * Single-choice select built on the Headless UI Listbox (keyboard: arrows, Home/End, type-ahead, Enter, Escape). Enter on the
 * closed select opens the list and never sends the form
 */
export function Select<V extends string>({
  id,
  options,
  value,
  onChange,
  placeholder = 'Select an option',
  disabled = false,
  invalid = false,
  size = 'md',
  className,
  'aria-label': ariaLabel,
  'aria-describedby': ariaDescribedBy,
}: SelectProps<V>) {
  const selected = options.find((option) => option.value === value);
  const buttonRef = useRef<HTMLButtonElement>(null);
  const listTarget = useLandmarkPortalTarget(buttonRef);

  return (
    <Listbox
      value={selected ? selected.value : null}
      onChange={(newValue: V | null) => newValue !== null && onChange(newValue)}
      disabled={disabled}
    >
      <ListboxButton
        as={SelectButton}
        ref={buttonRef}
        id={id}
        aria-label={ariaLabel && selected ? `${ariaLabel}: ${selected.label}` : ariaLabel}
        describedBy={ariaDescribedBy}
        aria-invalid={invalid || undefined}
        className={cn(
          formControlClasses,
          formControlSizeClasses[size],
          'flex cursor-pointer items-center justify-between gap-2 text-left data-open:border-primary',
          className,
        )}
      >
        <span className={cn('flex min-w-0 items-center gap-2 truncate', !selected && 'text-muted')}>
          {selected?.icon && <span aria-hidden="true">{selected.icon}</span>}
          {/* The label can be a text of a member: the name of a space group, of a person */}
          <span dir="auto" className="min-w-0 truncate">
            {selected ? selected.label : placeholder}
          </span>
        </span>
        <FaChevronDown aria-hidden="true" className="size-3 shrink-0 text-muted" />
      </ListboxButton>
      {/* The open list renders in the landmark of the button, not on the body (#1651). Portal.Group is the only export
          of the PortalGroup of Headless UI */}
      <Portal.Group target={listTarget}>
        <ListboxOptions
          anchor={{ to: 'bottom start', gap: 4 }}
          // Enter opened the list and is still down: the option waits for a new press
          onKeyDownCapture={(event: KeyboardEvent) => {
            if (event.key === 'Enter' && event.repeat) {
              event.preventDefault();
              event.stopPropagation();
            }
          }}
          transition
          className={cn(
            'z-50 w-(--button-width) min-w-48 rounded-lg border border-border bg-surface-elevated p-1 shadow-xl focus:outline-none',
            'transition duration-100 ease-out data-closed:opacity-0 motion-reduce:transition-none',
          )}
        >
          {options.map((option) => (
            <ListboxOption
              key={option.value}
              value={option.value}
              className={cn(
                'group flex cursor-pointer items-center gap-2 rounded-md px-3 py-2 text-sm text-primary select-none data-selected:font-bold',
                activeEntryClasses,
              )}
            >
              {option.icon && <span aria-hidden="true">{option.icon}</span>}
              <span dir="auto" className="grow">
                {option.label}
              </span>
              <FaCheck aria-hidden="true" className="invisible size-3 text-secondary-text group-data-selected:visible" />
            </ListboxOption>
          ))}
        </ListboxOptions>
      </Portal.Group>
    </Listbox>
  );
}
