import { useEffect, useLayoutEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import type { KeyboardEvent } from 'react';
import { actionWorked, chatMessageFormSchema, knowiiApiClient, MAX_LENGTH_CHAT_MESSAGE, useAppData } from '@knowii/common';
import { FaCheck, FaPaperPlane } from 'react-icons/fa6';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { AudienceNotice } from '@/Components/Spaces/AudienceNotice';
import type { Readers } from '@/Components/Spaces/readers';
import { isReadOutside } from '@/Components/Spaces/readers';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import {
  Button,
  closeOpenHelp,
  cn,
  isComposing,
  isSendKey,
  MarkdownEditor,
  sendKeyName,
  useAskBeforeReload,
  useCoarsePointer,
  useDiscardQuestion,
  useFieldInView,
  useFocusAfterRender,
  whatIsMissing,
} from '@/Components/ui';
import type { TypedText } from '@/typed-texts';
import { typedText } from '@/typed-texts';

// The action of a message about a text that cannot be sent: it goes when a message is sent
const SEND_A_MESSAGE = 'send a chat message';

export interface ChatComposerProps {
  /**
   * An image or a video waits in the box, which is lost when the field goes away: each time that this changes, and "no" when it does
   */
  onHold?: ((holds: boolean) => void) | undefined;
  id: string;
  communityCuid: string;
  label: string;
  /**
   * The label by default. Shorter where the label holds the name of the room: a long one takes several rows of a small field
   */
  placeholder?: string;
  /**
   * Who can read the message now (`readersOf`). A line above the field where people outside the community read it, else for a screen
   * reader only: the words of the empty field say it. Null: not known, and nothing says it
   */
  readers?: Readers | null | undefined;
  /**
   * Send the text; resolve true when the message is saved (the field then empties)
   */
  onSend: (body: string) => Promise<boolean>;
  /**
   * Up arrow in an empty field: edit the last message of the member (#1185)
   */
  onEditLast?: (() => void) | undefined;
  /**
   * The text of the field, which stays when the field goes away. Another one needs another `key`. Without it, the field
   * starts empty and its text goes with it
   */
  text?: TypedText | undefined;
  submitLabel?: string | undefined;
  /**
   * Who reads it, where a person can expect fewer people: above the field, and on the button that sends
   */
  audience?: { note: string; send: string } | undefined;
  /**
   * The field edits a message: a line above it says so, with "Cancel"
   */
  onCancel?: (() => void) | undefined;
  /**
   * The words can only be copied, once nothing waits in the box: no button and no key sends them, and no hint names one
   */
  copyOnly?: boolean;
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
  readers,
  onSend,
  onEditLast,
  text,
  audience,
  submitLabel = audience?.send ?? 'Send',
  onCancel,
  copyOnly = false,
  hidden = false,
  autoFocus = false,
  onTypingChange,
  onFocusLost,
  onHold,
}: ChatComposerProps) {
  const { showToast } = useAppData();
  const [ownText] = useState(() => text ?? typedText());
  const typed = text ?? ownText;
  const value = useSyncExternalStore(typed.subscribe, typed.get);
  // An image or a video that waits in the box: words that are not sent, and that only this field has
  const [waits, setWaits] = useState<string | null>(null);
  const sayHold = useRef(onHold);
  useEffect(() => {
    sayHold.current = onHold;
  });
  const holds = waits !== null;
  // For the end of a send, which comes after the render that started it
  const holdsNow = useRef(holds);
  useEffect(() => {
    holdsNow.current = holds;
  }, [holds]);
  useEffect(() => {
    if (!holds) {
      return;
    }
    sayHold.current?.(true);
    return () => sayHold.current?.(false);
  }, [holds]);
  useAskBeforeReload(waits !== null || (value.trim() !== '' && typed.changed()));
  const { leave, question } = useDiscardQuestion(waits !== null || typed.changed(), () => onCancel?.());
  const [sending, setSending] = useState(false);
  const focusAfterRender = useFocusAfterRender();
  const textarea = useRef<HTMLTextAreaElement>(null);
  const container = useRef<HTMLDivElement>(null);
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

  useFieldInView(container, textarea);

  // The cleanup runs while the field is still in the page, so it sees the focus in it
  useLayoutEffect(() => {
    const element = container.current;
    return () => {
      if (element?.contains(document.activeElement)) {
        onFocusLost?.();
      }
    };
  }, [hidden, onFocusLost]);

  const changeText = (next: string) => {
    if (textarea.current) {
      typed.set(next);
      onTypingChange?.(next.trim() !== '');
    } else if (typed.get() === value) {
      // The field is gone (its thread closed while an image was on its way): never over what the member typed since then
      typed.set(next);
    }
  };

  const send = async () => {
    // The field stays usable while a message is sent (the focus stays in it); a second Enter waits. So does the one for a message
    // whose image is not in the text yet: the hint says it
    if (copyOnly || sending || waits !== null) {
      return;
    }
    const parsed = chatMessageFormSchema.safeParse({ body: value });
    if (!parsed.success) {
      if (value.trim() !== '') {
        showToast({
          severity: 'error',
          summary: parsed.error.issues[0]?.message ?? 'The message is not valid',
          failedAction: SEND_A_MESSAGE,
        });
      }
      return;
    }
    setSending(true);
    const saved = await onSend(value);
    setSending(false);
    if (saved) {
      actionWorked(SEND_A_MESSAGE);
      // What the member typed after the sent text stays in the field. The field can be gone, or in another place by now
      const now = typed.get();
      const left = now.startsWith(value) ? now.slice(value.length).trimStart() : now;
      typed.set(left);
      if (textarea.current) {
        onTypingChange?.(left.trim() !== '');
        // Not when the member went on meanwhile, to the description of an image or to the other field of the page (the room and a
        // thread are side by side)
        if (!holdsNow.current && (document.activeElement === document.body || container.current?.contains(document.activeElement))) {
          textarea.current.focus();
          if (document.activeElement !== textarea.current) {
            // Sent from the preview: the field shows again after this render
            focusAfterRender(() => textarea.current);
          }
        }
      }
    }
  };

  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    if (isComposing(event)) {
      if (event.key === 'Escape') {
        // Not for the thread panel around the field either
        event.preventDefault();
      }
      return;
    }
    if (event.key === 'Enter' && !event.shiftKey && !event.altKey) {
      if (!coarsePointer || event.ctrlKey || event.metaKey) {
        event.preventDefault();
        if (!(isSendKey(event) && closeOpenHelp(container.current)) && !event.repeat) {
          void send();
        }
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
      // On its way, the text is nowhere else: a refusal gives it back in this field (#1595)
      if (!sending) {
        leave();
      }
    }
  };

  const verb = onCancel ? 'saves' : 'sends';
  const missing = copyOnly ? null : whatIsMissing(onCancel ? 'save' : 'send', waits);
  const SubmitIcon = onCancel ? FaCheck : FaPaperPlane;

  return (
    // The room has a limited height: a tall composer (several images that wait, #1207) takes 70% of it at most, so it never
    // goes over what follows the chat, and the messages keep some room. The field then scrolls, and the buttons stay in view
    // (#1582). The padding keeps the focus rings of its edges visible. A container: with little room, the text field and the
    // button share one row
    <div
      ref={container}
      className={cn(
        '@container -m-1 flex shrink-0 flex-col p-1',
        // The line on who reads a public chat has its own room: two lines on a phone
        isReadOutside(readers) || audience ? 'max-h-[calc(70%+3rem)]' : 'max-h-[70%]',
      )}
      hidden={hidden}
      // One composer, for `AudienceNotice`
      data-composer
      // The messages of the application go higher (styles.css)
      data-edits-message={onCancel ? true : undefined}
    >
      <label htmlFor={id} className="sr-only">
        {label}
      </label>
      {audience && (
        <p id={`${id}-note`} className="mb-1 rounded-lg bg-warning/15 px-3 py-1.5 text-sm font-bold">
          {audience.note}
        </p>
      )}
      <AudienceNotice id={`${id}-readers`} readers={readers} hidden={!isReadOutside(readers)} className="mb-1" />
      <div
        className={cn(
          'grid min-h-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-2',
          // The row of the field is the one that gets lower
          onCancel
            ? 'grid-rows-[auto_minmax(0,1fr)_auto] compact-editor:grid-rows-[minmax(0,1fr)_auto_auto]'
            : // The row of the hint comes with the hint: no empty row, and no gap, while it is out of view
              'grid-rows-[minmax(0,1fr)]',
        )}
      >
        {onCancel && (
          // With little room, in the row of the buttons. They are the last row, under the messages of the application
          <p className="col-span-2 text-sm font-bold compact-editor:col-span-1 compact-editor:row-start-3">Editing your message</p>
        )}
        <div
          className={cn(
            'col-span-2 -m-1 min-h-0 self-stretch overflow-y-auto p-1 compact-editor:col-start-1 compact-editor:row-start-1',
            // An edit has two buttons: the field keeps the whole row
            // With large text too: the button lies over the empty end of its last row
            !onCancel && 'compact-editor:not-large-text:col-span-1',
          )}
        >
          <MarkdownEditor
            id={id}
            ref={textarea}
            value={value}
            onChange={changeText}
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
            aria-describedby={cn(audience && `${id}-note`, readers && `${id}-readers`, `${id}-hint`)}
            onWaits={setWaits}
          />
        </div>
        <p
          id={`${id}-hint`}
          className={cn(
            'text-xs text-muted compact-editor:col-span-2 compact-editor:row-start-2',
            // With little room and a finger, the Enter key of the phone says it: the messages get the line
            coarsePointer && missing === null && 'compact-editor:sr-only',
          )}
        >
          {/* In the page before its words, else a screen reader does not say them */}
          <span role="status" className="text-sm font-bold text-primary">
            {missing}
          </span>
          {missing !== null || copyOnly ? null : coarsePointer ? (
            `Enter adds a line, the button ${verb}. On a keyboard, ${sendKeyName()} ${verb}.`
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
            onCancel ? 'compact-editor:row-start-3' : 'compact-editor:row-start-1 compact-editor:self-end large-text:z-10 large-text:m-1',
          )}
        >
          {onCancel && (
            <Button variant="ghost" size="sm" onClick={leave} disabled={sending} className="h-11 md:h-8 compact-editor:h-11">
              Cancel
            </Button>
          )}
          {!copyOnly && (
            <Button
              size="sm"
              title={submitLabel}
              onClick={() => void send()}
              disabled={waits !== null}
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
          )}
        </span>
      </div>
      {question}
      {/* A link of the page keeps the text, but not an image or a video that waits */}
      <LeaveGuard when={waits !== null} />
    </div>
  );
}
