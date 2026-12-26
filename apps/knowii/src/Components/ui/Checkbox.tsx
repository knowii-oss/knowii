import type { InputHTMLAttributes, Ref } from 'react';
import { useLayoutEffect, useMemo, useRef } from 'react';
import { FaCheck, FaMinus } from 'react-icons/fa';
import { cn } from './cn';
import { mergeRefs } from './merge-refs';

export interface CheckboxProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'type'> {
  ref?: Ref<HTMLInputElement>;
  /**
   * The checkbox stands for several choices, and only some of them are made: a dash in place of the check
   */
  partial?: boolean | undefined;
}

/**
 * Native checkbox with the Knowii look. Wrap it in a <label> (or give it an id and a <label htmlFor>).
 * 24 px: the minimum target size of WCAG 2.5.8 (#1264).
 *
 * `partial` (#1863) is for the checkbox above a group of checkboxes. A screen reader says "partially checked" or "mixed".
 */
export function Checkbox({ className, ref, partial = false, onChange, ...props }: CheckboxProps) {
  const box = useRef<HTMLInputElement | null>(null);
  const mergedRef = useMemo(() => mergeRefs(box, ref), [ref]);
  // No attribute of HTML holds this state, and a click of the person clears it: so it is set again after each click and render
  useLayoutEffect(() => {
    if (box.current) {
      box.current.indeterminate = partial;
    }
  });
  return (
    <span className={cn('relative inline-flex size-6 shrink-0', className)}>
      <input
        ref={mergedRef}
        type="checkbox"
        className={cn(
          'peer size-6 cursor-pointer appearance-none rounded-md border border-border-strong bg-well transition-colors',
          'checked:border-secondary checked:bg-secondary indeterminate:border-secondary indeterminate:bg-secondary hover:border-overlay/60',
          'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
          'disabled:cursor-not-allowed disabled:opacity-60',
        )}
        {...props}
        onChange={(event) => {
          onChange?.(event);
          event.target.indeterminate = partial;
        }}
      />
      {/* In forced colors the box loses its fill, and the check takes the color of the text (styles.css) */}
      <FaCheck
        aria-hidden="true"
        className="pointer-events-none absolute inset-0 m-auto hidden size-3.5 text-white peer-checked:block peer-indeterminate:hidden forced-colors:peer-disabled:opacity-60"
      />
      <FaMinus
        aria-hidden="true"
        className="pointer-events-none absolute inset-0 m-auto hidden size-3.5 text-white peer-indeterminate:block forced-colors:peer-disabled:opacity-60"
      />
    </span>
  );
}
