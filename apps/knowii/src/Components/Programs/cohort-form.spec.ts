import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { cohortOf } from '@/test-utils/cohorts';
import { blankCohort, changedByOthers, changeDraft, errorsOf, fieldsOf, requestOf } from './cohort-form';
import { COHORT_HOST_WORDS } from './cohort-host-words';

const saturday = new Date('2027-01-02T10:00:00Z');
const blank = blankCohort('Europe/Brussels', saturday);

describe('the form of a cohort (#2064)', () => {
  it('starts with next Monday and six weeks, and each default follows the first day until the person writes another one', () => {
    expect(fieldsOf({}, blank)).toMatchObject({
      title: 'January 2027',
      starts_on: '2027-01-04',
      ends_on: '2027-02-14',
      entry_until: '2027-01-11',
    });
    // The day of today is the one in the zone of the person: there it is Monday already, so the first day is a week later
    expect(blankCohort('Pacific/Auckland', new Date('2027-01-03T12:00:00Z')).starts_on).toBe('2027-01-11');
    const march = changeDraft({}, blank, { starts_on: '2027-03-01' });
    expect(fieldsOf(march, blank)).toMatchObject({ title: 'March 2027', ends_on: '2027-04-11', entry_until: '2027-03-08' });
    expect(fieldsOf({ ...march, title: 'Spring', weeks: '1' }, blank)).toMatchObject({ title: 'Spring', ends_on: '2027-03-07' });
    // Back to how it was: nothing is changed, so nothing asks before the person leaves
    expect(changeDraft(march, blank, { starts_on: '2027-01-04' })).toEqual({});
  });

  it('sends each field of a new cohort, and of a stored one only what the person changed', () => {
    expect(requestOf({ places: '12' }, blank, true)).toEqual({
      ...{
        title: 'January 2027',
        starts_on: '2027-01-04',
        ends_on: '2027-02-14',
        time_zone: 'Europe/Brussels',
        places: 12,
        entry: 'named',
      },
    });
    // Forty days: a stored cohort that is no number of whole weeks keeps its length when it moves
    const stored = { ...cohortOf({ ends_on: '2027-02-12', places: 9, entry: 'door', entry_until: null }) };
    expect(requestOf({ starts_on: '2027-01-11' }, stored, false)).toEqual({ starts_on: '2027-01-11', ends_on: '2027-02-19' });
    expect(requestOf({ places: '' }, stored, false)).toEqual({ places: null });
  });

  it('says what it cannot send, and has no last day then', () => {
    const fields = fieldsOf({ title: ' ', weeks: '0', places: 'ten' }, blank);
    expect(fields.ends_on).toBeNull();
    expect(Object.keys(errorsOf(fields))).toEqual(['title', 'weeks', 'places']);
    expect(Object.keys(errorsOf(fieldsOf({ starts_on: '', title: 'A' }, blank)))).toEqual(['starts_on']);
    expect(errorsOf(fieldsOf({}, blank))).toEqual({});
    // Two years at most, as the server says
    expect(errorsOf(fieldsOf({ weeks: '104' }, blank))).toEqual({});
    expect(errorsOf(fieldsOf({ weeks: '105' }, blank))).toEqual({ weeks: 'Write a number of weeks, from 1 to 104.' });
  });

  it('tells what another person changed, with what it was', () => {
    const before = cohortOf({ entry: 'named' });
    expect(changedByOthers(before, { ...before, places: 9, people_count: 4 })).toEqual(['Places: 9. Before: 2.']);
  });
});

it('says how many people get a message, and what goes with a cohort, as it is', () => {
  const opens = (kept: number, entry: 'named' | 'door') =>
    COHORT_HOST_WORDS.openText(cohortOf({ kept_count: kept, people_count: 5, entry }));
  expect(opens(0, 'named')).toBe('You named nobody, so nobody gets a message.');
  expect(opens(1, 'named')).toBe('The person whom you named gets a message and an email now.');
  expect(opens(2, 'door')).toMatch(/^The 2 people whom you named get .* now\. Everybody who can start the program finds it/);
  expect(COHORT_HOST_WORDS.deleteText(0, 0)).toBe('Nobody is in it. Nobody gets a message.');
  expect(COHORT_HOST_WORDS.deleteText(1, 2)).toMatch(/^The 1 person in it can .* 2 kept places go too\. Nobody gets a message\.$/);
});

it('blames nobody in the words of a host, and says the words of the server for a space that they cannot open', () => {
  const words = readFileSync(join(import.meta.dirname, 'cohort-host-words.ts'), 'utf8').replace(/^\s*(\/\/|\/?\*).*$/gm, '');
  expect(words).not.toMatch(/\b(late|behind|missed|overdue|absent|failed|catch up)\b/i);
  expect(readFileSync(join(import.meta.dirname, '../../../../../app/Enums/KnowiiCohortRefusal.php'), 'utf8')).toContain(
    `self::Spaces => '${COHORT_HOST_WORDS.cannotLetIn}'`,
  );
});
