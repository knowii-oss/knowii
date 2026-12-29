/*
 * Which action failed with which words. A message about a failure stays on the screen until the person closes it, or until the
 * same action works: the API client and the visits of the pages say here what failed and what worked, and the provider of the
 * messages (`AppDataProvider`) listens.
 */

type Listener = (action: string) => void;

// The last failures are enough: a message shows right after its failure
const MAX_REMEMBERED_WORDS = 50;

const actionByWords = new Map<string, string>();
const listeners = new Set<Listener>();

/**
 * The name of an action: its method and its address, without the query
 */
export function actionKey(method: string, address: string): string {
  return `${method.toLowerCase()} ${new URL(address, 'http://any.host').pathname}`;
}

/**
 * An action did not work
 *
 * @param words The words that the person can read about it
 */
export function actionFailed(action: string, words: readonly string[]): void {
  for (const text of words) {
    // Again at the end: the oldest words leave first
    actionByWords.delete(text);
    actionByWords.set(text, action);
  }
  for (const text of [...actionByWords.keys()].slice(0, -MAX_REMEMBERED_WORDS)) {
    actionByWords.delete(text);
  }
}

/**
 * The action that failed last with these words. Undefined: no action did
 */
export function actionThatFailedWith(words: unknown): string | undefined {
  return typeof words === 'string' ? actionByWords.get(words) : undefined;
}

/**
 * An action worked: the messages about its failure go
 */
export function actionWorked(action: string): void {
  listeners.forEach((listener) => listener(action));
}

/**
 * @returns Stops listening
 */
export function onActionWorked(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}
