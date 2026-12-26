import { useCallback, useEffect, useRef, useState } from 'react';
import type { ProgramTargetCourse, ProgramTargets } from '@knowii/common';
import { HttpStatus, knowiiApiClient, MAX_LENGTH_PROGRAM_TARGET_SEARCH } from '@knowii/common';

const programs = knowiiApiClient.communities.programs;

const SEARCH_DELAY_MS = 200;

export interface TargetSearch {
  /**
   * The last answer: it stays while the next one loads. Null before the first one
   */
  found: ProgramTargets | null;
  loading: boolean;
  /**
   * Why the last search did not work
   */
  error: string | null;
  retry: () => void;
}

/**
 * What the person can add, for the text of the search field. An older answer never comes over a newer one. `text` null: no
 * search (the window is closed, or the text is an address)
 */
export function useTargetSearch(communityCuid: string, text: string | null): TargetSearch {
  const query = text === null ? null : text.trim().slice(0, MAX_LENGTH_PROGRAM_TARGET_SEARCH);
  const [answer, setAnswer] = useState<{ query: string; found: ProgramTargets } | null>(null);
  const [failure, setFailure] = useState<{ query: string; text: string } | null>(null);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (query === null) {
      return;
    }
    const controller = new AbortController();
    const load = async () => {
      const result = await programs.findTargets(communityCuid, query, controller.signal);
      if (controller.signal.aborted) {
        return;
      }
      if (result.ok) {
        setAnswer({ query, found: result.data });
        setFailure(null);
      } else {
        setFailure({ query, text: result.status === 0 ? 'No connection. What you chose stays.' : result.message });
      }
    };
    // Not at each key. The first list needs no wait
    const timer = setTimeout(() => void load(), query === '' ? 0 : SEARCH_DELAY_MS);
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [communityCuid, query, attempt]);

  const failed = failure !== null && failure.query === query;
  return {
    found: answer?.found ?? null,
    loading: query !== null && !failed && answer?.query !== query,
    error: failed ? failure.text : null,
    retry: useCallback(() => {
      setFailure(null);
      setAttempt((count) => count + 1);
    }, []),
  };
}

export type CourseState =
  { status: 'loading' } | { status: 'ready'; course: ProgramTargetCourse } | { status: 'error'; text: string; canRetry: boolean };

/**
 * The lessons of the courses that the person opened in the picker, each loaded once
 */
export function useTargetCourses(communityCuid: string): {
  courses: ReadonlyMap<string, CourseState>;
  load: (cuid: string) => void;
  clear: () => void;
} {
  const [courses, setCourses] = useState<ReadonlyMap<string, CourseState>>(new Map());
  const controller = useRef(new AbortController());

  const clear = useCallback(() => {
    controller.current.abort();
    controller.current = new AbortController();
    setCourses(new Map());
  }, []);
  useEffect(() => () => controller.current.abort(), []);

  const load = useCallback(
    (cuid: string) => {
      const { signal } = controller.current;
      const put = (state: CourseState) => setCourses((was) => new Map(was).set(cuid, state));
      put({ status: 'loading' });
      void programs.targetCourse(communityCuid, cuid, signal).then((result) => {
        if (signal.aborted) {
          return;
        }
        if (result.ok) {
          put({ status: 'ready', course: result.data });
          return;
        }
        const isAway = result.status === HttpStatus.NOT_FOUND || result.status === HttpStatus.FORBIDDEN;
        put({
          status: 'error',
          canRetry: !isAway,
          text: isAway
            ? 'This course is not there any more, or you can no longer open it.'
            : result.status === 0
              ? 'No connection. What you chose stays.'
              : 'The lessons did not load.',
        });
      });
    },
    [communityCuid],
  );

  return { courses, load, clear };
}
