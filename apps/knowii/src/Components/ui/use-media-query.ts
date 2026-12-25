import { useCallback, useSyncExternalStore } from 'react';

/**
 * Whether a media query matches now, for a layout that classes alone cannot make: another element, or another place in
 * the order of the page. False where the browser has no `matchMedia`.
 */
export function useMediaQuery(query: string): boolean {
  const subscribe = useCallback(
    (onChange: () => void) => {
      const media = window.matchMedia?.(query);
      media?.addEventListener('change', onChange);
      return () => media?.removeEventListener('change', onChange);
    },
    [query],
  );
  return useSyncExternalStore(
    subscribe,
    () => window.matchMedia?.(query).matches ?? false,
    () => false,
  );
}

/**
 * Whether the main pointer of the device is a finger (a phone, a tablet). A laptop with a touch screen has a fine main
 * pointer. It changes when the browser says that the main pointer changed, for example when a mouse is connected.
 */
export function useCoarsePointer(): boolean {
  return useMediaQuery('(pointer: coarse)');
}
