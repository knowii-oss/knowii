import type { ReactNode } from 'react';
import { useRef, useState } from 'react';
import { ConfirmDialog } from '@/Components/ui';
import { INVITATION_WORDS } from './invitation-words';

export interface InvitationsToSend {
  /**
   * The words of the button that the person pressed
   */
  label: string;
  /**
   * Sends them. A text is why they did not go: the question says it and stays
   */
  send: () => Promise<string | void>;
  /**
   * What gets the focus when the question is gone. Without an element, the button that asked gets it back
   */
  focusAfter: () => HTMLElement | null;
}

/**
 * The question before invitations go out of a community without a free place (#1910): nobody can join with one until there is a place.
 * It asks for each way to send: one address, a file, and the ones that send again
 */
export function useFullQuestion(): { ask: (invitations: InvitationsToSend) => void; question: ReactNode } {
  const [asked, setAsked] = useState<InvitationsToSend | null>(null);
  const focusAfter = useRef<(() => HTMLElement | null) | null>(null);

  return {
    ask: setAsked,
    question: (
      <ConfirmDialog
        open={asked !== null}
        onClose={() => setAsked(null)}
        onAfterClose={() => {
          const find = focusAfter.current;
          focusAfter.current = null;
          // After the dialog gave the focus back
          window.setTimeout(() => find?.()?.focus());
        }}
        title={INVITATION_WORDS.fullQuestion}
        description={INVITATION_WORDS.fullText}
        confirmLabel={asked?.label}
        confirmVariant="primary"
        onConfirm={async () => {
          const problem = await asked?.send();
          if (problem) {
            return problem;
          }
          focusAfter.current = asked?.focusAfter ?? null;
          setAsked(null);
          return undefined;
        }}
      />
    ),
  };
}
