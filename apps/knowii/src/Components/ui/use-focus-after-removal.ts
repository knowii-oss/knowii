import { useId, useRef } from 'react';
import { focusInView } from './use-focus-after-render';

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
 * and give `onAfterClose` to the dialog. A dialog that closes without a removal changes nothing.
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
  const idOf = (key: string) => `${prefix}-${key}`;

  return {
    rowProps: (key: string) => ({ id: idOf(key), tabIndex: -1 }),
    removed: (key: string | undefined) => {
      target.current = { key };
    },
    onAfterClose: () => {
      const wanted = target.current;
      target.current = null;
      if (wanted === null) {
        return;
      }
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      window.setTimeout(() => {
        const row = wanted.key === undefined ? null : document.getElementById(idOf(wanted.key));
        const element = row ?? fallback();
        if (element) {
          focusInView(element);
        }
      }, 0);
    },
  };
}
