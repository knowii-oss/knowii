import type { Author } from '@knowii/common';

/** What did not work after a cohort was made (#2064): the words of the server, and the people who have no place yet */
export interface Unfinished {
  messages: string[];
  people: Author[];
}

// From the form to the page of the draft, in the memory of this page load only: names of people stay out of the storage of the browser
const unfinished = new Map<string, Unfinished>();

export const keepUnfinished = (cohortCuid: string, what: Unfinished): void => void unfinished.set(cohortCuid, what);
export const unfinishedOf = (cohortCuid: string): Unfinished | null => unfinished.get(cohortCuid) ?? null;
export const forgetUnfinished = (cohortCuid: string): void => void unfinished.delete(cohortCuid);
