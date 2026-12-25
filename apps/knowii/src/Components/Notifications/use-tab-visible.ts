import { useSyncExternalStore } from 'react';

const subscribe = (onChange: () => void) => {
  document.addEventListener('visibilitychange', onChange);
  return () => document.removeEventListener('visibilitychange', onChange);
};

export const isTabVisible = () => document.visibilityState === 'visible';

/**
 * Whether the tab is on screen: a content in a tab that is not was not seen (design 6.1)
 */
export function useTabVisible(): boolean {
  return useSyncExternalStore(subscribe, isTabVisible, () => true);
}
