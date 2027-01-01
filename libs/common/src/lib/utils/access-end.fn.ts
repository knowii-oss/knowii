import type { DateInput } from './time-zone.fn';
import { browserTimeZone, instantToZonedDateTime, isKnownTimeZone, toDate, zonedDateTimeToIso } from './time-zone.fn';

/**
 * The end of an access (#1452): the last second of a day, in the zone of the person who chooses it.
 * WARNING: aligned with AccessLength.php
 */
const zoneOr = (zone: string | null | undefined): string => (isKnownTimeZone(zone) ? zone : (browserTimeZone() ?? 'UTC'));

/** "2027-01-03" and 5 give "2027-01-08" */
export function addDays(date: string, days: number): string {
  const at = new Date(`${date}T00:00:00Z`);
  at.setUTCDate(at.getUTCDate() + days);
  return at.toISOString().slice(0, 10);
}

/**
 * The last second of a day in a zone: one second before the first instant of the next day, so a change of the clocks at
 * midnight gives the right instant. Null for a text that is no day.
 */
export function endOfDayIso(date: string, zone: string | null | undefined): string | null {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || Number.isNaN(Date.parse(`${date}T00:00:00Z`))) {
    return null;
  }
  const next = addDays(date, 1);
  let start = zonedDateTimeToIso(next, '00:00', zoneOr(zone));
  if (start.kind === 'skipped') {
    start = zonedDateTimeToIso(next, start.after, zoneOr(zone));
  }
  const iso = start.kind === 'instant' ? start.iso : start.kind === 'twice' ? start.summer.iso : null;
  return iso === null ? null : new Date(Date.parse(iso) - 1000).toISOString();
}

/** The day of an instant in the zone of the reader: "2027-01-03" */
export function dayIn(at: DateInput, zone: string | null | undefined): string {
  return instantToZonedDateTime(at, zoneOr(zone))?.date ?? '';
}

/**
 * The day of a coming moment for the reader: "28 January". The year follows when it is not the current one
 */
export function comingDayInWords(at: DateInput, zone: string | null | undefined, now: Date = new Date()): string {
  const timeZone = zoneOr(zone);
  const year = dayIn(at, timeZone).slice(0, 4) === dayIn(now, timeZone).slice(0, 4) ? {} : ({ year: 'numeric' } as const);
  return new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', ...year, timeZone }).format(toDate(at));
}

/**
 * An end in words, after "until" or "on": "28 January" when it is the end of a day for the reader, else "29 January, 07:59".
 * The year follows when it is not the current one of the reader.
 */
export function accessEndInWords(at: DateInput, zone: string | null | undefined, now: Date = new Date()): string {
  const end = toDate(at);
  const timeZone = zoneOr(zone);
  const words = comingDayInWords(end, timeZone, now);
  const isEndOfDay = dayIn(new Date(end.getTime() + 60_000), timeZone) !== dayIn(end, timeZone);
  return isEndOfDay ? words : `${words}, ${instantToZonedDateTime(end, timeZone)?.time ?? ''}`;
}
