import { act, renderHook } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { UPLOAD_WAITS, useWaiting } from './use-waiting';

describe('useWaiting', () => {
  const start = () => renderHook(() => useWaiting({ current: null }));

  it('stops a press while an image waits, says why, and goes on once nothing waits', () => {
    const { result } = start();
    act(() => result.current.onWaits('cover')(UPLOAD_WAITS));
    expect(result.current.isWaiting).toBe(true);
    expect(result.current.why).toBeNull();

    let stopped = false;
    act(() => {
      stopped = result.current.stops('save');
    });
    expect(stopped).toBe(true);
    expect(result.current.why).toBe('Wait until the image is uploaded, then save.');

    act(() => result.current.onWaits('cover')(null));
    expect(result.current.why).toBeNull();
    act(() => {
      stopped = result.current.stops('save');
    });
    expect(stopped).toBe(false);
  });

  it('says nothing about the next image before the next press', () => {
    const { result } = start();
    act(() => result.current.onWaits('body')('Insert the image or remove it'));
    act(() => void result.current.stops('save'));
    act(() => result.current.onWaits('body')(null));

    act(() => result.current.onWaits('body')('Insert the image or remove it'));
    expect(result.current.isWaiting).toBe(true);
    expect(result.current.why).toBeNull();
  });
});
