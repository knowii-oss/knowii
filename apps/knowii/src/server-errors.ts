import type { FieldErrors, FieldValues } from 'react-hook-form';

/**
 * The type of an error that the server gave to a field: `form.setError(field, { type: SERVER_ERROR, message })`
 */
export const SERVER_ERROR = 'server';

/**
 * The form has errors, and each one comes from the server. react-hook-form then says that the form is not valid until the
 * next change, but only the server knows if the next save works: the button of the form stays usable.
 */
export function hasOnlyServerErrors<T extends FieldValues>(errors: FieldErrors<T>): boolean {
  const all = Object.values(errors);
  return all.length > 0 && all.every((error) => error?.type === SERVER_ERROR);
}
