import { useEffect, useRef } from 'react';

// How often an open page looks if the pause is over
const CHECK_MS = 30_000;

/**
 * A pause of the joins that ends while the page is open (#1910, ADR 0044): no live update says it, so the page reads itself again, and the
 * words of the pause go. The server knows what is there now: the community can be full. It asks again until the pause is gone from the page,
 * because the clock of the browser can be ahead.
 */
export function useJoinPauseEnd(until: string | null | undefined, readAgain: () => void): void {
  const latest = useRef(readAgain);
  useEffect(() => {
    latest.current = readAgain;
  });
  useEffect(() => {
    if (!until) {
      return undefined;
    }
    const timer = setInterval(() => {
      if (Date.parse(until) <= Date.now()) {
        latest.current();
      }
    }, CHECK_MS);
    return () => clearInterval(timer);
  }, [until]);
}
