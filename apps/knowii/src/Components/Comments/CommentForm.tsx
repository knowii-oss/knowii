import type { ReactNode, Ref } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useId, useImperativeHandle, useMemo, useRef, useState } from 'react';
import type { CommentForm as CommentFormValues } from '@knowii/common';
import { COMMENT_EDITOR_ROWS, commentFormSchema, knowiiApiClient, MAX_LENGTH_COMMENT_BODY, useAppData } from '@knowii/common';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import {
  Button,
  cn,
  InputError,
  isComposing,
  MarkdownEditor,
  SEND_KEYS,
  sendKeyHint,
  sendWithKey,
  useAskBeforeReload,
  useDiscardQuestion,
  whatIsMissing,
} from '@/Components/ui';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { AudienceNotice } from '@/Components/Spaces/AudienceNotice';
import type { Readers } from '@/Components/Spaces/readers';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import type { TypedText } from '@/typed-texts';
import { joinedWords, typedText } from '@/typed-texts';
import { useCopy } from '@/use-copy';
import { useCanSend } from '../../use-can-send';
import { COPY_WORDS } from './gone-words';

export interface CommentFormHandle {
  /**
   * The person wrote something: the text is not the one that the form started with, or `isWaiting`
   */
  isChanged: () => boolean;
  /**
   * An image or a video waits in the box. Only this form has it: it goes when the form goes away, and the text does not
   */
  isWaiting: () => boolean;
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
   * The label above the field, and the name of the form ("Write a comment", "Reply to Ada")
   */
  label: string;
  /**
   * The label above the field, when it holds a name: a reply says who it answers (#1584)
   */
  shownLabel?: ReactNode;
  submitLabel: string;
  /**
   * Who can read the text now (`readersOf`). Null: not known, and the form says nothing
   */
  readers: Readers | null;
  initialBody?: string;
  /**
   * `initialBody` is only the name of the person who gets the answer ("@ada "): the member writes after it, and it is not a
   * comment on its own (#1584)
   */
  startsWithName?: boolean;
  /**
   * The text of the field, which starts with `initialBody` and stays when the field goes away: the person leaves the page and comes
   * back (#1589). Without it, the text goes with the field
   */
  text?: TypedText | undefined;
  autoFocus?: boolean;
  /**
   * Saves the comment. Returns the field error to show, or null on success (the form then clears itself and puts the
   * focus back in the field).
   */
  onSubmit: (values: CommentFormValues) => Promise<string | null>;
  /**
   * Closes the form: "Cancel" and Escape (#1624), after a question when the person wrote something (#1581). The parent puts the
   * focus back on the button that opened the form.
   */
  onCancel?: () => void;
  /**
   * Whether the field holds words that are not sent, each time that this changes, and "no" when the form goes away
   */
  onDraft?: ((hasDraft: boolean) => void) | undefined;
  /**
   * The comment of the reply or of the edit is gone: what the member can do with their words
   */
  goneNote?: string | undefined;
  /**
   * The words cannot go where they were written for: the member can copy them
   */
  canCopy?: boolean;
  /**
   * No button that sends: the member may not send the words any more
   */
  copyOnly?: boolean;
}

/**
 * What the person wrote after the text that is saved now
 */
const withoutSent = (now: string, sent: string) => (now.startsWith(sent) ? now.slice(sent.length).trimStart() : now);

/**
 * The whole form with its buttons, and last what has the focus: in a window that is too low for both, that one
 */
const showInWindow = (...parts: (Element | null | undefined)[]) =>
  parts.forEach((part) => part?.scrollIntoView({ block: 'nearest', behavior: 'instant' }));

/**
 * Comment, reply and edit form: a text field with its buttons in its box, so that they stay in the window with it (#1581).
 */
export function CommentForm({
  ref,
  communityCuid,
  label,
  shownLabel,
  submitLabel,
  readers,
  initialBody = '',
  startsWithName = false,
  text,
  autoFocus = false,
  onSubmit,
  onCancel,
  onDraft,
  goneNote,
  canCopy = false,
  copyOnly = false,
}: CommentFormProps) {
  const id = useId();
  const mentions = useMentionSource(communityCuid);
  const images = useImageUploader(communityCuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, communityCuid),
    [communityCuid],
  );
  const [ownText] = useState(() => typedText(initialBody));
  const typed = text ?? ownText;
  const form = useForm<CommentFormValues>({
    resolver: zodResolver(commentFormSchema),
    defaultValues: { body: typed.get() },
    mode: 'onChange',
  });
  // While the words are on their way they are in this field only: the page, open again before the answer, does not offer them a second time
  const isOnItsWay = useRef(false);
  useEffect(
    () =>
      typed.subscribe(() => {
        // The refusal of a comment that the person sent before they left the page and came back
        if (!isOnItsWay.current && typed.get() !== form.getValues('body')) {
          form.setValue('body', typed.get());
        }
      }),
    [form, typed],
  );

  const canSend = useCanSend(form.control, commentFormSchema);

  const root = useRef<HTMLFormElement>(null);
  const { showToast } = useAppData();
  const copy = useCopy();

  // The note, or the line on who reads, makes the form higher while the person writes: its buttons stay in the window
  const reader = readers?.who;
  useEffect(() => {
    if (root.current?.contains(document.activeElement)) {
      showInWindow(root.current, document.activeElement);
    }
  }, [goneNote, reader]);

  useEffect(() => {
    if (autoFocus) {
      // After the text that is there: the browser scrolls to the caret for the focus
      const field = root.current?.querySelector('textarea');
      field?.setSelectionRange(field.value.length, field.value.length);
      form.setFocus('body');
      showInWindow(root.current, field);
    }
  }, [autoFocus, form]);

  // An image or a video that waits in the box: words that are not sent, and that only this field has
  const [waits, setWaits] = useState<string | null>(null);
  // For the answer of the server, which comes after the render that sent the words
  const waitsNow = useRef(waits);
  useEffect(() => {
    waitsNow.current = waits;
  }, [waits]);

  useImperativeHandle(ref, () => ({
    isChanged: () => waits !== null || form.getValues('body') !== initialBody,
    isWaiting: () => waits !== null,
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

  const hasDraft = waits !== null || (body.trim() !== '' && body !== initialBody);
  const isSending = form.formState.isSubmitting;
  const verb = submitLabel === 'Save' ? 'save' : 'send';
  const { leave, question } = useDiscardQuestion(hasDraft, () => onCancel?.());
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

  const change = (next: string, show: (next: string) => void) => {
    const before = form.getValues('body');
    show(next);
    if (isOnItsWay.current) {
      typed.endKeyWhenEmpty(next);
    }
    // The field can be gone (an image was on its way): never over what the person wrote since then
    if (!isOnItsWay.current && (root.current !== null || typed.get() === before)) {
      typed.set(next);
    }
  };

  const submit = async (values: CommentFormValues) => {
    const sent = form.getValues('body');
    isOnItsWay.current = true;
    typed.reset();
    const error = await onSubmit(values);
    isOnItsWay.current = false;
    const now = form.getValues('body');
    const left = error ? now : withoutSent(now, sent);
    // Words that came meanwhile: the person wrote in the page that opened again, or an older comment was refused
    const kept = typed.changed() ? typed.get() : '';
    if (root.current === null) {
      // The person left the page before the answer: the field is gone. A message says a refusal (#1595), and the words are there when
      // the page opens again, before the ones that the person wrote since then (#1589)
      if (left.trim() !== '') {
        typed.set(joinedWords(left, kept));
      }
      if (error) {
        showToast({ severity: 'error', summary: error });
      }
      return;
    }
    if (!error && waitsNow.current === null) {
      // Not while the person describes an image that they chose meanwhile. The form stays on the page: the focus goes back in the field, so that the member can write again (#1618).
      // Before the reset: the reset removes the fields until the next render, and setFocus finds no field then.
      form.setFocus('body');
    }
    // Words that the person wrote during the request stay (#1595)
    const next = joinedWords(kept, left);
    if (next === '') {
      form.reset({ body: '' });
      typed.reset();
    } else {
      form.setValue('body', next);
      typed.set(next);
    }
    if (error) {
      form.setError('body', { message: error });
    }
  };

  const askForWords = () => {
    if (onlyName) {
      form.setError('body', { message: 'Write something after the name' }, { shouldFocus: true });
    } else {
      void form.trigger('body', { shouldFocus: true });
    }
  };

  const error = form.formState.errors.body?.message;
  // The reason is under the box: in a low window it would be under the edge
  useEffect(() => {
    if (error) {
      document.getElementById(`${id}-error`)?.scrollIntoView({ block: 'nearest', behavior: 'instant' });
    }
  }, [error, id]);

  return (
    <>
      <form
        ref={root}
        onSubmit={(event) => {
          event.preventDefault();
          if (waits === null && !copyOnly) {
            void form.handleSubmit(submit)(event);
          }
        }}
        // Escape closes a reply or an edit form, like "Cancel" (#1624): both ask before they lose what a person wrote (#1563). The
        // editor keeps Escape while its suggestions, its tools or one of its panels are open (they prevent the default).
        onKeyDown={(event) => {
          if (event.key === 'Escape' && onCancel && !isSending && !event.defaultPrevented && !isComposing(event)) {
            event.preventDefault();
            leave();
          }
          if (!copyOnly) {
            sendWithKey(event, askForWords);
          }
        }}
        noValidate
        className="flex flex-col gap-2"
        aria-label={label}
      >
        <label htmlFor={`${id}-body`} className="font-bold wrap-anywhere">
          {shownLabel ?? label}
        </label>
        <AudienceNotice id={`${id}-readers`} readers={readers} className="-mt-2" />
        {goneNote && (
          // An alert, so that a screen reader says it while the member writes: the focus stays in the field
          <p role="alert" className="rounded-lg border border-border bg-well px-3 py-2 text-sm">
            {goneNote}
          </p>
        )}
        <Controller
          name="body"
          control={form.control}
          render={({ field }) => (
            <MarkdownEditor
              id={`${id}-body`}
              value={field.value}
              onChange={(next) => change(next, field.onChange)}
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
              aria-describedby={cn(error && `${id}-error`, readers && `${id}-readers`) || undefined}
              onWaits={setWaits}
              row={{
                ...(copyOnly ? { missing: null } : { missing: whatIsMissing(verb, waits), hint: sendKeyHint(verb) }),
                end: (
                  <>
                    {onCancel && (
                      <Button size="sm" variant="secondary" onClick={leave} disabled={isSending} className="max-md:h-11">
                        Cancel
                      </Button>
                    )}
                    {canCopy && (
                      <Button
                        size="sm"
                        variant="secondary"
                        // An image that waits is no word to copy
                        disabled={body.trim() === ''}
                        onClick={() => void copy(form.getValues('body'), COPY_WORDS)}
                        className="max-md:h-11"
                      >
                        {COPY_WORDS.button}
                      </Button>
                    )}
                    {!copyOnly && (
                      <Button
                        size="sm"
                        type="submit"
                        disabled={!canSend || onlyName || waits !== null}
                        loading={isSending}
                        aria-keyshortcuts={SEND_KEYS}
                        className="max-md:h-11"
                      >
                        {submitLabel}
                      </Button>
                    )}
                  </>
                ),
              }}
            />
          )}
        />
        <InputError id={`${id}-error`} message={error} />
      </form>
      {question}
      {/* A link of the page keeps the text (`text`), but not an image or a video that waits */}
      <LeaveGuard when={waits !== null} />
    </>
  );
}
