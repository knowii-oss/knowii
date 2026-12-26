import { expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { router } from '@inertiajs/react';
import { useMarks } from './use-marks';

vi.mock('@inertiajs/react', () => ({ router: { visit: vi.fn() } }));

it('sends a mark that waited for the page of now, not for the one of the press', async () => {
  let give: (worked: boolean) => void = () => undefined;
  const first = vi.fn(() => new Promise<boolean>((resolve) => (give = resolve)));
  const second = vi.fn(async () => true);
  const { result, rerender } = renderHook(({ save }) => useMarks(save), { initialProps: { save: first as typeof second } });
  act(() => result.current.ask('a', true));
  act(() => result.current.ask('b', true));
  rerender({ save: second });
  await act(async () => give(true));

  expect(first).toHaveBeenCalledExactlyOnceWith('a', true);
  expect(second).toHaveBeenCalledExactlyOnceWith('b', true);
  expect(result.current.wanted).toEqual({});
});

it('stays on the page after the mark that was the last one, also when a newer wish took the place of its answer', async () => {
  const gives: ((answer: boolean | 'stay') => void)[] = [];
  const save = vi.fn(() => new Promise<boolean | 'stay'>((resolve) => gives.push(resolve)));
  const { result } = renderHook(() => useMarks(save));
  const press = { preventDefault: vi.fn(), button: 0 } as unknown as React.MouseEvent;
  act(() => result.current.goOn(press, '/next', 'a'));
  act(() => result.current.ask('a', true));
  await act(async () => gives[0]?.('stay'));
  await act(async () => gives[1]?.(true));

  expect(save).toHaveBeenCalledTimes(2);
  expect(router.visit).not.toHaveBeenCalled();
  expect(result.current.goingOn).toBeNull();
});
