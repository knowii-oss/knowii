import type { Control, FieldValues } from 'react-hook-form';
import { useWatch } from 'react-hook-form';
import type { ZodType } from 'zod';

/**
 * Whether the person can send the form: the check of the browser accepts its values of now. The button of a form that shows the
 * refusal of the server at a field asks this, and never `formState.isValid`: that one says no after each refusal, but only the
 * server knows if the next try works. The refusal itself stays at its field until the next try or the next change of the field.
 */
export function useCanSend<T extends FieldValues>(control: Control<T>, schema: ZodType): boolean {
  const values = useWatch({ control });
  return schema.safeParse(values).success;
}
