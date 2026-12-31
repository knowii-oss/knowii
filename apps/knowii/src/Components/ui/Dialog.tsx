import type { FocusEvent, ReactNode } from 'react';
import { createContext, useContext, useEffect, useRef, useState } from 'react';
import { DialogBackdrop, DialogPanel, DialogTitle, Description, Transition, useClose } from '@headlessui/react';
import { FaXmark } from 'react-icons/fa6';
import type { ButtonProps } from './Button';
import { Button } from './Button';
import { cn } from './cn';
import { openAtTitle, reserveFooterSpace, revealNewErrors, watchPlaceOfMessages } from './dialog-scroll';
import { hasContent } from './has-content';
import { PanelRoot } from './PanelRoot';
import { useAskBeforeReload } from './use-ask-before-reload';
import { useFirstFocus } from './use-first-focus';
import { useReturnFocus } from './use-return-focus';

export type DialogSize = 'sm' | 'md' | 'lg';

/**
 * The question before the words of a form are lost, in a dialog and in the page (`useDiscardQuestion`)
 */
export const DISCARD_QUESTION = {
  title: 'Discard your text?',
  description: 'You have changes that are not saved. If you close now, they are lost.',
  keep: 'Keep writing',
  discard: 'Discard',
} as const;

const sizeClasses: Record<DialogSize, string> = {
  sm: 'sm:max-w-md',
  md: 'sm:max-w-lg',
  lg: 'sm:max-w-2xl',
};

export interface DialogProps {
  open: boolean;
  /**
   * Called on Escape, on a click outside the panel, on the close button and on a DialogCloseButton. With
   * hasUnsavedChanges, it is called only after "Discard". A caller that does not close (its action runs) does nothing in
   * it: the dialog stays open, and the focus stays where it was.
   */
  onClose: () => void;
  title: ReactNode;
  /**
   * Short text below the title, linked to the dialog with aria-describedby
   */
  description?: ReactNode;
  /**
   * The body. Without content (null, false or an empty text), the dialog has no body and shows no empty band.
   */
  children?: ReactNode;
  /**
   * Actions (buttons), shown at the bottom
   */
  footer?: ReactNode;
  size?: DialogSize;
  className?: string;
  /**
   * Called once the closing animation is over. Reset the content here, so the user does not see it change while
   * the dialog fades out.
   */
  onAfterClose?: () => void;
  /**
   * Called when the window is out of the page and gave the focus back, later than `onAfterClose`. For what moves the focus on.
   */
  onGone?: (() => void) | undefined;
  /**
   * The dialog holds changes that are not saved (#1563), for example the isDirty of a react-hook-form form. While it
   * is true, Escape, a click outside the panel, the close button and a DialogCloseButton do not close the dialog: a
   * question asks "Discard your text?" first. Give false while the form is sent and once it is saved. A close that the
   * caller makes itself (onClose after a save, open={false}) never asks.
   */
  hasUnsavedChanges?: boolean | undefined;
  /**
   * The form of the dialog is on its way (#1595). The person cannot close the dialog before the answer: a refusal would have no
   * place to show, and their words would be gone. A `DialogCloseButton` waits too.
   */
  sending?: boolean | undefined;
  /**
   * The browser keeps the text of the form (`useKeptText`): a reload loses nothing, so the browser does not ask before it. For
   * the other forms with `hasUnsavedChanges`, it asks.
   */
  keepsText?: boolean | undefined;
  /**
   * The close button gets the focus first. For a dialog with nothing to fill in or to press that a menu opens: the menu
   * gives its button the focus back when it closes, unless a control of the dialog has the focus
   */
  autoFocusClose?: boolean;
}

// React calls it with the panel when the dialog opens, and calls the function that it gives when the dialog is gone
const watchPanel = (panel: HTMLElement | null) => {
  if (!panel) {
    return undefined;
  }
  const stops = [openAtTitle(panel), revealNewErrors(panel)];
  return () => stops.forEach((stop) => stop());
};
// Whether the dialog around a DialogCloseButton sends its form
const SendingContext = createContext(false);
const watchArea = (area: HTMLElement | null) => (area ? watchPlaceOfMessages(area) : undefined);
const watchFooter = (footer: HTMLElement | null) => (footer ? reserveFooterSpace(footer) : undefined);

/**
 * Modal dialog built on the Headless UI Dialog: focus trap, Escape to close, focus goes back to the trigger.
 * Put autoFocus on the field that must get the focus first. For a question before an action, use `ConfirmDialog`.
 *
 * The actions stand in one row, on a phone too: each takes its part of the row, and they wrap when their words do not fit, the last
 * one on top (#1581). The footer is sticky, but not in a window under 17rem high (a large zoom, a phone on its side with its keyboard): it would
 * cover half of it. There, each dialog opens at its title, and the first
 * key brings the element with the focus into view. A field that gets the focus later and an error (`role="alert"`) that shows
 * scroll to a place above the footer.
 *
 * A dialog that holds a form with text gives `hasUnsavedChanges` (#1563). Then every close by the person asks first:
 * Escape, a click outside the panel, the close button, and the "Cancel" button of the footer when it is a
 * `<DialogCloseButton>`. "Keep writing" (the focus, and Escape) closes the question and gives the focus back to the
 * form. "Discard" calls `onClose`. The browser asks before a reload. While the form is on its way (`sending`), nothing closes it.
 *
 * ```tsx
 * <Dialog
 *   open={open}
 *   onClose={onClose}
 *   title="New post"
 *   hasUnsavedChanges={form.formState.isDirty && !form.formState.isSubmitting}
 *   sending={form.formState.isSubmitting}
 *   footer={<DialogCloseButton>Cancel</DialogCloseButton>}
 * >
 * ```
 */
export function Dialog({
  open,
  onClose,
  title,
  description,
  children,
  footer,
  size = 'md',
  className,
  onAfterClose,
  onGone,
  hasUnsavedChanges = false,
  sending = false,
  keepsText = false,
  autoFocusClose = false,
}: DialogProps) {
  useReturnFocus(open);
  useAskBeforeReload(open && hasUnsavedChanges && !keepsText);
  const content = useRef<HTMLDivElement>(null);
  useFirstFocus(open, content);
  // The question "Discard your text?" is open
  const [asking, setAsking] = useState(false);
  // The last element of the panel that had the focus. Escape takes the focus away before the dialog hears it, so the
  // element is kept here, and it gets the focus again after "Keep writing".
  const lastFocus = useRef<HTMLElement | null>(null);
  const focusAfterQuestion = useRef(false);
  // How many times the person asked to close, without a question
  const [closeRequests, setCloseRequests] = useState(0);

  // After "Keep writing": the question is closing and the page is no longer inert, so the form can take the focus
  useEffect(() => {
    if (asking || !focusAfterQuestion.current) {
      return;
    }
    focusAfterQuestion.current = false;
    const element = lastFocus.current;
    if (element?.isConnected) {
      element.focus();
    }
  }, [asking]);

  // The caller did not close the dialog, for example because its action runs. Escape took the focus away, and a click
  // outside the panel can take it too: the element that had it gets it again, and a long dialog does not move
  useEffect(() => {
    if (closeRequests > 0 && open && lastFocus.current?.isConnected) {
      lastFocus.current.focus({ preventScroll: true });
    }
    // Only after a request to close: `open` is the answer of the caller to it
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [closeRequests]);

  const requestClose = () => {
    if (hasUnsavedChanges) {
      setAsking(true);
      return;
    }
    if (!sending) {
      onClose();
    }
    setCloseRequests((count) => count + 1);
  };

  const keepWriting = () => {
    focusAfterQuestion.current = true;
    setAsking(false);
  };

  const discard = () => {
    setAsking(false);
    onClose();
  };

  const rememberFocus = (event: FocusEvent<HTMLElement>) => {
    if (event.target instanceof HTMLElement && event.currentTarget.contains(event.target)) {
      lastFocus.current = event.target;
    }
  };

  const hasBody = hasContent(children);

  return (
    <Transition
      show={open}
      afterLeave={() => {
        setAsking(false);
        lastFocus.current = null;
        onAfterClose?.();
      }}
    >
      <PanelRoot onClose={requestClose} onGone={onGone} className="relative z-50">
        <DialogBackdrop
          transition
          className="fixed inset-0 bg-black/70 transition-opacity duration-200 ease-out data-closed:opacity-0 motion-reduce:transition-none"
        />
        <div
          ref={content}
          data-slot="dialog-scroller"
          className="fixed inset-0 w-screen overflow-y-auto [@media(height>=17rem)]:scroll-pb-(--dialog-actions)"
        >
          <div ref={watchArea} className="flex min-h-full items-end justify-center sm:items-center sm:p-4">
            <DialogPanel
              ref={watchPanel}
              transition
              // The place of the messages on a phone (dialog-scroll.ts, styles.css)
              data-slot="dialog-panel"
              onFocus={rememberFocus}
              className={cn(
                'w-full rounded-t-xl border border-border bg-surface text-primary shadow-2xl sm:rounded-xl',
                'transition duration-200 ease-out data-closed:translate-y-4 data-closed:opacity-0 motion-reduce:transition-none',
                sizeClasses[size],
                className,
              )}
            >
              <div className="flex items-start justify-between gap-4 border-b border-border px-5 py-4 large-text:flex-col-reverse large-text:gap-[8px] large-text:px-[12px]">
                <div className="max-w-full min-w-0 wrap-anywhere">
                  <DialogTitle className="flex items-center gap-2 text-lg font-extrabold wrap-anywhere">{title}</DialogTitle>
                  {description && <Description className="mt-1 text-sm wrap-anywhere text-muted">{description}</Description>}
                </div>
                <button
                  type="button"
                  autoFocus={autoFocusClose}
                  onClick={requestClose}
                  aria-label="Close"
                  className="-mt-2 -mr-3 flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted transition-colors hover:bg-overlay/10 hover:text-primary sm:-mt-1 sm:-mr-2 sm:size-9 large-text:mr-0 large-text:size-[44px] large-text:self-end"
                >
                  <FaXmark aria-hidden="true" className="size-5" />
                </button>
              </div>
              {hasBody && (
                <div data-slot="dialog-body" className="px-5 py-4 large-text:px-[12px]">
                  {children}
                </div>
              )}
              {footer && (
                // Sticky: on a small screen, a long form scrolls under the actions, and the actions stay in view
                <div
                  ref={watchFooter}
                  data-slot="dialog-footer"
                  className={cn(
                    'flex flex-wrap-reverse justify-end gap-2 border-border bg-surface px-5 py-3 large-text:px-[12px] max-sm:*:grow sm:flex-nowrap sm:rounded-b-xl sm:py-4',
                    '[@media(height>=17rem)]:sticky [@media(height>=17rem)]:bottom-0',
                    // Each action is 44 px high on a touch screen
                    '[&_:is(a,button)]:touch-target',
                    // Without a body, the line under the title is enough
                    hasBody && 'border-t',
                  )}
                >
                  <SendingContext value={sending}>{footer}</SendingContext>
                </div>
              )}
            </DialogPanel>
          </div>
        </div>
        {(hasUnsavedChanges || asking) && (
          // A dialog nested in this one: Headless UI makes this dialog inert and gives Escape and the clicks outside
          // to the question while it is open
          <Dialog
            open={open && asking}
            onClose={keepWriting}
            size="sm"
            title={DISCARD_QUESTION.title}
            description={DISCARD_QUESTION.description}
            footer={
              <>
                <Button variant="secondary" data-autofocus onClick={keepWriting}>
                  {DISCARD_QUESTION.keep}
                </Button>
                <Button variant="danger" onClick={discard}>
                  {DISCARD_QUESTION.discard}
                </Button>
              </>
            }
          />
        )}
      </PanelRoot>
    </Transition>
  );
}

export type DialogCloseButtonProps = Omit<ButtonProps, 'onClick'>;

/**
 * A button that closes the dialog that holds it, the way Escape does: with hasUnsavedChanges, it asks first. Use it
 * for the "Cancel" of the footer. A secondary button by default.
 */
export function DialogCloseButton({ variant = 'secondary', disabled, ...props }: DialogCloseButtonProps) {
  const close = useClose();
  const sending = useContext(SendingContext);
  return <Button variant={variant} disabled={disabled === true || sending} {...props} onClick={() => close()} />;
}
