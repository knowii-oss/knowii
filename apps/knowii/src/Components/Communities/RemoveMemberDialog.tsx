import { useId, useState } from 'react';
import type { MemberRemovalInput, ModerationGround } from '@knowii/common';
import { memberRemovalInputSchema } from '@knowii/common';
import { readsNote } from '@/Components/Moderation/moderation-words';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { useFocusOnError } from '@/Components/Moderation/removal-errors';
import { RemovalRuleFields } from '@/Components/Moderation/RemovalRuleFields';
import { Button, Dialog, DialogCloseButton, InputError, Radio, sentence } from '@/Components/ui';

type MemberRemovalErrors = RemovalErrors & { reason?: string };

export interface RemoveMemberDialogProps {
  open: boolean;
  /**
   * The name of the member
   */
  name: string;
  /**
   * Whether the person may remove a member because of what they wrote or of their profile, as the server says. Without it,
   * the dialog shows the other reason only, chosen
   */
  mayRemoveForContent: boolean;
  busy: boolean;
  onClose: () => void;
  onAfterClose?: (() => void) | undefined;
  /**
   * The person confirmed. The reason is null for a removal for another reason: the member gets no statement. Gives the
   * errors of the server for the fields, or nothing
   */
  onRemove: (reason: MemberRemovalInput | null) => Promise<RemovalErrors | void>;
}

const EMPTY = { reason: null as 'content' | 'other' | null, ground: null as ModerationGround | null, note: '' };

/**
 * "Remove <name>?" (#1242), with the question of the reports design (#1394, decision 15): why? A removal because of what
 * the member wrote or of their profile needs the rule and a note, and the dialog says, before the send, that the member
 * reads both. A removal for another reason needs nothing more. Nothing is chosen in advance.
 *
 * Accessibility: the two reasons are native radios in a `fieldset`; errors are `role="alert"` next to their field, and the
 * first field with an error gets the focus; a typed note asks "Discard your text?" before the dialog closes.
 */
export function RemoveMemberDialog({ open, name, mayRemoveForContent, busy, onClose, onAfterClose, onRemove }: RemoveMemberDialogProps) {
  const id = useId();
  const [values, setValues] = useState(EMPTY);
  const [errors, setErrors] = useState<MemberRemovalErrors>({});
  const fields = useFocusOnError<HTMLFormElement>(errors);
  const reason = mayRemoveForContent ? values.reason : 'other';

  const change = (changes: Partial<typeof EMPTY>) => {
    setValues((current) => ({ ...current, ...changes }));
    setErrors({});
  };

  const submit = async () => {
    if (busy) {
      return;
    }
    if (reason === null) {
      setErrors({ reason: 'Choose why you remove them.' });
      return;
    }
    if (reason === 'other') {
      setErrors((await onRemove(null)) ?? {});
      return;
    }
    const parsed = memberRemovalInputSchema.safeParse({ ground: values.ground, note: values.note });
    if (!parsed.success) {
      const found: MemberRemovalErrors = {};
      for (const issue of parsed.error.issues) {
        found[issue.path[0] === 'ground' ? 'ground' : 'note'] = issue.message;
      }
      setErrors(found);
      return;
    }
    setErrors((await onRemove(parsed.data)) ?? {});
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
      size="md"
      title={sentence`Remove ${name}?`}
      description="They lose access to the community. What they wrote stays. They also leave its group conversations. They cannot join again by themselves, even when the community is open: you can invite them again, or let them join again."
      footer={
        <>
          <DialogCloseButton disabled={busy}>Cancel</DialogCloseButton>
          <Button variant="danger" type="submit" form={`${id}-form`} loading={busy}>
            Remove
          </Button>
        </>
      }
    >
      <form
        ref={fields}
        id={`${id}-form`}
        noValidate
        className="flex flex-col gap-4 wrap-anywhere"
        onSubmit={(event) => {
          event.preventDefault();
          void submit();
        }}
      >
        <fieldset className="flex flex-col gap-1" aria-describedby={errors.reason ? `${id}-reason-error` : undefined}>
          <legend className="mb-1 font-semibold">Why do you remove them? (required)</legend>
          {mayRemoveForContent && (
            <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
              <Radio
                name={`${id}-reason`}
                checked={reason === 'content'}
                data-invalid={errors.reason ? true : undefined}
                onChange={() => change({ reason: 'content' })}
              />
              <span>Because of what they wrote or their profile</span>
            </label>
          )}
          <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
            <Radio name={`${id}-reason`} checked={reason === 'other'} onChange={() => change({ reason: 'other' })} />
            <span>For another reason</span>
          </label>
          <InputError id={`${id}-reason-error`} message={errors.reason} />
        </fieldset>

        {reason === 'content' && (
          <>
            <p className="text-sm">{readsNote(name)}</p>
            <RemovalRuleFields
              name={name}
              ground={values.ground}
              onGroundChange={(ground) => change({ ground })}
              note={values.note}
              onNoteChange={(note) => change({ note })}
              noteAlwaysRequired
              noteHint="Say what they wrote, or what in their profile breaks the rule"
              errors={errors}
            />
          </>
        )}
      </form>
    </Dialog>
  );
}
