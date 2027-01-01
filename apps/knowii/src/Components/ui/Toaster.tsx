import type { ComponentType, FocusEvent, ReactNode } from 'react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { FaCircleCheck, FaCircleInfo, FaCircleXmark, FaTriangleExclamation, FaXmark } from 'react-icons/fa6';
import type { Toast, ToastSeverity } from '@knowii/common';
import { DEFAULT_TOAST_LIFE, useToasts } from '@knowii/common';
import { cn } from './cn';
import type { ToolkitLinkProps } from './ToolkitContext';
import { useToolkit } from './ToolkitContext';
import { useAwayFromControl } from './toaster-place';

const severityIcons: Record<ToastSeverity, ReactNode> = {
  success: <FaCircleCheck className="text-success" />,
  info: <FaCircleInfo className="text-primary" />,
  warn: <FaTriangleExclamation className="text-warning" />,
  error: <FaCircleXmark className="text-danger-text" />,
};

// The time between the empty live region of a new toast and its text: one frame or more, so that a screen reader
// knows the region before the text (it announces only the changes of a region that it already knows)
const ANNOUNCE_DELAY = 100;

const severityBarClasses: Record<ToastSeverity, string> = {
  success: 'bg-success',
  info: 'bg-overlay/60',
  warn: 'bg-warning',
  error: 'bg-danger-text',
};

/**
 * Moves an element with the selection in it: the browser ends the selection of an element that moves
 */
function moveInto(place: HTMLElement | null, element: HTMLElement) {
  const selection = document.getSelection();
  const { anchorNode = null, anchorOffset = 0, focusNode = null, focusOffset = 0 } = selection ?? {};
  place?.append(element);
  if (anchorNode && focusNode && (element.contains(anchorNode) || element.contains(focusNode))) {
    selection?.setBaseAndExtent(anchorNode, anchorOffset, focusNode, focusOffset);
  }
}

interface ToastItemProps {
  toast: Toast;
  onDismiss: (id: string) => void;
  linkComponent: ComponentType<ToolkitLinkProps>;
}

function ToastItem({ toast, onDismiss, linkComponent: Link }: ToastItemProps) {
  const [paused, setPaused] = useState(false);
  const remaining = useRef(toast.life ?? DEFAULT_TOAST_LIFE);
  // A toast with a link waits for the user: a few seconds are not enough to reach it with the keyboard (WCAG 2.2.1). A
  // failure waits too: often nothing else on the page says it, and a person who looked away does not know. It goes when the
  // person closes it, or when the same action works (AppDataProvider)
  const stays = toast.severity === 'error' || toast.sticky === true || toast.action !== undefined;
  // Each toast is its own live region (#1651): an alert for an error, a status for the others. Its text shows at once,
  // next to the region, and moves into it after the delay: the region announces it once. The same elements move, so a person who
  // reads the text or selects it keeps their place
  const [text] = useState(() => document.createElement('div'));
  const region = useRef<HTMLDivElement>(null);
  const besideRegion = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    besideRegion.current?.append(text);
    const timer = window.setTimeout(() => moveInto(region.current, text), ANNOUNCE_DELAY);
    return () => window.clearTimeout(timer);
  }, [text]);

  // Auto-dismiss, paused while the pointer or the focus is on the toast (WCAG 2.2.1: timing adjustable)
  useEffect(() => {
    if (stays || paused) {
      return;
    }
    const startedAt = Date.now();
    const timer = window.setTimeout(() => onDismiss(toast.id), remaining.current);
    return () => {
      window.clearTimeout(timer);
      remaining.current -= Date.now() - startedAt;
    };
  }, [paused, toast.id, stays, onDismiss]);

  return (
    <li
      data-toast-id={toast.id}
      className="pointer-events-auto relative flex w-full max-w-[var(--toaster-width,28rem)] animate-toast-in items-start gap-3 overflow-hidden large-text:flex-wrap large-text:gap-1 rounded-xl border border-border bg-surface-elevated py-3 pr-2 pl-5 text-primary large-text:pl-[16px] shadow-2xl motion-reduce:animate-none"
      onMouseEnter={() => setPaused(true)}
      onMouseLeave={() => setPaused(false)}
      onFocus={() => setPaused(true)}
      onBlur={() => setPaused(false)}
    >
      <span aria-hidden="true" className={cn('absolute inset-y-0 left-0 w-1.5', severityBarClasses[toast.severity])} />
      <span aria-hidden="true" className="mt-0.5 text-lg">
        {severityIcons[toast.severity]}
      </span>
      <div className="min-w-0 grow large-text:order-last large-text:basis-full">
        {toast.severity === 'error' ? <div ref={region} role="alert" /> : <div ref={region} role="status" aria-live="polite" />}
        <div ref={besideRegion} />
        {createPortal(
          <>
            <p className="font-bold wrap-anywhere">{toast.summary}</p>
            {toast.detail && <p className="mt-0.5 text-sm wrap-anywhere text-muted">{toast.detail}</p>}
          </>,
          text,
        )}
        {toast.action && (
          <Link
            href={toast.action.href}
            onClick={(event) => {
              toast.action?.onPress?.(event);
              if (toast.action?.staysAfterPress !== true) {
                onDismiss(toast.id);
              }
            }}
            className="touch-target mt-1 text-sm font-bold wrap-anywhere text-primary underline underline-offset-2 hover:no-underline"
          >
            {toast.action.label}
          </Link>
        )}
      </div>
      <button
        type="button"
        onClick={() => onDismiss(toast.id)}
        aria-label="Dismiss notification"
        className="flex size-8 shrink-0 cursor-pointer large-text:ml-auto items-center justify-center rounded-lg text-muted transition-colors hover:bg-overlay/10 hover:text-primary"
      >
        <FaXmark aria-hidden="true" />
      </button>
    </li>
  );
}

/**
 * Shows the toasts of the AppDataProvider (showToast). Render it once, inside the AppDataProvider and outside the pages,
 * so that toasts survive Inertia page visits. The link of a toast is the link of the ToolkitProvider (the Inertia link
 * in the application): the toasts come from every page, so no page gives another one.
 */
export function Toaster() {
  const { toasts, dismissToast } = useToasts();
  const { linkComponent } = useToolkit();
  const region = useAwayFromControl(toasts.length > 0, toasts);
  // A child of the body, beside the application: a dialog counts it as its own then. A press on a message does not close the
  // dialog, which would lose the words of its form (#1595). It is before the page, for the order of Tab
  const [place] = useState(() => document.createElement('div'));
  useLayoutEffect(() => {
    document.body.prepend(place);
    return () => place.remove();
  }, [place]);
  // The element that had the focus before it came to the toasts
  const focusBefore = useRef<HTMLElement | null>(null);

  const rememberFocusBefore = (event: FocusEvent<HTMLElement>) => {
    const previous = event.relatedTarget;
    if (previous instanceof HTMLElement && !event.currentTarget.contains(previous)) {
      focusBefore.current = previous;
    }
  };

  // A toast that goes away with the focus in it gives the focus back to the page, never to nothing (#1564): to the
  // element that had it before, else to another toast
  const dismiss = useCallback(
    (id: string) => {
      const container = region.current;
      if (container?.contains(document.activeElement)) {
        const previous = focusBefore.current;
        const otherToast = container.querySelector<HTMLElement>(`li:not([data-toast-id="${id}"]) button`);
        (previous?.isConnected ? previous : otherToast)?.focus();
      }
      dismissToast(id);
    },
    [dismissToast],
  );

  // At the bottom on every width (#1795): centered on a phone, at the right from sm up. A message never covers the top
  // bar, the user menu, the panel of the bell or the pop-up of the notifications. A page that has a field at its bottom edge
  // sets --toaster-bottom, and on a large screen --toaster-align and --toaster-width (styles.css), so that a message never
  // covers its buttons (#1582). While a dialog is open on a phone, the messages are at the top: the dialog is at the bottom,
  // with the words and the actions of a question. A dialog that reaches the top keeps them above its actions. On a larger screen
  // they are at the left of an open dialog, whose actions are at the right (#1595)
  return createPortal(
    <section
      ref={region}
      aria-label="Status messages"
      className="pointer-events-none fixed inset-x-0 top-[var(--toaster-top,auto)] bottom-[var(--toaster-bottom,1rem)] z-60 px-4"
      onFocus={rememberFocusBefore}
    >
      {/* Not a live region: each toast announces itself, an error as an alert, so that no toast is read twice */}
      <ol className="flex flex-col items-center gap-2 sm:[align-items:var(--toaster-align,flex-end)]">
        {toasts.map((toast) => (
          <ToastItem key={toast.id} toast={toast} onDismiss={dismiss} linkComponent={linkComponent} />
        ))}
      </ol>
    </section>,
    place,
  );
}
