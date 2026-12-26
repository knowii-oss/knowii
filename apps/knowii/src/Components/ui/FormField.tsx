import type { ReactNode } from 'react';
import { useId } from 'react';
import { InputError } from './InputError';
import { InputLabel } from './InputLabel';

/**
 * What the control of a field gets: its id (the label names it), and the state and the reason of an error
 */
export interface FormFieldControlProps {
  id: string;
  invalid: boolean;
  'aria-describedby': string | undefined;
}

export interface FormFieldProps {
  /**
   * The id of the control. The hint and the error have the same id with `-hint` and `-error`. Default: a generated one
   */
  id?: string | undefined;
  label: ReactNode;
  /**
   * What helps the person to fill the field in, under the control. A screen reader reads it with the field
   */
  hint?: ReactNode;
  /**
   * Why the field is refused. Without it, the field is valid
   */
  error?: string | undefined;
  className?: string | undefined;
  /**
   * Renders the control with the props that it gets: `{(field) => <TextInput {...field} name="email" />}`
   */
  children: (control: FormFieldControlProps) => ReactNode;
}

/**
 * One field of a form: the label, the control, the hint and the error, in this order. The field itself says that it is
 * invalid (`aria-invalid`, with the border of an error) and why (`aria-describedby`: the hint, then the error), so nobody
 * writes these ids by hand (#1573).
 *
 * For a `TextInput`, a `PasswordInput` or a `Textarea`. Not for a check box, whose label is beside it, and not for a group
 * of controls: a `fieldset` with `data-invalid`. After a refused submit, `useFocusOnRefusal` brings the person to the field.
 */
export function FormField({ id, label, hint, error, className, children }: FormFieldProps) {
  const generatedId = useId();
  const fieldId = id ?? generatedId;
  const hasHint = hint !== undefined && hint !== null && hint !== false && hint !== '';
  const hintId = `${fieldId}-hint`;
  const errorId = `${fieldId}-error`;
  const describedBy = [hasHint ? hintId : null, error ? errorId : null].filter(Boolean).join(' ');

  return (
    <div className={className}>
      <InputLabel htmlFor={fieldId}>{label}</InputLabel>
      <div className="mt-1">{children({ id: fieldId, invalid: Boolean(error), 'aria-describedby': describedBy || undefined })}</div>
      {hasHint && (
        <p id={hintId} className="mt-1 text-xs text-muted">
          {hint}
        </p>
      )}
      <InputError id={errorId} className="mt-2" message={error} />
    </div>
  );
}
