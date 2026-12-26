import { useEffect, useId, useLayoutEffect, useRef } from 'react';
import { Button } from './Button';
import { focusInView } from './use-focus-after-render';

export interface LoadErrorProps {
  /**
   * What did not load: "The members did not load."
   */
  message: string;
  onRetry: () => void;
  /**
   * The new try runs: the button waits and keeps the focus
   */
  retrying?: boolean | undefined;
  /**
   * The element that gets the focus when the list comes and takes "Try again" away: the title of the list
   */
  focusAfterLoad: () => HTMLElement | null;
}

/**
 * The place of a list that did not load, with "Try again" (#1588). Never an empty list: "No members yet" is a fact, and a
 * failed request does not know it. Before the first answer, show a `Skeleton`. A list that is on the screen stays there
 * when a later load fails: a toast says so.
 *
 * Accessibility: the message is an alert, and it is said again when the next try fails too. It describes the button, for a
 * page with several lists. The button keeps the focus while the try runs; then the title of the list gets it.
 */
export function LoadError({ message, onRetry, retrying = false, focusAfterLoad }: LoadErrorProps) {
  const id = useId();
  const button = useRef<HTMLButtonElement>(null);
  const findTarget = useRef(focusAfterLoad);
  useEffect(() => {
    findTarget.current = focusAfterLoad;
  });
  useLayoutEffect(() => {
    const element = button.current;
    return () => {
      // This runs before React takes the button out of the page
      if (element !== null && document.activeElement === element) {
        window.setTimeout(() => {
          const target = document.activeElement === document.body ? findTarget.current() : null;
          if (target) {
            focusInView(target);
          }
        }, 0);
      }
    };
  }, []);

  return (
    <div className="flex flex-wrap items-center gap-2 text-sm text-danger-text">
      <p id={id} role="alert">
        {retrying ? 'Loading again.' : message}
      </p>
      <Button
        ref={button}
        variant="secondary"
        size="sm"
        className="touch-target"
        loading={retrying}
        onClick={onRetry}
        aria-describedby={id}
      >
        Try again
      </Button>
    </div>
  );
}
