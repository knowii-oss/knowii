import { useCallback, useEffect, useRef } from 'react';

/**
 * The minimum time between two loads of a page that nobody asked for: a change of the live connection, or the return to the tab
 */
export const SHELL_RELOAD_GAP_MS = 10_000;

interface SpacedState {
  running: boolean;
  // A call came while a run was on
  again: boolean;
  // When the last run started, null before the first one
  startedAt: number | null;
  timer: ReturnType<typeof setTimeout> | null;
  mounted: boolean;
}

/**
 * Leaves a minimum gap between the starts of two runs of the same work, for a trigger that can come many times in a row.
 * The first call runs at once. A call during a run, or before the end of the gap, plans one run for the end of the gap,
 * and the calls after it join that run: the last call of a series is always followed by a run. Nothing runs after the
 * component went away.
 *
 * @param run The work: it calls `done` at its end, also when it failed
 */
export function useSpacedRun(run: (done: () => void) => void, gapMs: number): () => void {
  const runRef = useRef(run);
  const state = useRef<SpacedState>({ running: false, again: false, startedAt: null, timer: null, mounted: true });

  useEffect(() => {
    runRef.current = run;
  }, [run]);

  useEffect(() => {
    const current = state.current;
    current.mounted = true;
    return () => {
      current.mounted = false;
      if (current.timer !== null) {
        clearTimeout(current.timer);
        current.timer = null;
      }
    };
  }, []);

  return useCallback(() => {
    const current = state.current;

    function start() {
      current.running = true;
      current.startedAt = performance.now();
      runRef.current(() => {
        current.running = false;
        if (current.again) {
          current.again = false;
          plan();
        }
      });
    }

    function plan() {
      if (!current.mounted || current.timer !== null) {
        return;
      }
      if (current.running) {
        current.again = true;
        return;
      }
      const wait = current.startedAt === null ? 0 : current.startedAt + gapMs - performance.now();
      if (wait <= 0) {
        start();
        return;
      }
      current.timer = setTimeout(() => {
        current.timer = null;
        start();
      }, wait);
    }

    plan();
  }, [gapMs]);
}
