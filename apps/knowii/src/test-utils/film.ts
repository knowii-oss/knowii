import { fireEvent } from '@testing-library/react';
import { vi } from 'vitest';

/**
 * jsdom plays no film: this one has a length, a place, and says what a browser says when it plays, stops and loads. The test calls
 * `vi.restoreAllMocks()` at its end.
 */
export function stubFilm(seconds: number) {
  const places = new WeakMap<HTMLMediaElement, number>();
  const seeks: number[] = [];
  Object.defineProperty(HTMLMediaElement.prototype, 'duration', { configurable: true, get: () => seconds });
  Object.defineProperty(HTMLMediaElement.prototype, 'currentTime', {
    configurable: true,
    get(this: HTMLMediaElement) {
      return places.get(this) ?? 0;
    },
    set(this: HTMLMediaElement, to: number) {
      seeks.push(to);
      places.set(this, to);
    },
  });
  const play = vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(function (this: HTMLMediaElement) {
    fireEvent.play(this);
    return Promise.resolve();
  });
  const pause = vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(function (this: HTMLMediaElement) {
    fireEvent.pause(this);
  });
  const load = vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(function (this: HTMLMediaElement) {
    places.set(this, 0);
    fireEvent.timeUpdate(this);
    fireEvent.loadedMetadata(this);
  });
  return {
    play,
    pause,
    load,
    seeks,
    video: () => document.querySelector('video') as HTMLVideoElement,
    /**
     * The film plays until this second
     */
    reach(at: number) {
      const video = document.querySelector('video') as HTMLVideoElement;
      places.set(video, at);
      fireEvent.timeUpdate(video);
    },
  };
}
