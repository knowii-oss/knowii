import { useCallback, useEffect, useRef } from 'react';

/** Whether the component is still on the page: an answer of the server can come after the person went to another one */
export function useIsHere(): () => boolean {
  const isHere = useRef(false);
  useEffect(() => {
    isHere.current = true;
    return () => {
      isHere.current = false;
    };
  }, []);
  return useCallback(() => isHere.current, []);
}
