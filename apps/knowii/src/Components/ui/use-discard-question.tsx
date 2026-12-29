import type { ReactNode } from 'react';
import { useRef, useState } from 'react';
import { ConfirmDialog } from './ConfirmDialog';
import { DISCARD_QUESTION } from './Dialog';

/**
 * "Cancel" and Escape of a form in the page (a reply, an edit) ask before they lose words, as a dialog does with
 * `hasUnsavedChanges` (#1581).
 *
 * @param hasWords The form holds words, or an image or a video that waits
 * @param onLeave Closes the form and moves the focus. After "Discard", it runs once the question is gone: the question gives the focus
 * back first
 * @returns `leave` for "Cancel" and Escape, and the question, which goes beside the form, never in it: its keys are not for the form
 */
export function useDiscardQuestion(hasWords: boolean, onLeave: () => void): { leave: () => void; question: ReactNode } {
  const [asking, setAsking] = useState(false);
  const discards = useRef(false);
  return {
    leave: () => {
      // Also after a "Discard" whose question still fades out: this one gets its own answer
      discards.current = false;
      if (hasWords) {
        setAsking(true);
      } else {
        onLeave();
      }
    },
    question: (
      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        onAfterClose={() => {
          if (discards.current) {
            discards.current = false;
            window.setTimeout(onLeave);
          }
        }}
        title={DISCARD_QUESTION.title}
        description={DISCARD_QUESTION.description}
        cancelLabel={DISCARD_QUESTION.keep}
        confirmLabel={DISCARD_QUESTION.discard}
        onConfirm={() => {
          discards.current = true;
          setAsking(false);
        }}
      />
    ),
  };
}
