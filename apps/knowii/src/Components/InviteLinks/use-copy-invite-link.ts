import { useCallback } from 'react';
import { useCopy } from '@/use-copy';
import { INVITE_LINK_WORDS } from './invite-link-words';

/**
 * Copies the address of an invite link (#1391): the toast "Link copied", or on a failure the toast "Could not copy the
 * link" with the address, so that the person copies it by hand (as the link of a comment)
 */
export function useCopyInviteLink(): (url: string) => Promise<void> {
  const copy = useCopy();

  return useCallback(
    (url: string) => copy(url, { copied: INVITE_LINK_WORDS.linkCopied, failed: INVITE_LINK_WORDS.copyFailed, detail: url }),
    [copy],
  );
}
