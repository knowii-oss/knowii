import type { Cohort, CohortSeat, UserCohort } from '@knowii/common';
import { userProgramOf } from './programs';

export const day = new Date('2026-12-20T10:00:00Z');
const nothing = { kept_by: null, entered_at: null, notice_at: null, notice_version: null, refusal: null } as const;
export const lines = ['The hosts', 'They do not see', 'The people', 'It ends', 'When you leave', 'The days'].map((subject) => ({
  subject,
  text: 'and more.',
}));
// A cohort that runs, as a person gets it who can enter it
export const cohortOf = (changes: Partial<Cohort> = {}, mine: Partial<CohortSeat> = { can_enter: true }): UserCohort => ({
  ...{ cuid: 'h1', slug: 'january', title: 'January 2027', created_at: day, updated_at: day, time_zone: 'Europe/Brussels' },
  ...{ starts_on: '2027-01-04', ends_on: '2027-02-14', entry_until: null, phase: 'running', places: 2, places_left: 1, weeks: 6 },
  week: { number: 3, of: 6, starts_on: '2027-01-18', ends_on: '2027-01-24' },
  hosts: [{ cuid: 'u9', name: 'Lise', username: 'lise' }],
  notice: { version: 1, key: 'k1', title: 'Who sees what you do', lines },
  program: userProgramOf(),
  community: { cuid: 'c1', name: 'Tests', slug: 'tests' },
  ...changes,
  mine: { state: 'none', can_enter: false, ...nothing, ...mine },
});
