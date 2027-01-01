import type { MouseEvent, ReactNode } from 'react';

export type ToastSeverity = 'success' | 'info' | 'warn' | 'error';

export interface ToastMessage {
  severity: ToastSeverity;
  /**
   * Short message, always shown. A text that a member wrote (a name, a title) has its own direction: `sentence` of the toolkit
   */
  summary: ReactNode;
  /**
   * Optional additional information
   */
  detail?: ReactNode;
  /**
   * Time in milliseconds before the toast is dismissed automatically. Defaults to DEFAULT_TOAST_LIFE. Not for an `error`: a
   * message about a failure stays until the user dismisses it, or until the same action works.
   */
  life?: number;
  /**
   * When true, the toast stays until the user dismisses it
   */
  sticky?: boolean;
  /**
   * A link to the next step, for example "Open the space" after a create (#1576). A toast with an action stays until the
   * user follows the link or dismisses the toast (WCAG 2.2.1): it never goes away by itself.
   */
  action?: ToastAction;
  /**
   * The action whose failure the toast is about (`actionKey()`): the toast goes when this action works. Without it, the
   * provider finds the action that failed with the same words (`actionThatFailedWith()`): give it when the toast has words of
   * its own.
   */
  failedAction?: string | undefined;
}

export interface ToastAction {
  /**
   * The text of the link
   */
  label: string;
  /**
   * The page that the link opens (an Inertia visit)
   */
  href: string;
  /**
   * The toast stays when the person follows the link, until the page is gone: a question about words that are not saved can keep them here
   */
  staysAfterPress?: boolean;
  /**
   * Before the link opens its page. `preventDefault()`: the callback opens it
   */
  onPress?: (event: MouseEvent) => void;
}

export interface Toast extends ToastMessage {
  id: string;
  /**
   * The actions that failed with these words and did not work since
   */
  failedActions: readonly string[];
}
