import type { MouseEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';

/**
 * By the id of what a person marks: done, or not done
 */
export type Wishes = Readonly<Record<string, boolean>>;

const without = (all: Wishes, id: string): Wishes => Object.fromEntries(Object.entries(all).filter(([other]) => other !== id));

export interface Marks {
  /**
   * What the person asked for, until the answer: the page shows it at once
   */
  wanted: Wishes;
  /**
   * What the server refused. The way on is open without the mark
   */
  refused: Wishes;
  /**
   * The page goes on after the marks that run. `marks`: the press that asked for it marked something too, so the words of its
   * button stay
   */
  goingOn: { marks: boolean } | null;
  ask: (id: string, done: boolean) => void;
  /**
   * A press on the link that leads on.
   *
   * @param mark What the same press marks as done. Null: nothing
   */
  goOn: (event: MouseEvent, href: string, mark: string | null) => void;
}

/**
 * The marks at the end of a page of a program (#1866, #1865), the same on the page of each kind of step. One mark at a time: a
 * press that comes while one runs waits for its answer. The last wish of the person wins, and the page goes on only when
 * nothing was refused.
 *
 * @param save Sends one mark. False: it did not work, and the person has the message. `stay`: it worked and it was the last one,
 *   so the page shows the end and does not go on
 * @param onAnswer Runs after an answer that no newer wish replaced
 */
export function useMarks(save: (id: string, done: boolean) => Promise<boolean | 'stay'>, onAnswer?: (worked: boolean) => void): Marks {
  const [wanted, setWanted] = useState<Wishes>({});
  const [refused, setRefused] = useState<Wishes>({});
  const [goingOn, setGoingOn] = useState<Marks['goingOn']>(null);
  const waiting = useRef(new Map<string, boolean>());
  const isRunning = useRef(false);
  const goal = useRef<string | null>(null);
  // The visit of the next page, while it loads
  const leaving = useRef<{ cancel: () => void } | null>(null);
  const mounted = useRef(true);
  // A mark that waited is sent for the page of now, not for the one of the press
  const calls = useRef({ save, onAnswer });
  useEffect(() => {
    calls.current = { save, onAnswer };
  });
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  const run = async () => {
    if (isRunning.current) {
      return;
    }
    isRunning.current = true;
    for (let [wish] = waiting.current; wish !== undefined; [wish] = waiting.current) {
      const [id, done] = wish;
      waiting.current.delete(id);
      const answer = await calls.current.save(id, done);
      const worked = answer !== false;
      if (answer === 'stay') {
        goal.current = null;
      }
      // A newer wish takes the place of this answer
      if (waiting.current.has(id)) {
        continue;
      }
      if (!worked) {
        goal.current = null;
      }
      if (mounted.current) {
        setWanted((all) => without(all, id));
        setRefused((all) => (worked ? without(all, id) : { ...all, [id]: done }));
        calls.current.onAnswer?.(worked);
      }
    }
    isRunning.current = false;
    const href = goal.current;
    goal.current = null;
    // The person can go somewhere else before the answer
    if (!mounted.current) {
      return;
    }
    if (href === null) {
      setGoingOn(null);
    } else {
      router.visit(href, {
        onCancelToken: (token) => {
          leaving.current = token;
        },
        onFinish: () => {
          leaving.current = null;
          if (mounted.current) {
            setGoingOn(null);
          }
        },
      });
    }
  };
  const ask = (id: string, done: boolean) => {
    if (!done) {
      // The person stays with this step
      goal.current = null;
      leaving.current?.cancel();
      setGoingOn(null);
    }
    waiting.current.set(id, done);
    setWanted((all) => ({ ...all, [id]: done }));
    void run();
  };
  const goOn = (event: MouseEvent, href: string, mark: string | null) => {
    if (goingOn) {
      event.preventDefault();
      return;
    }
    if (mark === null && !isRunning.current) {
      return;
    }
    // With a key or the middle button, the next step opens in another tab, and this page stays
    if (!(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0)) {
      event.preventDefault();
      goal.current = href;
      setGoingOn({ marks: mark !== null });
    }
    if (mark !== null) {
      ask(mark, true);
    }
  };

  return { wanted, refused, goingOn, ask, goOn };
}
