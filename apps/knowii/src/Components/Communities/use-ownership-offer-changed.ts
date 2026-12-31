import { useMemo } from 'react';
import { useSocket, useTypedPage } from '@knowii/common';

/**
 * The question about a new owner of this community came, got its answer or ended (#1910, ADR 0035). Only its two people hear it, on their
 * own channel. The page reads the question again.
 */
export function useOwnershipOfferChanged(communityCuid: string, readAgain: () => void): void {
  const userCuid = useTypedPage().props.auth.user?.cuid ?? '';
  useSocket({
    channel: useMemo(() => ({ type: 'user' as const, userCuid }), [userCuid]),
    enabled: userCuid !== '',
    event: 'ownership_offer.changed',
    callback: (_name, payload) => {
      if (payload.community_cuid === communityCuid) {
        readAgain();
      }
    },
  });
}
