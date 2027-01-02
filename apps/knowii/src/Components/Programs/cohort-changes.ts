import type { Cohort } from '@knowii/common';
import { COHORT_WORDS } from './cohort-words';

const hostsOf = ({ hosts }: Cohort): string => [...hosts.map(({ cuid }) => cuid)].sort().join();

/**
 * What a person has to read again before the yes (#2063, design 5.2): what the key of the notice holds, between the notice that they read and
 * the one of now. The server says that it changed, with another key. This says what
 */
export function changesOf(read: Cohort, now: Cohort): { what: string; words: string }[] {
  if (read.notice === null || now.notice === null || read.notice.key === now.notice.key) {
    return [];
  }
  const changes = {
    days:
      (read.starts_on !== now.starts_on || read.ends_on !== now.ends_on) &&
      COHORT_WORDS.nowAndBefore('It is now', COHORT_WORDS.days(now), COHORT_WORDS.days(read)),
    zone: read.time_zone !== now.time_zone && COHORT_WORDS.zone(now.time_zone),
    hosts: hostsOf(read) !== hostsOf(now) && COHORT_WORDS.changedHosts(now.hosts, read.hosts),
    text: read.notice.version !== now.notice.version && COHORT_WORDS.changedText,
  };
  return Object.entries(changes).flatMap(([what, words]) => (words === false ? [] : [{ what, words }]));
}
