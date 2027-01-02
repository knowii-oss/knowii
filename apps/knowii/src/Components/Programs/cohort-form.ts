import type { Cohort, CohortChanges, CohortEntry, CohortInput } from '@knowii/common';
import { MAX_DAYS_PER_COHORT } from '@knowii/common';
import { COHORT_HOST_WORDS } from './cohort-host-words';

/** What the fields of the form hold. A number is the text that the person typed */
export interface CohortFields {
  title: string;
  starts_on: string;
  weeks: string;
  time_zone: string;
  places: string;
  entry: CohortEntry;
  entry_until: string;
}

/** Only what the person changed. Each other field follows the stored cohort, also when another person changes it meanwhile */
export type CohortDraft = Partial<CohortFields>;

/** A cohort, or what a new one starts with. Without a title, its name follows the first day */
export type StoredCohort = Pick<Cohort, 'starts_on' | 'ends_on' | 'weeks' | 'time_zone' | 'places' | 'entry_until' | 'entry'> & {
  title: string | null;
};

export type CohortErrors = Partial<Record<keyof CohortFields | 'hosts', string | undefined>>;

export const MAX_WEEKS = Math.floor(MAX_DAYS_PER_COHORT / 7);
const WEEKS = 6;
// WARNING: aligned with CohortInputRules::DAYS_OF_ENTRY
const DAYS_OF_ENTRY = 7;
const DAY_MS = 86_400_000;

// A day has no hour: each count of days is in UTC, where no day is shorter than another one
const at = (day: string): number => (/^\d{4}-\d{2}-\d{2}$/.test(day) ? Date.parse(`${day}T00:00:00Z`) : Number.NaN);
const daysBetween = (from: string, to: string): number => Math.round((at(to) - at(from)) / DAY_MS);
const daysAfter = (day: string, days: number): string | null => {
  const then = new Date(at(day) + days * DAY_MS);
  return Number.isNaN(then.getTime()) ? null : then.toISOString().slice(0, 10);
};
const wholeNumber = (text: string): number | null => (/^\d{1,4}$/.test(text.trim()) ? Number(text) : null);
const MONTH = new Intl.DateTimeFormat('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' });

/** A new cohort: from next Monday, for six weeks, in the time zone of the person who makes it, for the people whom they name */
export function blankCohort(zone: string, now: Date = new Date()): StoredCohort {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
  const startsOn = daysAfter(today, (8 - new Date(at(today)).getUTCDay()) % 7 || 7) ?? today;
  return {
    title: null,
    starts_on: startsOn,
    ends_on: daysAfter(startsOn, WEEKS * 7 - 1) ?? startsOn,
    weeks: WEEKS,
    time_zone: zone,
    places: null,
    entry: 'named',
    entry_until: daysAfter(startsOn, DAYS_OF_ENTRY),
  };
}

/**
 * The form as the person sees it, with the last day. A new first day moves the last day and the end of the entry with it, and the number of
 * days stays until the person writes a number of weeks. Without a last day, the first day or the weeks are not right yet
 */
export function fieldsOf(draft: CohortDraft, stored: StoredCohort): CohortFields & { ends_on: string | null } {
  const startsOn = draft.starts_on ?? stored.starts_on;
  const weeks = draft.weeks === undefined ? null : wholeNumber(draft.weeks);
  const length =
    draft.weeks === undefined
      ? daysBetween(stored.starts_on, stored.ends_on)
      : weeks !== null && weeks >= 1 && weeks <= MAX_WEEKS
        ? weeks * 7 - 1
        : Number.NaN;
  const endsOn = daysAfter(startsOn, length);
  const until = stored.entry_until === null ? null : daysAfter(stored.entry_until, daysBetween(stored.starts_on, startsOn));
  return {
    title: draft.title ?? stored.title ?? (Number.isNaN(at(startsOn)) ? '' : MONTH.format(at(startsOn))),
    starts_on: startsOn,
    weeks: draft.weeks ?? String(stored.weeks),
    ends_on: endsOn,
    time_zone: draft.time_zone ?? stored.time_zone,
    places: draft.places ?? (stored.places === null ? '' : String(stored.places)),
    entry: draft.entry ?? stored.entry ?? 'named',
    entry_until: draft.entry_until ?? (until !== null && endsOn !== null && until > endsOn ? endsOn : (until ?? '')),
  };
}

/** One more change. A field that is as it was before is no change */
export function changeDraft(draft: CohortDraft, stored: StoredCohort, change: CohortDraft): CohortDraft {
  const next = { ...draft, ...change };
  for (const field of Object.keys(change) as (keyof CohortFields)[]) {
    const { [field]: mine, ...others } = next;
    if (fieldsOf(others, stored)[field] === mine) {
      delete next[field];
    }
  }
  return next;
}

/** What the form cannot send. The server checks everything else */
export function errorsOf(fields: ReturnType<typeof fieldsOf>): CohortErrors {
  const words = COHORT_HOST_WORDS.errors;
  const hasFirstDay = !Number.isNaN(at(fields.starts_on));
  return {
    ...(fields.title.trim() === '' ? { title: words.title } : {}),
    ...(hasFirstDay ? {} : { starts_on: words.firstDay }),
    ...(hasFirstDay && fields.ends_on === null ? { weeks: words.weeks(MAX_WEEKS) } : {}),
    ...(fields.places.trim() !== '' && wholeNumber(fields.places) === null ? { places: words.places } : {}),
  };
}

/** The request: each field of a new cohort, and for a stored one only what the person changed */
export function requestOf(draft: CohortDraft, stored: StoredCohort, isNew: boolean): CohortInput | CohortChanges {
  const { title, starts_on, ends_on, time_zone, places, entry, entry_until } = fieldsOf(draft, stored);
  const has = (...fields: (keyof CohortFields)[]) => isNew || fields.some((field) => draft[field] !== undefined);
  return {
    ...(has('title') ? { title } : {}),
    ...(has('starts_on') ? { starts_on } : {}),
    ...(has('starts_on', 'weeks') && ends_on !== null ? { ends_on } : {}),
    ...(has('time_zone') ? { time_zone } : {}),
    ...(has('places') ? { places: wholeNumber(places) } : {}),
    ...(has('entry') ? { entry } : {}),
    // Without the door, the server gives it its default
    ...(has('entry_until') && entry === 'door' ? { entry_until: entry_until === '' ? null : entry_until } : {}),
  };
}

/** What another person changed in the settings since this person opened the form, with what it was before */
export function changedByOthers(before: Cohort, now: Cohort): string[] {
  const was: Record<string, string> = COHORT_HOST_WORDS.facts(before);
  return Object.entries(COHORT_HOST_WORDS.facts(now)).flatMap(([what, is]) =>
    is === was[what] ? [] : [COHORT_HOST_WORDS.isNow(what, is, was[what] ?? '')],
  );
}
