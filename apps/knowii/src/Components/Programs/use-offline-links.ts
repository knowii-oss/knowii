import { useEffect, useRef } from 'react';
import { router } from '@inertiajs/react';
import { useAppData } from '@knowii/common';
import { PROGRAM_WORDS } from './program-words';

/**
 * A link of the page pressed without a connection: the page stays, and says so. A reload in the background says nothing
 */
export function useOfflineLinks(): void {
  const { showToast } = useAppData();
  const isBackground = useRef(false);

  useEffect(() => {
    const stopStart = router.on('start', ({ detail: { visit } }) => {
      isBackground.current = visit.only.length > 0 || visit.except.length > 0;
    });
    // False: the router does nothing itself with the failure
    const stopFailure = router.on('networkError', () => {
      if (!isBackground.current) {
        showToast({ severity: 'warn', summary: PROGRAM_WORDS.offline });
      }
      return false;
    });
    return () => {
      stopStart();
      stopFailure();
    };
  }, [showToast]);
}
