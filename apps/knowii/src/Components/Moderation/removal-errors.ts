import { useEffect, useRef } from 'react';
import { focusFirstError } from '@/Components/ui';

/**
 * The errors of the rule and the note of a removal (#1394), next to their fields
 */
export type RemovalErrors = Partial<Record<'ground' | 'note', string>>;

/**
 * The errors of an answer of the server for these two fields, or null when it has none: the screen then shows its message
 */
export function removalErrorsOf(errors: Record<string, string[]>): RemovalErrors | null {
  const found: RemovalErrors = {};
  for (const field of ['ground', 'note'] as const) {
    const message = errors[field]?.[0];
    if (message) {
      found[field] = message;
    }
  }
  return Object.keys(found).length > 0 ? found : null;
}

/**
 * Gives the focus to the first field with an error, each time that errors appear (`focusFirstError`). The fields are in the
 * element of the returned ref.
 */
export function useFocusOnError<T extends HTMLElement>(errors: object) {
  const fields = useRef<T>(null);

  useEffect(() => {
    if (Object.values(errors).some(Boolean)) {
      focusFirstError(fields.current);
    }
  }, [errors]);

  return fields;
}
