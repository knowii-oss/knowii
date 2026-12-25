import type { ReactNode } from 'react';
import { useId, useState } from 'react';
import type { ContentRemovalInput, ModerationGround } from '@knowii/common';
import { contentRemovalInputSchema } from '@knowii/common';
import { Button, Dialog, DialogCloseButton } from '@/Components/ui';
import { readsNote } from './moderation-words';
import type { RemovalErrors } from './removal-errors';
import { useFocusOnError } from './removal-errors';
import { RemovalRuleFields } from './RemovalRuleFields';

export interface DeleteContentDialogProps {
  open: boolean;
  /**
   * "Delete this post?"
   */
  title: string;
  description: string;
  /**
   * The name of the author when the content is of another person: they read why. Null for one's own content, a marker and
   * the content of a deleted account: the dialog is then a short question
   */
  authorName: string | null;
  busy: boolean;
  /**
   * The words of the button that changes nothing: "Cancel", or "Keep the event", because an event can be cancelled too
   */
  cancelLabel?: string;
  onClose: () => void;
  onAfterClose?: (() => void) | undefined;
  /**
   * The person confirmed. The reason is null for a short question. Gives the errors of the server for the fields, or nothing
   */
  onDelete: (reason: ContentRemovalInput | null) => Promise<RemovalErrors | void>;
  /**
   * An option of the delete, above the rule: "Also delete the comments (3)"
   */
  children?: ReactNode;
}

const EMPTY = { ground: null as ModerationGround | null, note: '' };

/**
 * The question before a delete of a post, a comment, a chat message, a resource or an event. For the content of another
 * person (the author of an event is its host) it asks for the rule and the note (#1394, decision 15 of the reports
 * design), and says, before the send, that the author reads both.
 *
 * Accessibility: the focus goes to "Cancel" when the dialog opens, also from an entry of a menu; errors are `role="alert"`
 * next to their field, and the first field with an error gets the focus; a typed note asks "Discard your text?" before the
 * dialog closes.
 */
export function DeleteContentDialog(props: DeleteContentDialogProps) {
  const { open, title, description, authorName, busy, cancelLabel = 'Cancel', onClose, onAfterClose, onDelete, children } = props;
  const id = useId();
  const [values, setValues] = useState(EMPTY);
  const [errors, setErrors] = useState<RemovalErrors>({});
  const fields = useFocusOnError<HTMLDivElement>(errors);

  const change = (changes: Partial<typeof EMPTY>) => {
    setValues((current) => ({ ...current, ...changes }));
    setErrors({});
  };

  const submit = async () => {
    if (busy) {
      return;
    }
    if (authorName === null) {
      await onDelete(null);
      return;
    }
    const parsed = contentRemovalInputSchema.safeParse({ ground: values.ground, note: values.note.trim() || null });
    if (!parsed.success) {
      const found: RemovalErrors = {};
      for (const issue of parsed.error.issues) {
        found[issue.path[0] === 'ground' ? 'ground' : 'note'] = issue.message;
      }
      setErrors(found);
      return;
    }
    setErrors((await onDelete(parsed.data)) ?? {});
  };

  return (
    <Dialog
      open={open}
      onClose={busy ? () => undefined : onClose}
      onAfterClose={() => {
        setValues(EMPTY);
        setErrors({});
        onAfterClose?.();
      }}
      hasUnsavedChanges={values.note.trim() !== '' && !busy}
      size={authorName === null ? 'sm' : 'md'}
      title={title}
      description={description}
      footer={
        <>
          <DialogCloseButton autoFocus disabled={busy}>
            {cancelLabel}
          </DialogCloseButton>
          <Button variant="danger" onClick={() => void submit()} loading={busy}>
            Delete
          </Button>
        </>
      }
    >
      {children || authorName !== null ? (
        <div ref={fields} className="flex flex-col gap-4 wrap-anywhere">
          {children}
          {authorName !== null && (
            <>
              <p id={`${id}-reads`} className="text-sm">
                {readsNote(authorName)}
              </p>
              <RemovalRuleFields
                name={authorName}
                ground={values.ground}
                onGroundChange={(ground) => change({ ground })}
                note={values.note}
                onNoteChange={(note) => change({ note })}
                errors={errors}
              />
            </>
          )}
        </div>
      ) : null}
    </Dialog>
  );
}
