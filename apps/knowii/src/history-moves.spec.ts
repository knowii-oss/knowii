import { afterEach, describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/react';
import { cameFromHistory, onHistoryMove, startHistoryMoves } from './history-moves';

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

describe('cameFromHistory (#1864)', () => {
  const visit = (changes: object = {}) => {
    const before = vi.mocked(router.on).mock.calls.find(([name]) => name === 'before')?.[1];
    before?.({ detail: { visit: { async: false, prefetch: false, ...changes } } } as never);
  };

  it('is true after "Back" until the person opens a page, and not for a load in the background', () => {
    vi.spyOn(router, 'on').mockReturnValue(() => undefined);
    startHistoryMoves();
    expect(cameFromHistory()).toBe(false);

    move();
    expect(cameFromHistory()).toBe(true);
    visit({ async: true });
    visit({ prefetch: true });
    expect(cameFromHistory()).toBe(true);
    visit();
    expect(cameFromHistory()).toBe(false);
  });

  it('is true when "Back" loads the application again', () => {
    vi.spyOn(router, 'on').mockReturnValue(() => undefined);
    const load = vi.spyOn(performance, 'getEntriesByType').mockReturnValue([{ type: 'back_forward' } as unknown as PerformanceEntry]);
    startHistoryMoves();
    expect(cameFromHistory()).toBe(true);
    load.mockReturnValue([{ type: 'reload' } as unknown as PerformanceEntry]);
    startHistoryMoves();
    expect(cameFromHistory()).toBe(false);
  });
});
