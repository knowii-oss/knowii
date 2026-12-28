/**
 * "24:10", "1:02:00"
 */
export function clock(seconds: number): string {
  const all = Math.max(0, Math.floor(seconds));
  const [hours, minutes, rest] = [Math.floor(all / 3600), Math.floor((all % 3600) / 60), all % 60];
  const two = (value: number) => String(value).padStart(2, '0');
  return hours > 0 ? `${hours}:${two(minutes)}:${two(rest)}` : `${minutes}:${two(rest)}`;
}

/**
 * "24 minutes 10 seconds", for a screen reader
 */
export function spoken(seconds: number): string {
  const all = Math.max(0, Math.floor(seconds));
  const parts = [
    [Math.floor(all / 3600), 'hour'],
    [Math.floor((all % 3600) / 60), 'minute'],
    [all % 60, 'second'],
  ] as const;
  const words = parts.filter(([count]) => count > 0).map(([count, unit]) => `${count} ${unit}${count === 1 ? '' : 's'}`);
  return words.length === 0 ? 'the start' : words.join(' ');
}

/**
 * "1 h 2 min"
 */
export function filmLength(ms: number): string {
  const minutes = Math.max(1, Math.round(ms / 60_000));
  return minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h${minutes % 60 === 0 ? '' : ` ${minutes % 60} min`}`;
}

/**
 * The words of the player of a stored film (#1937)
 */
export const FILM_WORDS = {
  film: 'Film',
  loading: 'The film loads',
  slow: 'This takes longer than normal. Check your connection.',
  normalSpeed: 'Normal',
  goOn: (seconds: number) => `Go on at ${clock(seconds)}`,
  fromStart: 'Start from the beginning',
  play: 'Play',
  pause: 'Pause',
  again: 'Play again',
  back: 'Back 10 seconds',
  forward: 'Forward 10 seconds',
  place: 'Place in the film',
  placeOf: (at: number, total: number) => `${spoken(at)} of ${spoken(total)}`,
  speed: 'Speed',
  mute: 'Mute',
  unmute: 'Sound on',
  volume: 'Volume',
  full: 'Full screen',
  leaveFull: 'Leave full screen',
  failed: 'The film cannot be loaded.',
  failedHelp: 'Check your connection, then try again.',
  failedKept: (seconds: number) => `Your place is kept: ${clock(seconds)}.`,
  tryAgain: 'Try again',
} as const;
