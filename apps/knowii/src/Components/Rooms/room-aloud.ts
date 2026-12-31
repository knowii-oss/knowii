import { useEffect, useRef, useState } from 'react';

/**
 * What a screen reader says by itself about new messages and raised hands (#1935): the voices of the session come first, so a few words, now
 * and then, are what a person gets who chose nothing
 */
export type Aloud = 'number' | 'each' | 'nothing';
export const SAYS_EVERY_MS = 30_000;
const TOGETHER_MS = 2000;

/**
 * Calls `say` while there is something new, at most one time in `gap`. What comes within two seconds is said together
 */
export function useCalmly(hasNews: boolean, gap: number, say: () => void): void {
  const last = useRef(0);
  const latest = useRef(say);
  // What came in the moment of the words waits for the next ones
  const [round, setRound] = useState(0);
  useEffect(() => {
    latest.current = say;
  });
  useEffect(() => {
    if (!hasNews) {
      return undefined;
    }
    const timer = setTimeout(
      () => {
        last.current = Date.now();
        latest.current();
        setRound((now) => now + 1);
      },
      Math.max(TOGETHER_MS, last.current + gap - Date.now()),
    );
    return () => clearTimeout(timer);
  }, [hasNews, gap, round]);
}
