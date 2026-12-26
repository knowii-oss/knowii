import { expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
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
