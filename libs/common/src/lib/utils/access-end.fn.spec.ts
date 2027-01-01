import { accessEndInWords, addDays, dayIn, endOfDayIso } from './access-end.fn';

describe('the end of an access (#1452)', () => {
  // The cases of AccessLengthTest, so the server and the client give the same instant
  it.each([
    ['2027-01-28', 'Europe/Brussels', '2027-01-28T22:59:59.000Z'],
    ['2027-03-27', 'Europe/Brussels', '2027-03-27T22:59:59.000Z'],
    // The clocks change in the night of these days
    ['2027-03-28', 'Europe/Brussels', '2027-03-28T21:59:59.000Z'],
    ['2027-10-31', 'Europe/Brussels', '2027-10-31T22:59:59.000Z'],
    // The next midnight does not exist in Beirut, and comes twice in Havana: the first one ends the day
    ['2027-03-27', 'Asia/Beirut', '2027-03-27T21:59:59.000Z'],
    ['2027-11-06', 'America/Havana', '2027-11-07T03:59:59.000Z'],
    ['2028-02-29', 'UTC', '2028-02-29T23:59:59.000Z'],
  ])('the last second of %s in %s', (date, zone, iso) => {
    expect(endOfDayIso(date, zone)).toBe(iso);
    expect(dayIn(iso, zone)).toBe(date);
  });

  it('has no end for a text that is no day', () => {
    for (const text of ['', '2027-13-01', '28 January', '2027-1-2']) {
      expect(endOfDayIso(text, 'UTC')).toBeNull();
    }
  });

  it('counts the days of the calendar', () => {
    expect(addDays('2027-01-03', 5)).toBe('2027-01-08');
    expect(addDays('2028-02-28', 1)).toBe('2028-02-29');
    expect(addDays('2027-12-31', 365)).toBe('2028-12-30');
  });

  it('says the day alone when the reader has the whole of it, else the time, and the year when it is another one', () => {
    const now = new Date('2027-01-21T10:00:00Z');

    expect(accessEndInWords('2027-01-28T22:59:59Z', 'Europe/Brussels', now)).toBe('28 January');
    expect(accessEndInWords('2027-01-28T22:59:59Z', 'Asia/Tokyo', now)).toBe('29 January, 07:59');
    expect(accessEndInWords('2028-01-28T22:59:59Z', 'Europe/Brussels', now)).toBe('28 January 2028');
    // The year of the reader, not of UTC
    expect(accessEndInWords('2027-12-31T22:59:59Z', 'Europe/Brussels', new Date('2026-12-31T23:30:00Z'))).toBe('31 December');
  });

  // The tests run in UTC, so a fixed "UTC" would pass everywhere else. An account without a zone has the one of its browser
  it.each([
    ['America/New_York', '2027-01-29T04:59:59.000Z'],
    ['Pacific/Auckland', '2027-01-28T10:59:59.000Z'],
  ])('takes the zone of the browser %s when the account has none', (zone, iso) => {
    vi.stubEnv('TZ', zone);
    try {
      for (const none of [null, undefined, 'Not/AZone']) {
        expect(endOfDayIso('2027-01-28', none)).toBe(iso);
        expect(dayIn(iso, none)).toBe('2027-01-28');
        expect(accessEndInWords(iso, none, new Date('2027-01-21T10:00:00Z'))).toBe('28 January');
      }
      // The zone of the account wins
      expect(endOfDayIso('2027-01-28', 'UTC')).toBe('2027-01-28T23:59:59.000Z');
    } finally {
      vi.unstubAllEnvs();
    }
  });
});
