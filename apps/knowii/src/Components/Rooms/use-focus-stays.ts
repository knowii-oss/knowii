import type { RefObject } from 'react';
import { useLayoutEffect, useRef } from 'react';

/**
 * For something that can go away under a press or by itself: when one of its buttons has the focus then, the element with this id gets it, and
 * the person stays where they are
 */
export function useFocusStays<T extends HTMLElement>(id: string): RefObject<T | null> {
  const element = useRef<T>(null);
  useLayoutEffect(() => {
    const here = element.current;
    return () => {
      if (here?.contains(document.activeElement)) {
        document.getElementById(id)?.focus();
      }
    };
  }, [id]);
  return element;
}
