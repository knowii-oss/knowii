import type { KeyboardEvent, ReactNode } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { keepFilmPlace, readFilmPlace } from '@knowii/common';
import { Listbox, ListboxButton, ListboxOption, ListboxOptions } from '@headlessui/react';
import {
  FaArrowRotateLeft,
  FaArrowRotateRight,
  FaCheck,
  FaCompress,
  FaExpand,
  FaPause,
  FaPlay,
  FaVolumeHigh,
  FaVolumeXmark,
} from 'react-icons/fa6';
import { activeEntryClasses, Button, cn, Spinner, useCoarsePointer, useFocusAfterRender } from '@/Components/ui';
import { clock, FILM_WORDS, filmLength } from './film-words';

const SPEEDS = [0.75, 1, 1.25, 1.5, 1.75, 2];
const HIDE_AFTER_MS = 3000;
// The place goes to the browser after so many seconds of film
const KEEP_EVERY_SECONDS = 5;
// A person who drags the time bar or holds an arrow asks for a new part at most once in this time
const SEEK_EVERY_MS = 500;
// A film that does not move for so long: "The film loads" becomes a sentence that helps
const SLOW_AFTER_MS = 10_000;

export interface FilmPlayerProps {
  /**
   * Whose place in which film this browser keeps ("Go on at 24:10")
   */
  account: string;
  film: string;
  url: string;
  /**
   * Null: unknown until the browser reads the film
   */
  durationMs: number | null;
  title: string;
  /**
   * Before "Try again" loads the film again: the page asks the server for the replay of now. False: this film is not there any
   * more, and the page shows what is
   */
  onTryAgain?: () => Promise<boolean>;
}

const controlClasses =
  'inline-flex h-11 min-w-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-base font-bold tabular-nums text-primary hover:bg-overlay/10 focus-visible:-outline-offset-2 disabled:cursor-default disabled:opacity-50';

function Control({ label, children, ...rest }: { label: string; children: ReactNode } & React.ComponentProps<'button'>) {
  return (
    <button type="button" aria-label={label} title={label} {...rest} className={cn(controlClasses, rest.className)}>
      {children}
    </button>
  );
}

/**
 * An arrow that turns, with the number of seconds beside it
 */
function Jump({ forward = false }: { forward?: boolean }) {
  const Icon = forward ? FaArrowRotateRight : FaArrowRotateLeft;
  return (
    <span aria-hidden="true" className="flex items-center gap-1 px-1 text-sm">
      <Icon className="size-4" />
      10
    </span>
  );
}

// A range of the browser, so the keyboard, a finger and a screen reader work as everywhere. Its line is drawn below it
const rangeClasses = cn(
  'absolute inset-0 m-0 size-full cursor-pointer appearance-none bg-transparent disabled:cursor-default',
  'rounded-sm focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-primary',
  '[&::-webkit-slider-thumb]:size-4 [&::-webkit-slider-thumb]:appearance-none [&::-webkit-slider-thumb]:rounded-full [&::-webkit-slider-thumb]:bg-primary',
  '[&::-moz-range-thumb]:size-4 [&::-moz-range-thumb]:rounded-full [&::-moz-range-thumb]:border-0 [&::-moz-range-thumb]:bg-primary',
  'forced-colors:appearance-auto forced-colors:[&::-webkit-slider-thumb]:appearance-auto',
);

function Line({ part, loaded = 0 }: { part: number; loaded?: number }) {
  // The middle of the thumb is 8 px from each end
  const width = (share: number) => ({ width: `${Math.min(1, Math.max(0, share)) * 100}%` });
  return (
    <span
      aria-hidden="true"
      className="absolute inset-x-2 top-1/2 h-1.5 -translate-y-1/2 rounded-full bg-border-strong forced-colors:hidden"
    >
      <span className="absolute inset-y-0 left-0 rounded-full bg-muted/50" style={width(loaded)} />
      <span className="absolute inset-y-0 left-0 rounded-full bg-secondary-text" style={width(part)} />
    </span>
  );
}

/**
 * Over the picture while the film loads. The status changes once, so a screen reader says the second sentence once
 */
function Loading() {
  const [isSlow, setIsSlow] = useState(false);
  useEffect(() => {
    const timer = window.setTimeout(() => setIsSlow(true), SLOW_AFTER_MS);
    return () => window.clearTimeout(timer);
  }, []);
  return (
    <div className="pointer-events-none absolute inset-0 flex items-center justify-center p-3">
      <div
        className={cn('flex items-center justify-center gap-3 bg-black/70', isSlow ? 'max-w-sm rounded-xl p-4' : 'size-16 rounded-full')}
      >
        <Spinner className="shrink-0" label={isSlow ? FILM_WORDS.slow : FILM_WORDS.loading} />
        {isSlow && (
          <p aria-hidden="true" className="text-sm font-bold text-white">
            {FILM_WORDS.slow}
          </p>
        )}
      </div>
    </div>
  );
}

/**
 * The player of a stored film (#1937). The browser asks for the film part by part, and the server checks the access at each one.
 *
 * The controls stand below the picture and never cover it: a shared screen has its text there.
 * In full screen they lie over the picture and go away while the film plays; a key, a move or a touch brings them back. No key of one
 * letter does anything: it would take the keys of a screen reader and of a voice control.
 */
export function FilmPlayer({ account, film, url, durationMs, title, onTryAgain }: FilmPlayerProps) {
  const isTouch = useCoarsePointer();
  const figure = useRef<HTMLElement>(null);
  const video = useRef<HTMLVideoElement>(null);
  const playButton = useRef<HTMLButtonElement>(null);
  const againButton = useRef<HTMLButtonElement>(null);
  const focusAfterRender = useFocusAfterRender();
  // Where the film goes once it is loaded, and whether it then plays
  const wanted = useRef<{ at: number; plays: boolean } | null>(null);
  const [kept, setKept] = useState(() => readFilmPlace(account, film));
  const [at, setAt] = useState(kept ?? 0);
  const [total, setTotal] = useState((durationMs ?? 0) / 1000);
  const [loaded, setLoaded] = useState(0);
  const [started, setStarted] = useState(false);
  const [playing, setPlaying] = useState(false);
  const [ended, setEnded] = useState(false);
  const [waiting, setWaiting] = useState(false);
  const [failed, setFailed] = useState(false);
  const [speed, setSpeed] = useState(1);
  const [volume, setVolume] = useState(1);
  const [muted, setMuted] = useState(false);
  const [isFull, setIsFull] = useState(false);
  const [quiet, setQuiet] = useState(false);
  // What a screen reader reads of the place: it changes when the person moves, not each second
  const [said, setSaid] = useState(at);
  const [pointed, setPointed] = useState<number | null>(null);

  // The bar follows the person at once, and the film goes there at most every half second: each jump is a request
  const seek = useRef<{ to: number | null; timer: number | undefined }>({ to: null, timer: undefined });
  const sendSeek = () => {
    const { to } = seek.current;
    seek.current = { to: null, timer: undefined };
    if (to !== null && video.current) {
      video.current.currentTime = to;
      seek.current.timer = window.setTimeout(sendSeek, SEEK_EVERY_MS);
    }
  };
  useEffect(() => () => window.clearTimeout(seek.current.timer), []);
  const go = (to: number) => {
    // Without a length, the browser stops at the end by itself
    const next = Math.min(Math.max(0, to), total > 0 ? total : Number.POSITIVE_INFINITY);
    seek.current.to = next;
    if (seek.current.timer === undefined) {
      sendSeek();
    }
    setAt(next);
    setSaid(next);
    setEnded(false);
    setKept(null);
  };
  // The browser can refuse to start (no gesture): the button then still says "Play". A film that fails sends its own event
  const play = () => {
    setStarted(true);
    void video.current?.play().catch(() => undefined);
  };
  const toggle = () => {
    if (failed) {
      return;
    }
    if (playing) {
      video.current?.pause();
      return;
    }
    if (ended) {
      go(0);
    }
    play();
  };
  const start = (from: number) => {
    go(from);
    play();
    // The two buttons go away
    playButton.current?.focus();
  };
  const tryAgain = async () => {
    wanted.current = { at, plays: started };
    setFailed(false);
    setWaiting(true);
    // The button "Try again" goes away, and "Play" works again
    focusAfterRender(() => playButton.current);
    if ((await onTryAgain?.()) === false) {
      // "Play" works no more: the focus stays in the player until the page shows what is there now (EventAfter)
      if (figure.current?.contains(document.activeElement) === true) {
        focusAfterRender(() => againButton.current);
      }
      setWaiting(false);
      setFailed(true);
      return;
    }
    video.current?.load();
  };

  // In full screen, the controls go away while the film plays and nothing moves
  const timer = useRef<number>(undefined);
  const wake = useCallback(() => {
    setQuiet(false);
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(() => setQuiet(true), HIDE_AFTER_MS);
  }, []);
  useEffect(() => {
    const onChange = () => {
      setIsFull(document.fullscreenElement === figure.current);
      wake();
    };
    document.addEventListener('fullscreenchange', onChange);
    return () => {
      document.removeEventListener('fullscreenchange', onChange);
      window.clearTimeout(timer.current);
    };
  }, [wake]);
  const toggleFull = () => {
    if (isFull) {
      void document.exitFullscreen();
    } else if (figure.current?.requestFullscreen) {
      void figure.current.requestFullscreen();
    } else {
      // An iPhone gives the full screen to a film only, with the controls of the phone
      (video.current as unknown as { webkitEnterFullscreen?: () => void })?.webkitEnterFullscreen?.();
    }
  };

  const hidden = isFull && playing && quiet;

  // The place stays in this browser, every 5 seconds and at each pause
  const last = useRef(0);
  const before = useRef(0);
  const onTime = () => {
    const now = video.current?.currentTime ?? 0;
    // A film that moves is loaded. After fast jumps, Safari can play on without the event that says it
    if (now > before.current && now - before.current < 1 && video.current?.seeking === false) {
      setWaiting(false);
    }
    before.current = now;
    // A jump that waits: the film is still at the place of before
    if (seek.current.to === null) {
      setAt(now);
    }
    if (started && Math.abs(now - last.current) >= KEEP_EVERY_SECONDS) {
      last.current = now;
      keepFilmPlace(account, film, now, total);
    }
  };

  const onSeekKey = (event: KeyboardEvent) => {
    const by = { ArrowLeft: -5, ArrowDown: -5, ArrowRight: 5, ArrowUp: 5, PageDown: -60, PageUp: 60 }[event.key];
    // With another key held, it belongs to the browser: Alt and an arrow go to the page of before
    if (by !== undefined && !event.altKey && !event.ctrlKey && !event.metaKey) {
      event.preventDefault();
      go(at + by);
    }
  };

  return (
    <figure
      ref={figure}
      aria-label={`${FILM_WORDS.film}: ${title}`}
      data-quiet={hidden || undefined}
      onPointerMove={wake}
      onKeyDown={wake}
      onFocus={wake}
      className={cn(
        '@container relative m-0 flex flex-col',
        isFull ? 'size-full bg-black data-quiet:cursor-none' : 'rounded-xl border border-border bg-well',
      )}
    >
      <div className={cn('relative overflow-hidden bg-black', isFull ? 'size-full' : 'aspect-video w-full rounded-t-[11px]')}>
        {/* The controls are below: the picture itself is one more way to play and to pause */}
        <video
          ref={video}
          src={url}
          preload="metadata"
          playsInline
          aria-label={title}
          className="size-full object-contain"
          onClick={() => (hidden ? wake() : toggle())}
          onLoadedMetadata={(event) => {
            const element = event.currentTarget;
            if (Number.isFinite(element.duration)) {
              setTotal(element.duration);
            }
            element.playbackRate = speed;
            element.currentTime = wanted.current?.at ?? at;
            setWaiting(false);
            if (wanted.current?.plays) {
              void element.play().catch(() => undefined);
            }
            wanted.current = null;
          }}
          onTimeUpdate={onTime}
          onProgress={(event) => {
            const { buffered } = event.currentTarget;
            setLoaded(buffered.length > 0 ? buffered.end(buffered.length - 1) : 0);
          }}
          onPlay={() => {
            // Also when the page starts it (playFilmFrom)
            setStarted(true);
            setKept(null);
            setPlaying(true);
            setEnded(false);
            wake();
          }}
          onPlaying={() => setWaiting(false)}
          onWaiting={() => setWaiting(true)}
          onCanPlay={() => setWaiting(false)}
          onPause={() => {
            setPlaying(false);
            keepFilmPlace(account, film, video.current?.currentTime ?? 0, total);
          }}
          // A jump that waits: the person left the end already
          onEnded={() => setEnded(seek.current.to === null)}
          onError={() => {
            // The control that has the focus works no more: the focus goes to the one that helps
            if (figure.current?.contains(document.activeElement) === true) {
              focusAfterRender(() => againButton.current);
            }
            setFailed(true);
            setPlaying(false);
            setWaiting(false);
          }}
        />
        {!started && !failed && kept === null && (
          <div className="pointer-events-none absolute inset-0 flex items-center justify-center bg-black/30">
            <span className="flex size-16 items-center justify-center rounded-full bg-secondary text-white forced-colors:border">
              <FaPlay aria-hidden="true" className="ml-1 size-6" />
            </span>
            {total > 0 && (
              <span className="absolute right-3 bottom-3 rounded-md bg-black/80 px-2 py-0.5 text-sm font-bold text-white">
                {filmLength(total * 1000)}
              </span>
            )}
          </div>
        )}
        {!started && !failed && kept !== null && (
          <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-black/70 p-3">
            <Button className="h-11" leftIcon={<FaPlay aria-hidden="true" />} onClick={() => start(kept)}>
              {FILM_WORDS.goOn(kept)}
            </Button>
            <Button
              className="h-11 bg-white text-black hover:bg-white/90 focus-visible:outline-white"
              variant="secondary"
              onClick={() => start(0)}
            >
              {FILM_WORDS.fromStart}
            </Button>
          </div>
        )}
        {waiting && !failed && <Loading />}
        {failed && (
          <div className="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-black/85 p-3 text-center text-sm text-white @lg:gap-3 @lg:text-base">
            <div role="alert">
              <p className="font-bold">{FILM_WORDS.failed}</p>
              <p>
                {FILM_WORDS.failedHelp} {readFilmPlace(account, film) !== null && FILM_WORDS.failedKept(at)}
              </p>
            </div>
            <Button
              ref={againButton}
              className="h-11 bg-white text-black hover:bg-white/90 focus-visible:outline-white"
              variant="secondary"
              onClick={() => void tryAgain()}
            >
              {FILM_WORDS.tryAgain}
            </Button>
          </div>
        )}
      </div>

      <div
        className={cn(
          'flex flex-col px-2 pb-1',
          isFull &&
            'absolute inset-x-4 bottom-4 mx-auto max-w-5xl rounded-xl bg-well shadow-2xl transition-opacity duration-200 motion-reduce:transition-none',
          // A touch on the place of a button that nobody sees only brings the controls back
          hidden && 'pointer-events-none opacity-0',
        )}
      >
        <div
          className="relative h-11"
          onPointerMove={(event) => {
            const box = event.currentTarget.getBoundingClientRect();
            setPointed(event.pointerType === 'mouse' ? Math.min(1, Math.max(0, (event.clientX - box.left - 8) / (box.width - 16))) : null);
          }}
          onPointerLeave={() => setPointed(null)}
        >
          <Line part={total === 0 ? 0 : at / total} loaded={total === 0 ? 0 : loaded / total} />
          <input
            type="range"
            // The line below goes from left to right in every language, as the ones of all players
            dir="ltr"
            min={0}
            max={Math.floor(total)}
            step={1}
            value={Math.floor(at)}
            disabled={failed}
            aria-label={FILM_WORDS.place}
            aria-valuetext={FILM_WORDS.placeOf(said, total)}
            className={rangeClasses}
            onFocus={() => setSaid(at)}
            onKeyDown={onSeekKey}
            onChange={(event) => go(Number(event.target.value))}
          />
          {pointed !== null && !failed && (
            <span aria-hidden="true" className="pointer-events-none absolute inset-x-2 bottom-full">
              <span
                className="absolute bottom-0 -translate-x-1/2 rounded-md bg-black px-2 py-0.5 text-xs font-bold text-white tabular-nums"
                style={{ left: `${pointed * 100}%` }}
              >
                {clock(pointed * total)}
              </span>
            </span>
          )}
        </div>
        {/* On a phone the times stand at the two ends of the line; with more room, beside the buttons */}
        <div aria-hidden="true" className="-mt-2 flex justify-between px-2 text-xs font-bold text-muted tabular-nums @lg:hidden">
          <span>{clock(at)}</span>
          <span>{clock(total)}</span>
        </div>
        <div className="flex flex-wrap items-center justify-between">
          <div className="flex items-center">
            <Control
              ref={playButton}
              disabled={failed}
              label={playing ? FILM_WORDS.pause : ended ? FILM_WORDS.again : FILM_WORDS.play}
              onClick={() => (kept === null ? toggle() : start(kept))}
            >
              {playing ? <FaPause className="size-5" /> : ended ? <FaArrowRotateLeft className="size-5" /> : <FaPlay className="size-5" />}
            </Control>
            <Control disabled={failed} label={FILM_WORDS.back} onClick={() => go(at - 10)}>
              <Jump />
            </Control>
            <Control disabled={failed} label={FILM_WORDS.forward} onClick={() => go(at + 10)}>
              <Jump forward />
            </Control>
            <span aria-hidden="true" className="ml-2 hidden text-sm font-bold tabular-nums @lg:inline">
              {clock(at)} <span className="font-normal text-muted">/ {clock(total)}</span>
            </span>
          </div>
          <div className="flex items-center">
            {/* The buttons of a phone change its volume */}
            {!isTouch && (
              <>
                <Control
                  disabled={failed}
                  label={muted ? FILM_WORDS.unmute : FILM_WORDS.mute}
                  onClick={() => {
                    if (video.current) {
                      video.current.muted = !muted;
                    }
                    setMuted(!muted);
                  }}
                >
                  {muted || volume === 0 ? <FaVolumeXmark className="size-5" /> : <FaVolumeHigh className="size-5" />}
                </Control>
                <div className="relative h-11 w-20 max-[22rem]:hidden">
                  <Line part={muted ? 0 : volume} />
                  <input
                    type="range"
                    dir="ltr"
                    min={0}
                    max={100}
                    step={5}
                    value={muted ? 0 : Math.round(volume * 100)}
                    disabled={failed}
                    aria-label={FILM_WORDS.volume}
                    aria-valuetext={`${muted ? 0 : Math.round(volume * 100)} %`}
                    className={rangeClasses}
                    onChange={(event) => {
                      const next = Number(event.target.value) / 100;
                      if (video.current) {
                        video.current.volume = next;
                        video.current.muted = false;
                      }
                      setVolume(next);
                      setMuted(false);
                    }}
                  />
                </div>
              </>
            )}
            <Listbox
              value={speed}
              disabled={failed}
              onChange={(next: number) => {
                if (video.current) {
                  video.current.playbackRate = next;
                }
                setSpeed(next);
              }}
            >
              <div className="relative">
                <ListboxButton
                  aria-label={`${FILM_WORDS.speed}: ${speed}×`}
                  title={FILM_WORDS.speed}
                  className={cn(controlClasses, 'px-1.5 text-sm')}
                >
                  {speed}×
                </ListboxButton>
                {/* In its place and not in a portal: only what is inside the figure shows in full screen */}
                <ListboxOptions
                  modal={false}
                  className="absolute right-0 bottom-full z-50 mb-1 w-32 rounded-xl border border-border bg-surface-elevated p-1 text-primary shadow-2xl focus:outline-none"
                >
                  {SPEEDS.map((one) => (
                    <ListboxOption
                      key={one}
                      value={one}
                      className={cn(
                        'flex h-11 cursor-pointer items-center justify-between rounded-lg px-3 text-sm font-medium tabular-nums md:h-9',
                        activeEntryClasses,
                      )}
                    >
                      {one === 1 ? FILM_WORDS.normalSpeed : `${one}×`}
                      {one === speed && <FaCheck aria-hidden="true" />}
                    </ListboxOption>
                  ))}
                </ListboxOptions>
              </div>
            </Listbox>
            <Control label={isFull ? FILM_WORDS.leaveFull : FILM_WORDS.full} disabled={failed} onClick={toggleFull}>
              {isFull ? <FaCompress className="size-5" /> : <FaExpand className="size-5" />}
            </Control>
          </div>
        </div>
      </div>
    </figure>
  );
}
