import { useRef, useState } from 'react';

export interface LatestSaveResult<T> {
  // `waits`: another save runs, and it takes this choice after it. The call that runs gives the result of the last choice
  outcome: 'saved' | 'refused' | 'waits';
  // The value of the control after the call
  value: T;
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
 * request at a time. After a refusal, the value is the one that the server has. `send` says if the server took the value.
 */
export function useLatestSave<T>(
  storedAtStart: T,
  send: (value: T) => Promise<boolean>,
  same: (a: T, b: T) => boolean = Object.is,
): LatestSave<T> {
  const [value, setValue] = useState(storedAtStart);
  const [busy, setBusy] = useState(false);
  const stored = useRef(storedAtStart);
  const wanted = useRef(storedAtStart);
  const running = useRef(false);

  const save = async (next: T): Promise<LatestSaveResult<T>> => {
    wanted.current = next;
    setValue(next);
    if (running.current) {
      return { outcome: 'waits', value: next };
    }
    running.current = true;
    setBusy(true);
    let outcome: LatestSaveResult<T>['outcome'] = 'saved';
    while (!same(wanted.current, stored.current)) {
      const target = wanted.current;
      if (await send(target)) {
        stored.current = target;
        outcome = 'saved';
      } else if (same(wanted.current, target)) {
        wanted.current = stored.current;
        setValue(stored.current);
        outcome = 'refused';
      }
    }
    running.current = false;
    setBusy(false);
    return { outcome, value: stored.current };
  };

  return { value, busy, save };
}
