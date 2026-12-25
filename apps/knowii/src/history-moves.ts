/*
 * "Back" and "Forward" between two entries of the same page. Inertia answers them by starting the page again: what the page
 * loaded, its scroll positions and its open forms go. A page that has a part of its own in its address (the open thread of a
 * chat, #1582) can answer in place of Inertia.
 *
 * Inertia listens on the window. A browser calls the listeners of the window in the order in which they came, with or
 * without `capture`: this one comes before the application starts (main.tsx), and stops the event for the next ones.
 */

/**
 * Returns true when it answered: Inertia then does not hear the event
 */
export type HistoryMoveHandler = (event: PopStateEvent) => boolean;

const handlers = new Set<HistoryMoveHandler>();

const onPopState = (event: PopStateEvent) => {
  if ([...handlers].some((handler) => handler(event))) {
    event.stopImmediatePropagation();
  }
};

/**
 * Call it before the application starts. A second call changes nothing: the browser keeps one listener, at its first place
 */
export function startHistoryMoves(): void {
  window.addEventListener('popstate', onPopState);
}

/**
 * The page answers "Back" and "Forward". Returns the stop
 */
export function onHistoryMove(handler: HistoryMoveHandler): () => void {
  handlers.add(handler);
  return () => handlers.delete(handler);
}
