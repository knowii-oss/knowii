import { useCallback, useRef, useState } from 'react';
import type { ApiResult } from '@knowii/common';

/**
 * What the server did with a value. `lost`: no clear answer came, so the server can have taken the value or not
 */
export type SendOutcome = 'saved' | 'refused' | 'lost';

/**
 * The end of a call. `waits`: another save runs, and it takes this choice after it. The call that runs gives the result of
 * the last choice
 */
export type SaveOutcome = 'saved' | 'refused' | 'waits';

export interface LatestSave<T> {
  // What the control shows: the last choice, or the stored value after a refusal
  value: T;
  busy: boolean;
  save: (next: T) => Promise<SaveOutcome>;
  // The server has another value, from another place. While a save runs, the control keeps its value: that save wins, and the
  // other value comes back only when it is refused
  follow: (value: T) => void;
}

/**
 * A setting that saves at once and that can change again before the first save ends (#1393): the arrow keys of a radio group.
 * `useInstantSave` leaves out such a change; here the last choice always wins, with one request at a time. After a refusal, the
 * value is the last one that the server took. After a lost answer, every next choice is sent, also the value that shows: nobody
 * knows which one the server has.
 */
export function useLatestSave<T extends string>(storedAtStart: T, send: (value: T) => Promise<SendOutcome>): LatestSave<T> {
  const [value, setValue] = useState(storedAtStart);
  const [busy, setBusy] = useState(false);
  const stored = useRef(storedAtStart);
  const wanted = useRef(storedAtStart);
  const running = useRef(false);
  // The server has `stored`: false after a lost answer
  const certain = useRef(true);

  const save = async (next: T): Promise<SaveOutcome> => {
    wanted.current = next;
    setValue(next);
    if (running.current) {
      return 'waits';
    }
    running.current = true;
    setBusy(true);
    let outcome: SaveOutcome = 'saved';
    while (!certain.current || wanted.current !== stored.current) {
      const sent = wanted.current;
      const answer = await send(sent);
      if (answer === 'saved') {
        stored.current = sent;
        certain.current = true;
        continue;
      }
      if (answer === 'lost') {
        certain.current = false;
      }
      // A choice that came during this call is still to send
      if (wanted.current === sent) {
        wanted.current = stored.current;
        setValue(stored.current);
        outcome = 'refused';
        break;
      }
    }
    running.current = false;
    setBusy(false);
    return outcome;
  };

  const follow = useCallback((next: T) => {
    stored.current = next;
    if (!running.current) {
      wanted.current = next;
      certain.current = true;
      setValue(next);
    }
  }, []);

  return { value, busy, save, follow };
}

/**
 * The outcome of a call of the API: a 4xx is a refusal, and nothing else says that the server did not take the value
 */
export function sendOutcome(result: ApiResult<unknown>): SendOutcome {
  if (result.ok) {
    return 'saved';
  }
  return result.status >= 400 && result.status < 500 ? 'refused' : 'lost';
}
