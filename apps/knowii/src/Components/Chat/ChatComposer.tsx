import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { chatMessageFormSchema, knowiiApiClient, MAX_LENGTH_CHAT_MESSAGE, useAppData } from '@knowii/common';
import { FaCheck, FaPaperPlane } from 'react-icons/fa6';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import { Button, cn, MarkdownEditor, useCoarsePointer } from '@/Components/ui';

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
  /**
   * The field edits a message: a line above it says so, with "Cancel"
   */
  onCancel?: (() => void) | undefined;
  /**
   * Out of view, with its text: the field of an edit is in its place
   */
  hidden?: boolean;
  /**
   * Take the focus when shown, with the caret at the end (an edit opened with the Up arrow)
   */
  autoFocus?: boolean;
  /**
   * The member types (true) or sent the message, emptied the field (false): typing indicators (#1187)
   */
  onTypingChange?: ((typing: boolean) => void) | undefined;
  /**
   * Each change of the text by the member
   */
  onTextChange?: ((text: string) => void) | undefined;
  /**
   * The field leaves the view or the page while it has the focus. The same function at each render
   */
  onFocusLost?: (() => void) | undefined;
}

/**
 * The message field of a chat (#1185): Markdown with mentions and images. Up arrow in an empty field edits the last own
 * message, Escape cancels an edit.
 *
 * What Enter does follows the main pointer of the device (#1582). With a mouse or a touchpad, Enter sends and Shift+Enter
 * adds a line. With a finger, Enter adds a line and the button sends: the keyboard of a phone has no Shift+Enter.
 * Ctrl+Enter and Cmd+Enter send on every device. The hint says which one it is, and so does the Enter key of a phone.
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
  hidden = false,
  autoFocus = false,
  onTypingChange,
  onTextChange,
  onFocusLost,
}: ChatComposerProps) {
  const { showToast } = useAppData();
  const [value, setValue] = useState(initialValue);
  const [sending, setSending] = useState(false);
  const textarea = useRef<HTMLTextAreaElement>(null);
  const container = useRef<HTMLDivElement>(null);
  // The text of now, for the end of a request that started with an older one
  const latestText = useRef(initialValue);
  const coarsePointer = useCoarsePointer();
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

  // The cleanup runs while the field is still in the page, so it sees the focus in it
  useLayoutEffect(() => {
    const element = container.current;
    return () => {
      if (element?.contains(document.activeElement)) {
        onFocusLost?.();
      }
    };
  }, [hidden, onFocusLost]);

  const changeText = (text: string) => {
    latestText.current = text;
    setValue(text);
    onTypingChange?.(text.trim() !== '');
  };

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
      // What the member typed after the sent text stays in the field
      const text = latestText.current;
      changeText(text.startsWith(value) ? text.slice(value.length).trimStart() : text);
      textarea.current?.focus();
    }
  };

  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    // An input method composes a word: its keys are not for the field. Safari says so with the key code 229 only, for the
    // Enter that ends the word
    if (event.nativeEvent.isComposing || event.nativeEvent.keyCode === 229) {
      if (event.key === 'Escape') {
        // Not for the thread panel around the field either
        event.preventDefault();
      }
      return;
    }
    if (event.key === 'Enter' && !event.shiftKey && !event.altKey) {
      if (!coarsePointer || event.ctrlKey || event.metaKey) {
        event.preventDefault();
        void send();
      }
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

  const verb = onCancel ? 'saves' : 'sends';
  const SubmitIcon = onCancel ? FaCheck : FaPaperPlane;

  return (
    // The room has a limited height: a tall composer (several images that wait, #1207) takes 70% of it at most and scrolls,
    // so it never goes over what follows the chat, and the messages keep some room. The padding keeps the focus rings of
    // its edges visible. A container: with little room, the text field and the button share one row (#1582)
    <div
      ref={container}
      className="@container -m-1 max-h-[70%] shrink-0 overflow-y-auto p-1"
      hidden={hidden}
      // The messages of the application go higher (styles.css)
      data-edits-message={onCancel ? true : undefined}
    >
      <label htmlFor={id} className="sr-only">
        {label}
      </label>
      <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2">
        {onCancel && (
          // With little room, in the row of the buttons. They are the last row, under the messages of the application
          <p className="col-span-2 text-sm font-bold compact-editor:col-span-1 compact-editor:row-start-3">Editing your message</p>
        )}
        <div
          className={cn(
            'col-span-2 compact-editor:col-start-1 compact-editor:row-start-1',
            // An edit has two buttons: the field keeps the whole row
            !onCancel && 'compact-editor:col-span-1',
          )}
        >
          <MarkdownEditor
            id={id}
            ref={textarea}
            value={value}
            onChange={(text) => {
              changeText(text);
              onTextChange?.(text);
            }}
            onKeyDown={onKeyDown}
            autoFocus={autoFocus}
            compact
            enterKeyHint={coarsePointer ? 'enter' : 'send'}
            renderPreview={renderPreview}
            mentions={mentions}
            images={images}
            rows={2}
            maxLength={MAX_LENGTH_CHAT_MESSAGE}
            placeholder={placeholder}
            aria-describedby={`${id}-hint`}
          />
        </div>
        <p
          id={`${id}-hint`}
          className={cn(
            'text-xs text-muted compact-editor:col-span-2 compact-editor:row-start-2',
            // With little room and a finger, the Enter key of the phone says it: the messages get the line
            coarsePointer && 'compact-editor:sr-only',
          )}
        >
          {coarsePointer ? (
            `Enter adds a line, the button ${verb}. On a keyboard, Ctrl+Enter or Cmd+Enter ${verb}.`
          ) : (
            <>
              Enter {verb}, Shift+Enter adds a line
              {/* One line at most where there is little room; a screen reader reads it all */}
              <span className="compact-editor:sr-only">
                {onEditLast ? ', Up arrow edits your last message' : ''}
                {onCancel ? ', Escape cancels' : ''}
              </span>
              .
            </>
          )}
        </p>
        <span
          className={cn(
            'flex items-center gap-2 compact-editor:col-start-2',
            onCancel ? 'compact-editor:row-start-3' : 'compact-editor:row-start-1 compact-editor:self-end',
          )}
        >
          {onCancel && (
            <Button variant="ghost" size="sm" onClick={onCancel} className="h-11 md:h-8 compact-editor:h-11">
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
            {!sending && <SubmitIcon aria-hidden="true" />}
            <span className="compact-editor:not-group-focus-visible/send:sr-only">{submitLabel}</span>
          </Button>
        </span>
      </div>
    </div>
  );
}
