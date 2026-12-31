import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderHook } from '@testing-library/react';
import { useThreadAddress } from './use-thread-address';

describe('useThreadAddress', () => {
  const start = window.location.href;
  afterEach(() => window.history.replaceState(null, '', start));

  it('leaves the address of the next page alone, when a question of the room ends after the room is gone', () => {
    window.history.replaceState(null, '', '/room?thread=t1');
    const { result, unmount } = renderHook(() => useThreadAddress(vi.fn()));
    unmount();
    window.history.replaceState(null, '', '/next?thread=t2&message=m2#m2');
    result.current(null);
    expect(window.location.href).toMatch(/\/next\?thread=t2&message=m2#m2$/);
  });
});
