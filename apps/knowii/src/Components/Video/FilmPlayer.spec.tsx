import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { keepFilmPlace, readFilmPlace } from '@knowii/common';
import { stubFilm } from '@/test-utils/film';
import { stubPointer } from '@/test-utils/pointer';
import type { FilmPlayerProps } from './FilmPlayer';
import { FilmPlayer } from './FilmPlayer';

const LENGTH = 3720;
let film: ReturnType<typeof stubFilm>;

beforeEach(() => {
  window.localStorage.clear();
  film = stubFilm(LENGTH);
  Element.prototype.scrollIntoView = vi.fn();
});
afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

/**
 * The player, once the browser knows the film
 */
function mount(props: Partial<FilmPlayerProps> = {}, isLoaded = true) {
  const page = render(
    <main>
      <h1>Winter review</h1>
      <FilmPlayer account="ada" film="f1" url="/film?film=f1" durationMs={LENGTH * 1000} title="Winter review" {...props} />
    </main>,
  );
  if (isLoaded) {
    fireEvent.loadedMetadata(film.video());
  }
  return page;
}
const button = (name: string) => screen.getByRole('button', { name });
const bar = () => screen.getByRole<HTMLInputElement>('slider', { name: 'Place in the film' });

describe('FilmPlayer (#1937)', () => {
  it('loads the length only, and plays from its button and from the picture', async () => {
    const { container } = mount();

    expect(screen.getByRole('figure', { name: 'Film: Winter review' })).toBeInTheDocument();
    expect(film.video()).toHaveAttribute('preload', 'metadata');
    expect(film.video()).toHaveAttribute('src', '/film?film=f1');
    expect(film.video()).not.toHaveAttribute('controls');
    expect(screen.getByText('1 h 2 min')).toBeInTheDocument();
    expect(film.play).not.toHaveBeenCalled();
    const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false } } });
    expect(results.violations).toEqual([]);

    await userEvent.click(button('Play'));
    expect(film.play).toHaveBeenCalledOnce();
    expect(button('Pause')).toBeInTheDocument();
    await userEvent.click(film.video());
    expect(film.pause).toHaveBeenCalledOnce();
    expect(button('Play')).toBeInTheDocument();
  });

  it('still says "Play" when the browser refuses to start', async () => {
    mount();
    film.play.mockRejectedValue(new DOMException('No gesture', 'NotAllowedError'));
    await userEvent.click(button('Play'));

    expect(film.play).toHaveBeenCalledOnce();
    expect(button('Play')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('goes back and forward with its buttons and with the keys of the bar, never beyond an end', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
    mount();
    const goes = async (act: () => Promise<void>, to: number) => {
      await act();
      expect(bar()).toHaveValue(String(to));
      vi.advanceTimersByTime(500);
      expect(film.seeks.at(-1)).toBe(to);
    };

    await goes(() => user.click(button('Forward 10 seconds')), 10);
    await goes(() => user.click(button('Back 10 seconds')), 0);
    await goes(() => user.click(button('Back 10 seconds')), 0);
    act(() => bar().focus());
    await goes(() => user.keyboard('{ArrowRight}'), 5);
    // Alt and an arrow go to the page of before: the player leaves them alone
    await goes(() => user.keyboard('{Alt>}{ArrowLeft}{/Alt}'), 5);
    await goes(() => user.keyboard('{Control>}{ArrowRight}{/Control}'), 5);
    await goes(() => user.keyboard('{Meta>}{ArrowRight}{/Meta}'), 5);
    await goes(() => user.keyboard('{ArrowUp}'), 10);
    await goes(() => user.keyboard('{PageUp}'), 70);
    await goes(() => user.keyboard('{ArrowLeft}'), 65);
    await goes(() => user.keyboard('{ArrowDown}'), 60);
    await goes(() => user.keyboard('{PageDown}'), 0);
    fireEvent.change(bar(), { target: { value: '3715' } });
    vi.advanceTimersByTime(500);
    await goes(() => user.keyboard('{PageUp}'), LENGTH);
  });

  it('asks for a new part at most every half second while a person drags the bar, and ends where they stop', () => {
    vi.useFakeTimers();
    mount();
    film.seeks.length = 0;

    for (let to = 100; to < 200; to++) {
      fireEvent.change(bar(), { target: { value: String(to) } });
      vi.advanceTimersByTime(20);
      // The film is still at another place, and the bar does not jump back
      fireEvent.timeUpdate(film.video());
      expect(bar()).toHaveValue(String(to));
    }
    vi.advanceTimersByTime(2000);

    expect(film.seeks.length).toBeLessThanOrEqual(6);
    expect(film.seeks.at(-1)).toBe(199);
  });

  it('says the place in words when the person moves, and not each second', async () => {
    mount();
    expect(bar()).toHaveAttribute('aria-valuetext', 'the start of 1 hour 2 minutes');
    fireEvent.change(bar(), { target: { value: '1450' } });
    expect(bar()).toHaveAttribute('aria-valuetext', '24 minutes 10 seconds of 1 hour 2 minutes');

    await userEvent.click(button('Play'));
    film.reach(1460);
    expect(bar()).toHaveValue('1460');
    expect(bar()).toHaveAttribute('aria-valuetext', '24 minutes 10 seconds of 1 hour 2 minutes');
    // Coming back to the bar tells where the film is now
    fireEvent.focus(bar());
    expect(bar()).toHaveAttribute('aria-valuetext', '24 minutes 20 seconds of 1 hour 2 minutes');
  });

  it('does nothing with a key of one letter', async () => {
    mount();
    button('Play').focus();
    await userEvent.keyboard('kmfjlc0');

    expect(film.play).not.toHaveBeenCalled();
    expect(bar()).toHaveValue('0');
  });

  describe('"Go on at"', () => {
    it('keeps the place while the film plays, at a pause, and not at the end', async () => {
      mount();
      await userEvent.click(button('Play'));
      film.reach(40);
      expect(readFilmPlace('ada', 'f1')).toBe(40);
      film.reach(43);
      expect(readFilmPlace('ada', 'f1')).toBe(40);
      await userEvent.click(button('Pause'));
      expect(readFilmPlace('ada', 'f1')).toBe(43);

      film.reach(LENGTH);
      expect(readFilmPlace('ada', 'f1')).toBeNull();
    });

    it('offers the place of before and the beginning, and each one plays from there', async () => {
      keepFilmPlace('ada', 'f1', 1450, LENGTH);
      const { unmount } = mount();
      // The still picture is the one of the place
      expect(film.seeks).toEqual([1450]);
      expect(bar()).toHaveValue('1450');
      await userEvent.click(button('Go on at 24:10'));
      expect(film.play).toHaveBeenCalledOnce();
      expect(film.video().currentTime).toBe(1450);
      // The two buttons went away, and the focus is on the one that stops the film
      expect(button('Pause')).toHaveFocus();
      expect(screen.queryByRole('button', { name: 'Start from the beginning' })).toBeNull();
      unmount();

      mount();
      await userEvent.click(button('Start from the beginning'));
      expect(film.video().currentTime).toBe(0);
      expect(button('Pause')).toHaveFocus();
    });

    it('goes away when the page plays the film from another place (#1941)', () => {
      keepFilmPlace('ada', 'f1', 1450, LENGTH);
      mount();
      fireEvent.play(film.video());
      expect(screen.queryByRole('button', { name: /^Go on at/ })).toBeNull();
      expect(document.querySelector('.size-16')).toBeNull(); // The big sign over a film that did not start
      // The button of the bar does not go to the kept place either: only the still picture was there
      fireEvent.click(button('Pause'));
      expect(film.seeks).toEqual([1450]);
    });

    it('goes there also when the person is faster than the film', async () => {
      keepFilmPlace('ada', 'f1', 1450, LENGTH);
      mount({}, false);
      await userEvent.click(button('Go on at 24:10'));
      fireEvent.loadedMetadata(film.video());

      expect(film.video().currentTime).toBe(1450);
    });

    it('is of one account and one film', () => {
      keepFilmPlace('ben', 'f1', 1450, LENGTH);
      keepFilmPlace('ada', 'f2', 1450, LENGTH);
      mount();

      expect(screen.queryByRole('button', { name: /^Go on at/ })).toBeNull();
    });
  });

  describe('a film that does not load', () => {
    it('says it, keeps the place, and goes on there after "Try again"', async () => {
      const onTryAgain = vi.fn(() => Promise.resolve(true));
      const { container } = mount({ onTryAgain });
      await userEvent.click(button('Play'));
      film.reach(100);
      fireEvent.error(film.video());

      expect(screen.getByRole('alert')).toHaveTextContent(
        'The film cannot be loaded.Check your connection, then try again. Your place is kept: 1:40.',
      );
      expect(button('Play')).toBeDisabled();
      expect(bar()).toBeDisabled();
      expect(button('Try again')).toHaveFocus();
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false } } });
      expect(results.violations).toEqual([]);

      await userEvent.click(button('Try again'));
      await waitFor(() => expect(film.load).toHaveBeenCalledOnce());
      expect(onTryAgain).toHaveBeenCalledOnce();
      expect(film.video().currentTime).toBe(100);
      expect(film.play).toHaveBeenCalledTimes(2);
      expect(screen.queryByRole('alert')).toBeNull();
      expect(button('Pause')).toHaveFocus();
    });

    it('does not load it again when the page says that it is not there any more', async () => {
      mount({ onTryAgain: () => Promise.resolve(false) });
      fireEvent.error(film.video());
      await userEvent.click(button('Try again'));

      expect(await screen.findByRole('alert')).toBeInTheDocument();
      expect(film.load).not.toHaveBeenCalled();
      // "Play" is disabled again: the focus does not get lost with it
      await waitFor(() => expect(button('Try again')).toHaveFocus());
    });
  });

  it('says that the film loads until it plays or moves, and a jump is no move', async () => {
    mount();
    await userEvent.click(button('Play'));
    fireEvent.waiting(film.video());
    expect(screen.getByRole('status')).toHaveTextContent('The film loads');
    fireEvent.playing(film.video());
    expect(screen.queryByRole('status')).toBeNull();

    fireEvent.waiting(film.video());
    film.reach(600);
    expect(screen.getByRole('status')).toBeInTheDocument();
    // Safari does not always say that it plays again
    film.reach(600.3);
    expect(screen.queryByRole('status')).toBeNull();
  });

  it('says after 10 seconds without a move what the person can do, once, and starts again at the next wait', async () => {
    vi.useFakeTimers();
    const { container } = mount();
    fireEvent.click(button('Play'));
    fireEvent.waiting(film.video());
    act(() => vi.advanceTimersByTime(9_900));
    fireEvent.waiting(film.video());
    expect(screen.getByRole('status')).toHaveTextContent(/^The film loads$/);
    const status = screen.getByRole('status');

    act(() => vi.advanceTimersByTime(200));
    // The same status with other words: a screen reader reads them once, and the words on the picture are not read again
    expect(screen.getByRole('status')).toBe(status);
    expect(status).toHaveTextContent(/^This takes longer than normal. Check your connection.$/);
    expect(container.querySelector('p[aria-hidden]')).toHaveTextContent('This takes longer than normal. Check your connection.');
    act(() => vi.advanceTimersByTime(60_000));
    expect(screen.getAllByRole('status')).toEqual([status]);

    film.reach(1);
    film.reach(1.3);
    expect(screen.queryByRole('status')).toBeNull();
    fireEvent.waiting(film.video());
    expect(screen.getByRole('status')).toHaveTextContent(/^The film loads$/);
  });

  it('starts again after the end', async () => {
    mount();
    await userEvent.click(button('Play'));
    film.reach(LENGTH);
    fireEvent.pause(film.video());
    fireEvent.ended(film.video());

    await userEvent.click(button('Play again'));
    expect(film.video().currentTime).toBe(0);
    expect(button('Pause')).toBeInTheDocument();
  });

  it('plays from where the person went, when the film says that it is over after they left its end', () => {
    vi.useFakeTimers();
    mount();
    fireEvent.change(bar(), { target: { value: String(LENGTH) } });
    vi.advanceTimersByTime(100);
    fireEvent.keyDown(bar(), { key: 'ArrowLeft' });
    fireEvent.ended(film.video());
    act(() => vi.advanceTimersByTime(1000));
    fireEvent.click(button('Play'));

    expect(film.seeks.at(-1)).toBe(LENGTH - 5);
  });

  it('changes its speed and its volume, and a phone keeps the volume of its own buttons', async () => {
    const { unmount } = mount();
    await userEvent.click(button('Speed: 1×'));
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
      '0.75×',
      'Normal',
      '1.25×',
      '1.5×',
      '1.75×',
      '2×',
    ]);
    await userEvent.click(screen.getByRole('option', { name: '1.5×' }));
    expect(film.video().playbackRate).toBe(1.5);
    expect(button('Speed: 1.5×')).toBeInTheDocument();

    await userEvent.click(button('Mute'));
    expect(film.video().muted).toBe(true);
    const volume = screen.getByRole('slider', { name: 'Volume' });
    expect(volume).toHaveAttribute('aria-valuetext', '0 %');
    fireEvent.change(volume, { target: { value: '40' } });
    expect(film.video()).toMatchObject({ muted: false, volume: 0.4 });
    unmount();

    stubPointer('coarse');
    mount();
    expect(screen.queryByRole('slider', { name: 'Volume' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Mute' })).toBeNull();
  });

  it('keeps the speed when the film loads again', async () => {
    mount();
    await userEvent.click(button('Speed: 1×'));
    await userEvent.click(await screen.findByRole('option', { name: '2×' }));
    film.video().playbackRate = 1;
    fireEvent.loadedMetadata(film.video());

    expect(film.video().playbackRate).toBe(2);
  });

  describe('full screen', () => {
    const full = { element: null as Element | null };
    const change = (element: Element | null) => {
      full.element = element;
      fireEvent(document, new Event('fullscreenchange'));
    };
    beforeEach(() => {
      full.element = null;
      Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => full.element });
    });
    afterEach(() => {
      Reflect.deleteProperty(HTMLElement.prototype, 'requestFullscreen');
      Reflect.deleteProperty(HTMLVideoElement.prototype, 'webkitEnterFullscreen');
    });

    it('takes the picture and its controls, which go away while the film plays and come back with a key or a move', () => {
      vi.useFakeTimers();
      const ask = vi.fn(() => Promise.resolve());
      Object.defineProperty(HTMLElement.prototype, 'requestFullscreen', { configurable: true, value: ask });
      mount();
      const figure = screen.getByRole('figure');
      fireEvent.click(button('Play'));
      fireEvent.click(button('Full screen'));
      expect(ask.mock.contexts).toEqual([figure]);
      change(figure);
      expect(button('Leave full screen')).toBeInTheDocument();

      act(() => vi.advanceTimersByTime(3000));
      expect(figure).toHaveAttribute('data-quiet');
      fireEvent.keyDown(button('Pause'), { key: 'Tab' });
      expect(figure).not.toHaveAttribute('data-quiet');
      act(() => vi.advanceTimersByTime(3000));
      // A touch on the picture brings the controls back, and does not stop the film
      fireEvent.click(film.video());
      expect(figure).not.toHaveAttribute('data-quiet');
      expect(film.pause).not.toHaveBeenCalled();
      // A film that stands still keeps its controls
      fireEvent.click(film.video());
      act(() => vi.advanceTimersByTime(9000));
      expect(figure).not.toHaveAttribute('data-quiet');
    });

    it('is the one of the phone where the browser gives it to a film only', async () => {
      const enter = vi.fn();
      Object.defineProperty(HTMLVideoElement.prototype, 'webkitEnterFullscreen', { configurable: true, value: enter });
      mount();
      await userEvent.click(button('Full screen'));

      expect(enter).toHaveBeenCalledOnce();
    });
  });

  it('works without a length from the server', async () => {
    keepFilmPlace('ada', 'f1', 1450, LENGTH);
    mount({ durationMs: null }, false);
    await userEvent.click(button('Go on at 24:10'));
    fireEvent.loadedMetadata(film.video());

    expect(film.video().currentTime).toBe(1450);
    expect(bar()).toHaveAttribute('max', String(LENGTH));
  });
});
