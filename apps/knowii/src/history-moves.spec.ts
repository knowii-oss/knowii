import { afterEach, describe, expect, it, vi } from 'vitest';
import { onHistoryMove, startHistoryMoves } from './history-moves';

const move = () => window.dispatchEvent(new PopStateEvent('popstate'));
const stops: (() => void)[] = [];

afterEach(() => {
  stops.splice(0).forEach((stop) => stop());
});

describe('startHistoryMoves (#1582)', () => {
  it('lets the page answer before the listeners that come later, and hides the event from them', () => {
    startHistoryMoves();
    const inertia = vi.fn();
    window.addEventListener('popstate', inertia);
    stops.push(() => window.removeEventListener('popstate', inertia));
    // The page comes after Inertia
    const answers = vi.fn().mockReturnValueOnce(true).mockReturnValue(false);
    stops.push(onHistoryMove(answers));

    move();
    expect(answers).toHaveBeenCalledTimes(1);
    expect(inertia).not.toHaveBeenCalled();

    move();
    expect(answers).toHaveBeenCalledTimes(2);
    expect(inertia).toHaveBeenCalledTimes(1);
  });

  it('asks a page that is gone nothing', () => {
    startHistoryMoves();
    const gone = vi.fn(() => true);
    onHistoryMove(gone)();

    move();

    expect(gone).not.toHaveBeenCalled();
  });
});
