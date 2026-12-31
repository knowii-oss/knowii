import type { ReactNode } from 'react';
import { useId, useState } from 'react';
import { Button } from './Button';
import type { DialogSize } from './Dialog';
import { Dialog, DialogCloseButton } from './Dialog';
import { hasContent } from './has-content';
import { InputError } from './InputError';

/**
 * The sentence of an action that nothing undoes
 */
export const CANNOT_BE_UNDONE = 'This cannot be undone.';

/**
 * The error of an action that ended with an exception: nobody knows more about it
 */
export const ACTION_FAILED = 'This did not work. Try again.';

export interface ConfirmDialogProps {
  open: boolean;
  /**
   * Called on "Cancel", on Escape, on a click outside the panel and on the close button. Not while the action runs.
   */
  onClose: () => void;
  onAfterClose?: (() => void) | undefined;
  /**
   * As for `Dialog`: the question is out of the page and gave the focus back
   */
  onGone?: (() => void) | undefined;
  /**
   * A question that names the object: "Delete Atlas Garden?"
   */
  title: ReactNode;
  /**
   * What goes and what stays, linked to the dialog with aria-describedby
   */
  description?: ReactNode;
  /**
   * Nothing undoes the action: "This cannot be undone." follows the description. Leave it out when the description
   * already says it.
   */
  cannotBeUndone?: boolean;
  /**
   * What the person fills or chooses before the action: a field, a rule. It is in a form that the confirm button sends.
   */
  children?: ReactNode;
  /**
   * The children hold a field that the person must fill: give autoFocus to that field, and "Cancel" does not take the
   * first focus
   */
  hasRequiredField?: boolean;
  /**
   * The name of the action: "Delete the community". Never "OK" or "Yes".
   */
  confirmLabel?: ReactNode;
  confirmVariant?: 'danger' | 'primary';
  /**
   * The confirm button is off: the required field is not right yet
   */
  confirmDisabled?: boolean;
  cancelLabel?: string;
  /**
   * The person confirmed. The dialog is busy until the promise ends. A text is the error: the dialog shows it and stays
   * open. An exception shows a general error. After a success the caller closes the dialog. Without onConfirm, the dialog only says why the action is not
   * possible, with one button "Close".
   */
  onConfirm?: (() => string | void | Promise<string | void>) | undefined;
  /**
   * Busy for longer than onConfirm: the next page loads
   */
  busy?: boolean;
  size?: DialogSize;
}

/**
 * The question before an action that is hard or impossible to undo (#1577): the name of the object, what goes, "Cancel"
 * and a button that names the action. A dialog with a form of several fields and errors per field is a `Dialog`.
 *
 * Accessibility: the title names the dialog and the description describes it. "Cancel" has the first focus, or the field
 * that the person must fill. While the action runs, the confirm button is busy and keeps the focus, and the dialog does
 * not close. An error is a `role="alert"` in the dialog. After the close, the focus goes back to the control that opened it.
 *
 * ```tsx
 * <ConfirmDialog
 *   open={deleting !== null}
 *   onClose={() => setDeleting(null)}
 *   title={`Delete ${deleting?.name}?`}
 *   description="The space and all its content are deleted."
 *   cannotBeUndone
 *   confirmLabel="Delete"
 *   onConfirm={deleteSpace}
 * />
 * ```
 */
export function ConfirmDialog(props: ConfirmDialogProps) {
  const { open, onClose, onAfterClose, onGone } = props;
  // The question of the last time it was open: the words stay the same while the dialog fades out, also when the caller
  // forgot the object already
  const [question, setQuestion] = useState(props);
  if (open && question !== props) {
    setQuestion(props);
  }
  const {
    title,
    description,
    cannotBeUndone = false,
    children,
    hasRequiredField = false,
    confirmLabel = 'Confirm',
    confirmVariant = 'danger',
    confirmDisabled = false,
    cancelLabel = 'Cancel',
    onConfirm,
    busy: busyOutside = false,
    size = 'sm',
  } = open ? props : question;
  const formId = useId();
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const busy = pending || busyOutside;
  const hasForm = hasContent(children);

  const close = () => {
    if (!busy) {
      setError(null);
      onClose();
    }
  };

  const confirm = async () => {
    // While the dialog fades out, its button is still there: a second press runs nothing
    if (!open || busy || confirmDisabled || !onConfirm) {
      return;
    }
    setPending(true);
    setError(null);
    try {
      setError((await onConfirm()) ?? null);
    } catch (exception) {
      console.error('[Knowii] The confirmed action failed', exception);
      setError(ACTION_FAILED);
    } finally {
      setPending(false);
    }
  };

  return (
    <Dialog
      open={open}
      onClose={close}
      {...(onAfterClose ? { onAfterClose } : {})}
      onGone={onGone}
      size={size}
      title={title}
      description={
        cannotBeUndone ? (
          <>
            {description}
            {hasContent(description) && ' '}
            {CANNOT_BE_UNDONE}
          </>
        ) : (
          description
        )
      }
      footer={
        onConfirm ? (
          <>
            {/* data-autofocus: the dialog of Headless UI also reads it when a menu opened the dialog */}
            <DialogCloseButton autoFocus={!hasRequiredField} data-autofocus={hasRequiredField ? undefined : true} disabled={busy}>
              {cancelLabel}
            </DialogCloseButton>
            <Button
              variant={confirmVariant}
              // The label can hold a name: the button grows to more lines, never wider than the dialog
              className="h-auto min-h-10 shrink py-2 whitespace-normal wrap-anywhere"
              loading={busy}
              disabled={confirmDisabled}
              {...(hasForm ? { type: 'submit', form: formId } : { onClick: () => void confirm() })}
            >
              {confirmLabel}
            </Button>
          </>
        ) : (
          <DialogCloseButton autoFocus data-autofocus>
            Close
          </DialogCloseButton>
        )
      }
    >
      {hasForm || error !== null ? (
        <div className="flex flex-col gap-4 wrap-anywhere">
          {hasForm && (
            <form
              id={formId}
              noValidate
              onSubmit={(event) => {
                event.preventDefault();
                // The dialog can be inside the form of a page (in React, not in the document): that form is not sent
                event.stopPropagation();
                void confirm();
              }}
            >
              {children}
            </form>
          )}
          <InputError message={error ?? undefined} />
        </div>
      ) : null}
    </Dialog>
  );
}
