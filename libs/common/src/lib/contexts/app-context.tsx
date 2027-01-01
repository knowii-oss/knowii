import type React from 'react';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import type { Toast, ToastMessage } from '../types/toast.intf';
import { actionThatFailedWith, onActionWorked } from '../api/failed-actions';
import { isSaidByPageAccount, sayPageAccountInstead } from '../api/page-account';
import { MAX_VISIBLE_FAILURES, MAX_VISIBLE_TOASTS } from '../constants';

interface AppData {
  /**
   * Show one or more toast messages
   */
  showToast: (message: ToastMessage | ToastMessage[]) => void;
}

interface ToastsData {
  /**
   * The toasts currently shown, oldest first
   */
  toasts: Toast[];
  dismissToast: (id: string) => void;
}

const AppDataContext = createContext<AppData | undefined>(undefined);
const ToastsContext = createContext<ToastsData | undefined>(undefined);

export const useAppData = (): AppData => {
  const context = useContext(AppDataContext);
  if (context === undefined) {
    throw new Error('useAppData must be used within an AppDataProvider');
  }
  return context;
};

/**
 * Read the current toasts. Only the component that renders them needs this.
 */
export const useToasts = (): ToastsData => {
  const context = useContext(ToastsContext);
  if (context === undefined) {
    throw new Error('useToasts must be used within an AppDataProvider');
  }
  return context;
};

function failedActionsOf({ severity, summary, detail, failedAction }: ToastMessage): string[] {
  if (severity !== 'error') {
    return [];
  }
  const action = failedAction ?? actionThatFailedWith(summary) ?? actionThatFailedWith(detail);
  return action === undefined ? [] : [action];
}

/**
 * The messages with one more. A failure takes the place of one that says the same, and of the one of an earlier try of the same
 * action: it is new, so a screen reader says it, and the screen shows only the last one. The oldest messages go when there are too many; the failures have a limit of
 * their own, so that a message about a success does not push one away.
 */
function withToast(current: readonly Toast[], added: Toast): Toast[] {
  const saysTheSame = (toast: Toast) => toast.summary === added.summary && toast.detail === added.detail;
  const isEarlierTry = (toast: Toast) =>
    toast.failedActions.length > 0 && toast.failedActions.every((action) => added.failedActions.includes(action));
  const isSame = (toast: Toast) => added.severity === 'error' && toast.severity === 'error' && (saysTheSame(toast) || isEarlierTry(toast));
  const same = current.filter(isSame);
  const all = [
    ...current.filter((toast) => !isSame(toast)),
    { ...added, failedActions: [...new Set([...same.flatMap((toast) => toast.failedActions), ...added.failedActions])] },
  ];
  const failures = all.filter((toast) => toast.severity === 'error').slice(-MAX_VISIBLE_FAILURES);
  const others = all.filter((toast) => toast.severity !== 'error').slice(-(MAX_VISIBLE_TOASTS - failures.length));
  return all.filter((toast) => failures.includes(toast) || others.includes(toast));
}

/**
 * Provides application-wide services. Rendered once around the Inertia app, so it stays mounted across page visits
 * (toasts survive Inertia page visits).
 */
export const AppDataProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [toasts, setToasts] = useState<Toast[]>([]);
  const nextToastId = useRef(0);

  // Stable value: consumers of showToast never re-render because of it
  const appData = useMemo<AppData>(
    () => ({
      showToast: (message) => {
        const messages = (Array.isArray(message) ? message : [message]).filter(({ severity, summary, detail }) => {
          const said = severity === 'error' ? [summary, detail].filter(isSaidByPageAccount) : [];
          said.forEach(sayPageAccountInstead);
          return said.length === 0;
        });
        const added = messages.map((item): Toast => {
          nextToastId.current += 1;
          return { ...item, id: `toast-${nextToastId.current}`, failedActions: failedActionsOf(item) };
        });
        setToasts((current) => added.reduce(withToast, current));
      },
    }),
    [],
  );

  // The same action worked: what the message says is not true any more
  useEffect(
    () =>
      onActionWorked((action) => {
        setToasts((current) =>
          current.some((toast) => toast.failedActions.includes(action))
            ? current.flatMap((toast) => {
                const left = toast.failedActions.filter((failed) => failed !== action);
                const isOver = left.length === 0 && toast.failedActions.length > 0;
                return isOver ? [] : [{ ...toast, failedActions: left }];
              })
            : current,
        );
      }),
    [],
  );

  const dismissToast = useCallback((id: string) => {
    setToasts((current) => current.filter((toast) => toast.id !== id));
  }, []);

  const toastsData = useMemo<ToastsData>(() => ({ toasts, dismissToast }), [toasts, dismissToast]);

  return (
    <AppDataContext.Provider value={appData}>
      <ToastsContext.Provider value={toastsData}>{children}</ToastsContext.Provider>
    </AppDataContext.Provider>
  );
};
