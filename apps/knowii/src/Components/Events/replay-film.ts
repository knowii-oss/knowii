import type { EventReplay } from '@knowii/common';
import { bytesInWords, isolate, toDate } from '@knowii/common';
import { filmLength, spoken } from '@/Components/Video/film-words';
import { EVENT_WORDS } from './event-words';

type Team = NonNullable<EventReplay['team']>;

type InWords = 'state' | 'reason' | 'progress' | 'is_recorded' | 'is_made_again' | 'can_try_again';

/** "1 h 2 min, 412 MB", for a stored film */
export const sizeInWords = (film: NonNullable<Team['film']>): string =>
  [film.duration_ms === null ? null : filmLength(film.duration_ms), bytesInWords(film.size_bytes)].filter(Boolean).join(', ');

// Whether the time of somebody who did not agree is over (#1941)
export const isDue = (request: { due_at: Date | string }): boolean => toDate(request.due_at).getTime() <= Date.now();

/**
 * The name of somebody who is in the replay or asks about it. Two of them can have the same one, and nothing puts the wrong person back: the
 * username tells them apart
 */
export const nameIn = (team: Team, one: { name: string | null; username: string | null }): string =>
  [...(team.people ?? []), ...(team.next?.people ?? []), ...(team.requests ?? [])].some(
    (other) => other.username !== one.username && other.name === one.name,
  )
    ? `${one.name ?? ''} (@${one.username ?? ''})`
    : (one.name ?? '');

// The film of this page: the first one. A newer one (NextReplay) comes after it, and is asked for in its own block. What stands beside it reads
// its place, or plays it from a place. FilmPlayer follows its element
const filmOfPage = (block: ParentNode = document) => block.querySelector<HTMLVideoElement>('figure video');
export const placeOfFilm = (): number => Math.floor(filmOfPage()?.currentTime ?? 0);
export const playFilmFrom = (seconds: number, block?: ParentNode): void => {
  const film = filmOfPage(block);
  if (film !== null) {
    film.currentTime = seconds;
    film.scrollIntoView({ block: 'nearest' });
    void film.play().catch(() => undefined);
  }
};

const WORDS = EVENT_WORDS.replayFilmStates;

/**
 * What happens with the film of a recording (#1940), for the people who run the event: what happens now, then that the recording is safe
 * when something does not work. Null: there is nothing to say about a film
 *
 * @param until The last day of the recording in words. Null: nobody knows it
 */
export function filmInWords(team: Pick<Team, InWords>, until: string | null): string | null {
  const isKept = until === null ? null : WORDS.isSafe(until);
  const failed = team.is_made_again ? WORDS.failedAgain : WORDS.failed;
  const goesOn = (what: string) => [what, WORDS.again, isKept].filter((sentence) => sentence !== null).join(' ');
  switch (team.state) {
    case null:
      if (team.is_recorded) {
        return `${WORDS.recorded} ${WORDS.noWait}`;
      }
      return team.reason === 'empty' ? WORDS.empty : team.reason === 'not_recorded' ? WORDS.notRecorded : null;
    case 'uploading':
      return WORDS.uploading;
    case 'waiting':
      switch (team.reason) {
        case 'broken':
          return goesOn(WORDS.notYet);
        case 'no_space':
          return goesOn(WORDS.noSpace);
        case 'no_answer':
        case 'no_place':
          return goesOn(WORDS.noAnswer);
        default:
          return `${team.reason === 'incomplete' ? WORDS.onceMore : WORDS.waiting} ${WORDS.noWait}`;
      }
    case 'making':
      if (team.progress !== 100) {
        // Without the film maker nobody makes it
        return team.reason === 'no_answer' ? goesOn(WORDS.noAnswer) : `${WORDS.making(team.progress ?? 0)} ${WORDS.noWait}`;
      }
      return team.reason === null ? WORDS.made : goesOn(team.reason === 'no_space' ? WORDS.madeNoSpace : WORDS.madeNoPlace);
    case 'failed':
      switch (team.reason) {
        case 'empty':
          return team.is_made_again ? WORDS.emptyAgain : WORDS.empty;
        case 'expired':
          return team.is_made_again ? WORDS.expiredAgain : WORDS.expired;
        case 'taken_out':
          return WORDS.takenOut;
        default:
          return until === null ? failed : `${failed} ${team.can_try_again ? WORDS.isSafeToTry(until) : WORDS.isSafe(until)}`;
      }
    default:
      return null;
  }
}

/**
 * "23 January": the last day that is over before this moment, in the zone of the reader. The files can go in the first minute of the day
 * after it. Null: that moment is today, so there is no whole day left to promise
 */
export function lastWholeDay(until: Date, zone: string | null, now: Date = new Date()): string | null {
  const parts = new Intl.DateTimeFormat('en-GB', {
    year: 'numeric',
    month: 'numeric',
    day: 'numeric',
    ...(zone === null ? {} : { timeZone: zone }),
  });
  const dayOf = (moment: Date): number => {
    const part = (type: 'year' | 'month' | 'day') => Number(parts.formatToParts(moment).find((one) => one.type === type)?.value);
    return Date.UTC(part('year'), part('month') - 1, part('day'));
  };
  // The days of the calendar, and no hours: a day of the summer time has 23 or 25
  const last = dayOf(until) - 86_400_000;
  return last < dayOf(now) ? null : new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', timeZone: 'UTC' }).format(last);
}

/**
 * "31 December 2026", in the zone of the reader
 */
export function dayInWords(date: Date | string, zone: string | null): string {
  return new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
    ...(zone === null ? {} : { timeZone: zone }),
  }).format(toDate(date));
}

/**
 * With more people, the line has the first names and how many more there are
 */
export const NAMES_IN_A_LINE = 6;

/**
 * Who is in the film (#1941), for the people who run the event: they read it before they publish. Null: nobody knows it
 */
export function peopleInWords(people: Team['people'], inFilm = EVENT_WORDS.replayPeople): string | null {
  if (people === null || people.length === 0) {
    return null;
  }
  const names = people.flatMap(({ name }) => (name === null ? [] : [isolate(name)]));
  const gone = people.length - names.length;
  const shown = people.length > NAMES_IN_A_LINE ? names.slice(0, NAMES_IN_A_LINE - 1) : names;
  const rest = people.length - shown.length;
  const others = rest === 0 ? [] : [rest === gone ? EVENT_WORDS.replayPeopleGone(gone) : EVENT_WORDS.replayPeopleMore(rest)];
  return inFilm(new Intl.ListFormat('en').format([...shown, ...others]));
}

/**
 * From this time on, or from this part of the film on, the team reads that something is missing
 */
const MISSING_MS = 10_000;
const MISSING_PART = 0.02;

/**
 * "about 3 minutes": the time in which a voice or a picture is not in the film. Null: too short for a person to notice
 */
export function missingInWords(missingMs: number | null, filmMs: number | null): string | null {
  if (missingMs === null || (missingMs < MISSING_MS && missingMs <= (filmMs ?? Infinity) * MISSING_PART)) {
    return null;
  }
  const seconds = Math.max(1, Math.round(missingMs / 1000));
  return EVENT_WORDS.replayMissing(spoken(seconds < 60 ? seconds : Math.round(missingMs / 60_000) * 60));
}
