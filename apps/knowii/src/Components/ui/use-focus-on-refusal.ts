import type { RefObject } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';

// `data-invalid` marks what has no `aria-invalid`: a button that chooses a file, a group of radios or of check boxes
const WITH_ERROR = '[aria-invalid="true"], [data-invalid]';

const enabled = (selector: string) => `${selector}:not(:disabled, [tabindex="-1"])`;
const FIELD = ['input', 'select', 'textarea', 'button'].map(enabled).join(', ');

/**
 * The control that a mark stands for: itself, or for a group its field with the error, its choice, or its first control
 */
function controlOf(marked: HTMLElement): HTMLElement | null {
  if (marked.matches(FIELD)) {
    return marked;
  }
  return (
    marked.querySelector<HTMLElement>(enabled('[aria-invalid="true"]')) ??
    marked.querySelector<HTMLElement>(enabled('input[type="radio"]:checked')) ??
    marked.querySelector<HTMLElement>(FIELD)
  );
}

/**
 * Gives the focus to the first field with an error, in the order of the page, and scrolls it to the middle of the screen:
 * the fixed bars and the buttons of a dialog never cover it. A closed `Collapsible` that holds the field opens. A field that
 * is still hidden is passed. Nothing happens when no field has an error.
 */
export function focusFirstError(fields: HTMLElement | null): void {
  for (const marked of fields?.querySelectorAll<HTMLElement>(WITH_ERROR) ?? []) {
    const control = controlOf(marked);
    if (control) {
      for (let section = control.closest('details'); section; section = section.parentElement?.closest('details') ?? null) {
        section.open = true;
      }
      // Hidden for another reason (the other tab of an editor): it cannot have the focus, and the next field gets it
      if (typeof control.checkVisibility === 'function' && !control.checkVisibility()) {
        continue;
      }
      control.focus({ preventScroll: true });
      control.scrollIntoView({ block: 'center' });
      return;
    }
  }
}

/**
 * After a refused save, the person is at the first field with an error (WCAG 3.3.1), also when the button is far from it.
 * Call `refused()` in the same turn as the errors, before or after them: a form library gives them just after it calls the
 * handler. The focus moves once they are on the screen. An error that comes while the person types moves nothing.
 *
 * `fields` is the ref of the form, or of the element that holds its fields. `busy`: the fields are disabled during the
 * save, so the focus waits for its end. Not for a short dialog whose fields are all next to its buttons.
 */
export function useFocusOnRefusal<T extends HTMLElement>({ busy = false }: { busy?: boolean } = {}): {
  fields: RefObject<T | null>;
  refused: () => void;
} {
  const fields = useRef<T>(null);
  const [refusals, setRefusals] = useState(0);
  const handled = useRef(0);

  useEffect(() => {
    if (!busy && handled.current !== refusals) {
      handled.current = refusals;
      focusFirstError(fields.current);
    }
  }, [busy, refusals]);

  // In the next task: the errors of this turn are all given by then, and React renders them before the count, or with it
  const refused = useCallback(() => {
    setTimeout(() => setRefusals((count) => count + 1));
  }, []);

  return { fields, refused };
}
