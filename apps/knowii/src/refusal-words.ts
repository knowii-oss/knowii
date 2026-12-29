import type { ApiResult } from '@knowii/common';

type Refusal = Pick<Extract<ApiResult<never>, { ok: false }>, 'message' | 'errors'>;

/**
 * A person reads a refusal ONCE (#1595): under its field, or beside the form when no field shows it. A field error is an alert already
 * (`InputError`), so a short message with the same words would say it a second time.
 *
 * @param showAtField Shows the text at its field. Gives false when the form has no such field
 * @returns The words to show beside the form. Null: the fields say everything
 */
export function wordsBesideFields({ message, errors }: Refusal, showAtField: (field: string, text: string) => boolean): string | null {
  let isAtField = false;
  let beside: string | null = null;
  for (const [field, [text]] of Object.entries(errors)) {
    if (!text) {
      continue;
    }
    if (showAtField(field, text)) {
      isAtField = true;
    } else {
      beside ??= text;
    }
  }
  return beside ?? (isAtField ? null : message);
}

/**
 * The same for a form with a list of fields: `setError` of the form library gets the text of each
 */
export function refusalBesideFields<Field extends string>(
  refusal: Refusal,
  fields: readonly Field[],
  setError: (field: Field, error: { message: string }) => void,
): string | null {
  return wordsBesideFields(refusal, (name, message) => {
    const field = fields.find((item) => item === name);
    if (field === undefined) {
      return false;
    }
    setError(field, { message });
    return true;
  });
}
