import { useEffect, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { chatMessageFormSchema, knowiiApiClient, MAX_LENGTH_CHAT_MESSAGE, useAppData } from '@knowii/common';
import { FaPaperPlane } from 'react-icons/fa6';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import { Button, MarkdownEditor } from '@/Components/ui';

export interface ChatComposerProps {
  id: string;
  communityCuid: string;
  label: string;
  /**
   * The label by default. Shorter where the label holds the name of the room: a long one takes several rows of a small field
   */
  placeholder?: string;
  /**
   * Send the text; resolve true when the message is saved (the field then empties)
   */
  onSend: (body: string) => Promise<boolean>;
  /**
   * Up arrow in an empty field: edit the last message of the member (#1185)
   */
  onEditLast?: (() => void) | undefined;
  /**
   * Initial text (an edit)
   */
  initialValue?: string;
  submitLabel?: string;
  onCancel?: (() => void) | undefined;
  /**
   * Take the focus when shown, with the caret at the end (an edit opened with the Up arrow)
   */
  autoFocus?: boolean;
  /**
   * The member types (true) or sent the message, emptied the field (false): typing indicators (#1187)
   */
  onTypingChange?: ((typing: boolean) => void) | undefined;
}

/**
 * The message field of a chat (#1185): Markdown with mentions and images. Enter sends, Shift+Enter adds a line, Up
 * arrow in an empty field edits the last own message, Escape cancels an edit.
 */
export function ChatComposer({
  id,
  communityCuid,
  label,
  placeholder = label,
  onSend,
  onEditLast,
  initialValue = '',
  submitLabel = 'Send',
  onCancel,
  autoFocus = false,
  onTypingChange,
}: ChatComposerProps) {
  const { showToast } = useAppData();
  const [value, setValue] = useState(initialValue);
  const [sending, setSending] = useState(false);
  const textarea = useRef<HTMLTextAreaElement>(null);
  const mentions = useMentionSource(communityCuid);
  const images = useImageUploader(communityCuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, communityCuid),
    [communityCuid],
  );

  useEffect(() => {
    const field = textarea.current;
    if (autoFocus && field) {
      field.focus();
      field.setSelectionRange(field.value.length, field.value.length);
    }
  }, [autoFocus]);

  const send = async () => {
    // The field stays usable while a message is sent (the focus stays in it); a second Enter waits
    if (sending) {
      return;
    }
    const parsed = chatMessageFormSchema.safeParse({ body: value });
    if (!parsed.success) {
      if (value.trim() !== '') {
        showToast({ severity: 'error', summary: parsed.error.issues[0]?.message ?? 'The message is not valid' });
      }
      return;
    }
    setSending(true);
    const saved = await onSend(value);
    setSending(false);
    if (saved) {
      setValue('');
      onTypingChange?.(false);
      textarea.current?.focus();
    }
  };

  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.altKey && !event.metaKey && !event.nativeEvent.isComposing) {
      event.preventDefault();
      void send();
      return;
    }
    if (event.key === 'ArrowUp' && value === '' && onEditLast) {
      event.preventDefault();
      onEditLast();
      return;
    }
    if (event.key === 'Escape' && onCancel) {
      event.preventDefault();
      onCancel();
    }
  };

  return (
    // The room has a limited height: a tall composer (several images that wait, #1207) takes 70% of it at most and scrolls,
    // so it never goes over what follows the chat, and the messages keep some room. The padding keeps the focus rings of
    // its edges visible. A container: with little room, the text field and the button share one row (#1582)
    <div className="@container -m-1 max-h-[70%] shrink-0 overflow-y-auto p-1">
      <label htmlFor={id} className="sr-only">
        {label}
      </label>
      <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2">
        <div className="col-span-2 compact-editor:col-span-1 compact-editor:col-start-1 compact-editor:row-start-1">
          <MarkdownEditor
            id={id}
            ref={textarea}
            value={value}
            onChange={(text) => {
              setValue(text);
              onTypingChange?.(text.trim() !== '');
            }}
            onKeyDown={onKeyDown}
            autoFocus={autoFocus}
            compact
            renderPreview={renderPreview}
            mentions={mentions}
            images={images}
            rows={2}
            maxLength={MAX_LENGTH_CHAT_MESSAGE}
            placeholder={placeholder}
            aria-describedby={`${id}-hint`}
          />
        </div>
        <p id={`${id}-hint`} className="text-xs text-muted compact-editor:col-span-2 compact-editor:row-start-2">
          Enter sends, Shift+Enter adds a line
          {/* One line at most where there is little room; a screen reader reads it all */}
          <span className="compact-editor:sr-only">
            {onEditLast ? ', Up arrow edits your last message' : ''}
            {onCancel ? ', Escape cancels' : ''}
          </span>
          .
        </p>
        <span className="flex gap-2 compact-editor:col-start-2 compact-editor:row-start-1 compact-editor:self-end">
          {onCancel && (
            <Button variant="ghost" size="sm" onClick={onCancel}>
              Cancel
            </Button>
          )}
          <Button
            size="sm"
            title={submitLabel}
            onClick={() => void send()}
            loading={sending}
            // The press leaves the focus in the field: the keyboard of a phone stays open between two messages
            onMouseDown={(event) => {
              if (document.activeElement === textarea.current) {
                event.preventDefault();
              }
            }}
            // With little room, an icon with its name in the tooltip; the word shows when the keyboard comes to the button
            className="group/send compact-editor:h-11 compact-editor:min-w-11"
          >
            {!sending && <FaPaperPlane aria-hidden="true" />}
            <span className="compact-editor:not-group-focus-visible/send:sr-only">{submitLabel}</span>
          </Button>
        </span>
      </div>
    </div>
  );
}
