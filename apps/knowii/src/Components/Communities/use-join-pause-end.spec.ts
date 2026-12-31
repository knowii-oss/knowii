import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { renderHook } from '@testing-library/react';
import { useJoinPauseEnd } from './use-join-pause-end';

const UNTIL = '2027-01-06T13:05:00Z';

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2027-01-06T13:03:50Z') });
});
afterEach(() => {
  vi.useRealTimers();
});

it('reads the page again at the end of a pause, until the pause is gone from the page (#1910)', () => {
  const readAgain = vi.fn();
  const { rerender } = renderHook(({ until }: { until: string | null }) => useJoinPauseEnd(until, readAgain), {
    initialProps: { until: UNTIL } as { until: string | null },
  });
  vi.advanceTimersByTime(60_000);
  expect(readAgain).not.toHaveBeenCalled();
  // The clock of the browser can be ahead of the one of the server: it asks again
  vi.advanceTimersByTime(60_000);
  expect(readAgain).toHaveBeenCalledTimes(2);
  rerender({ until: null });
  vi.advanceTimersByTime(120_000);
  expect(readAgain).toHaveBeenCalledTimes(2);
});
