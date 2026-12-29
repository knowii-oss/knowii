import type { ReactNode, Ref } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useId, useImperativeHandle, useMemo, useRef } from 'react';
import type { CommentForm as CommentFormValues } from '@knowii/common';
import { COMMENT_EDITOR_ROWS, commentFormSchema, knowiiApiClient, MAX_LENGTH_COMMENT_BODY, useAppData } from '@knowii/common';
import { Button, InputError, MarkdownEditor, useAskBeforeReload } from '@/Components/ui';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import { useCanSend } from '../../use-can-send';

export interface CommentFormHandle {
  /**
   * The person wrote something: the text is not the one that the form started with
   */
  isChanged: () => boolean;
  /**
   * The focus goes to the text, or to "Preview" while it is open
   */
  focus: () => void;
}

export interface CommentFormProps {
  ref?: Ref<CommentFormHandle>;
  /**
   * Community of the post: members to mention and mentions in the preview
   */
  communityCuid: string;
  /**
   * Accessible name of the editor ("Write a comment", "Reply to Ada")
   */
  label: string;
  /**
   * The label above the field, for all to see: a reply says who it answers (#1584). Else the label is for screen readers only
   */
  shownLabel?: ReactNode;
  submitLabel: string;
  initialBody?: string;
  /**
   * `initialBody` is only the name of the person who gets the answer ("@ada "): the member writes after it, and it is not a
   * comment on its own (#1584)
   */
  startsWithName?: boolean;
  autoFocus?: boolean;
  /**
   * Saves the comment. Returns the field error to show, or null on success (the form then clears itself and puts the
   * focus back in the field).
   */
  onSubmit: (values: CommentFormValues) => Promise<string | null>;
  /**
   * Closes the form: "Cancel", and Escape while the text is not changed (#1624). The parent puts the focus back on the
   * button that opened the form.
   */
  onCancel?: () => void;
  /**
   * Whether the field holds words that are not sent, each time that this changes, and "no" when the form goes away
   */
  onDraft?: ((hasDraft: boolean) => void) | undefined;
}

/**
 * Comment, reply and edit form: a compact Markdown editor with its buttons.
 */
export function CommentForm({
  ref,
  communityCuid,
  label,
  shownLabel,
  submitLabel,
  initialBody = '',
  startsWithName = false,
  autoFocus = false,
  onSubmit,
  onCancel,
  onDraft,
}: CommentFormProps) {
  const id = useId();
  const mentions = useMentionSource(communityCuid);
  const images = useImageUploader(communityCuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, communityCuid),
    [communityCuid],
  );
  const form = useForm<CommentFormValues>({
    resolver: zodResolver(commentFormSchema),
    defaultValues: { body: initialBody },
    mode: 'onChange',
  });

  const canSend = useCanSend(form.control, commentFormSchema);

  const root = useRef<HTMLFormElement>(null);
  const { showToast } = useAppData();

  useEffect(() => {
    if (autoFocus) {
      form.setFocus('body');
      if (startsWithName) {
        const field = root.current?.querySelector('textarea');
        field?.setSelectionRange(field.value.length, field.value.length);
      }
    }
  }, [autoFocus, startsWithName, form]);

  useImperativeHandle(ref, () => ({
    isChanged: () => form.getValues('body') !== initialBody,
    focus: () => {
      const preview = root.current?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"]:not(:first-child)');
      if (preview) {
        preview.focus();
      } else {
        form.setFocus('body');
      }
    },
  }));

  const body = useWatch({ control: form.control, name: 'body' });
  const onlyName = startsWithName && body.trim() === initialBody.trim();

  const hasDraft = body.trim() !== '' && body !== initialBody;
  const isSending = form.formState.isSubmitting;
  useAskBeforeReload(hasDraft && !isSending);
  const sayDraft = useRef(onDraft);
  useEffect(() => {
    sayDraft.current = onDraft;
  });
  useEffect(() => {
    if (!hasDraft) {
      return;
    }
    sayDraft.current?.(true);
    return () => sayDraft.current?.(false);
  }, [hasDraft]);

  const submit = async (values: CommentFormValues) => {
    const sent = form.getValues('body');
    const error = await onSubmit(values);
    if (error && root.current === null) {
      // The person left the page before the answer: the field is gone, a message still says it (#1595)
      showToast({ severity: 'error', summary: error });
    } else if (error) {
      form.setError('body', { message: error });
    } else {
      // The form stays on the page: the focus goes back in the field, so that the member can write again (#1618).
      // Before the reset: the reset removes the fields until the next render, and setFocus finds no field then.
      form.setFocus('body');
      // Words that the person wrote during the request stay (#1595)
      if (form.getValues('body') === sent) {
        form.reset({ body: '' });
      }
    }
  };

  const error = form.formState.errors.body?.message;

  return (
    <form
      ref={root}
      onSubmit={(event) => void form.handleSubmit(submit)(event)}
      // Escape closes a reply or an edit form, like "Cancel" (#1624), but only while the text is not changed: one key
      // must not lose what a person wrote (#1563). The editor keeps Escape while its suggestions or one of its panels
      // are open (they prevent the default).
      onKeyDown={(event) => {
        if (event.key === 'Escape' && onCancel && !isSending && !event.defaultPrevented && form.getValues('body') === initialBody) {
          event.preventDefault();
          onCancel();
        }
      }}
      noValidate
      className="flex flex-col gap-2"
      aria-label={label}
    >
      <label htmlFor={`${id}-body`} className={shownLabel ? 'text-sm font-bold wrap-anywhere' : 'sr-only'}>
        {shownLabel ?? label}
      </label>
      <Controller
        name="body"
        control={form.control}
        render={({ field }) => (
          <MarkdownEditor
            id={`${id}-body`}
            value={field.value}
            onChange={field.onChange}
            onBlur={field.onBlur}
            ref={field.ref}
            renderPreview={renderPreview}
            mentions={mentions}
            images={images}
            rows={COMMENT_EDITOR_ROWS}
            maxLength={MAX_LENGTH_COMMENT_BODY}
            // A reply or an edit goes away with the answer: words that the person adds meanwhile would go with it (#1595)
            readOnly={isSending && onCancel !== undefined}
            invalid={!!error}
            aria-describedby={error ? `${id}-error` : undefined}
          />
        )}
      />
      <InputError id={`${id}-error`} message={error} />
      <div className="flex justify-end gap-2">
        {onCancel && (
          <Button size="sm" variant="secondary" onClick={onCancel} disabled={isSending}>
            Cancel
          </Button>
        )}
        <Button size="sm" type="submit" disabled={!canSend || onlyName} loading={isSending}>
          {submitLabel}
        </Button>
      </div>
    </form>
  );
}
