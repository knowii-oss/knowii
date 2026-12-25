import { useRef, useState } from 'react';
import type { ApiResult } from '@knowii/common';

/**
 * What the server did with a value. `lost`: no clear answer came, so the server can have taken the value or not
 */
export type SendOutcome = 'saved' | 'refused' | 'lost';

export interface LatestSaveResult<T> {
  // `waits`: another save runs, and it takes this choice after it. The call that runs gives the result of the last choice
  outcome: 'saved' | 'refused' | 'waits';
  // The value of the control after the call
  value: T;
  // The last value that this call sent
  sent: T;
}

export interface LatestSave<T> {
  // What the control shows: the last choice, or the stored value after a refusal
  value: T;
  busy: boolean;
  save: (next: T) => Promise<LatestSaveResult<T>>;
}

/**
 * A setting that saves at once and that can change again before the first save ends (#1393): the arrow keys of a radio group,
 * or the second one of two fields. `useInstantSave` leaves out such a change; here the last choice always wins, with one
 * request at a time. After a refusal, the value is the last one that the server took. After a lost answer, every next choice is
 * sent, also the value that shows: nobody knows which one the server has.
 */
export function useLatestSave<T>(
  storedAtStart: T,
  send: (value: T) => Promise<SendOutcome>,
  same: (a: T, b: T) => boolean = Object.is,
): LatestSave<T> {
  const [value, setValue] = useState(storedAtStart);
  const [busy, setBusy] = useState(false);
  const stored = useRef(storedAtStart);
  const wanted = useRef(storedAtStart);
  const running = useRef(false);
  // The server has `stored`: false after a lost answer
  const certain = useRef(true);

  const save = async (next: T): Promise<LatestSaveResult<T>> => {
    wanted.current = next;
    setValue(next);
    if (running.current) {
      return { outcome: 'waits', value: next, sent: next };
    }
    running.current = true;
    setBusy(true);
    let outcome: LatestSaveResult<T>['outcome'] = 'saved';
    let sent = next;
    while (!certain.current || !same(wanted.current, stored.current)) {
      sent = wanted.current;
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
      if (same(wanted.current, sent)) {
        wanted.current = stored.current;
        setValue(stored.current);
        outcome = 'refused';
        break;
      }
    }
    running.current = false;
    setBusy(false);
    return { outcome, value: stored.current, sent };
  };

  return { value, busy, save };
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
