import { useEffect, useId, useRef } from 'react';
import { focusInView } from './use-focus-after-render';
import { RETURN_DELAY_MS } from './use-return-focus';

/**
 * The visible focus of a row that gets the focus from `useFocusAfterRemoval`
 */
export const focusTargetClasses = 'focus-visible:outline-2 focus-visible:outline-primary';

/**
 * The key of the row that takes the place of a removed one: the next row, or the one before
 */
export function neighbourOf(keys: readonly string[], removed: string): string | undefined {
  const index = keys.indexOf(removed);
  return index === -1 ? undefined : (keys[index + 1] ?? keys[index - 1]);
}

/**
 * Gives the focus to a sensible place when a question removed the row whose button opened it (#1577): the row that takes
 * its place, or the element of `fallback` (the title of the list) when no row is left. Call `removed()` after the success,
 * and give `onAfterClose` to the dialog. After "Cancel" the dialog gives the focus back to its
 * button; when another person removed that row meanwhile, the element of `fallback` gets it.
 *
 * ```tsx
 * const focus = useFocusAfterRemoval(() => document.getElementById('tags-title'));
 * focus.removed(neighbourOf(tags.map((tag) => tag.cuid), deleted.cuid));
 * <li {...focus.rowProps(tag.cuid)} className={focusTargetClasses}>
 * <ConfirmDialog onAfterClose={focus.onAfterClose} />
 * ```
 */
export function useFocusAfterRemoval(fallback: () => HTMLElement | null) {
  const prefix = useId();
  // The key of the row that gets the focus; null: nothing was removed
  const target = useRef<{ key: string | undefined } | null>(null);
  const timer = useRef<number | undefined>(undefined);
  useEffect(() => () => window.clearTimeout(timer.current), []);
  const idOf = (key: string) => `${prefix}-${key}`;

  return {
    rowProps: (key: string) => ({ id: idOf(key), tabIndex: -1 }),
    removed: (key: string | undefined) => {
      target.current = { key };
    },
    onAfterClose: () => {
      const wanted = target.current;
      target.current = null;
      window.clearTimeout(timer.current);
      if (wanted === null) {
        // After `useReturnFocus`: the focus is still on the body only when the button is gone
        timer.current = window.setTimeout(() => {
          const element = document.activeElement === document.body ? fallback() : null;
          if (element) {
            focusInView(element);
          }
        }, RETURN_DELAY_MS);
        return;
      }
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      timer.current = window.setTimeout(() => {
        const row = wanted.key === undefined ? null : document.getElementById(idOf(wanted.key));
        const element = row ?? fallback();
        if (element) {
          focusInView(element);
        }
      }, 0);
    },
  };
}
