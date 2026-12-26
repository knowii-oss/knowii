const MOVES = ['keydown', 'pointerdown', 'wheel', 'touchmove'] as const;

/**
 * Watches for a person who types, presses or scrolls while the page waits for an answer. The returned function stops the
 * watch and says if they did: a jump that comes late then leaves the focus and the place where they are.
 */
export function watchPerson(): () => boolean {
  let moved = false;
  const note = () => {
    moved = true;
  };
  MOVES.forEach((name) => window.addEventListener(name, note, { capture: true, passive: true }));
  return () => {
    MOVES.forEach((name) => window.removeEventListener(name, note, { capture: true }));
    return moved;
  };
}
