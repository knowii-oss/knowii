import { useCallback } from 'react';
import { actionWorked, useAppData } from '@knowii/common';

interface CopyWords {
  copied: string;
  failed: string;
  /** What the person can do by hand */
  detail: string;
}

/**
 * Copies a text, and says whether it worked. The message about a failure goes when the same text is copied
 */
export function useCopy(): (text: string, words: CopyWords) => Promise<void> {
  const { showToast } = useAppData();

  return useCallback(
    async (text: string, { copied, failed, detail }: CopyWords) => {
      const action = `copy ${text}`;
      try {
        await navigator.clipboard.writeText(text);
        actionWorked(action);
        showToast({ severity: 'success', summary: copied });
      } catch {
        showToast({ severity: 'error', summary: failed, detail, failedAction: action });
      }
    },
    [showToast],
  );
}

/**
 * The same for the address of a post, a comment or a resource. After a failure, the message shows the address
 */
export function useCopyLink(): (url: string) => Promise<void> {
  const copy = useCopy();
  return useCallback((url: string) => copy(url, { copied: 'Link copied', failed: 'Could not copy the link', detail: url }), [copy]);
}
