import { Link } from '@inertiajs/react';
import type { Cohort } from '@knowii/common';
import { Collapsible, cn, textLinkClasses } from '@/Components/ui';
import { cohortHref } from './cohort-href';
import { COHORT_HOST_WORDS as WORDS } from './cohort-host-words';
import { COHORT_WORDS } from './cohort-words';
import type { OfCohortProps } from './CohortNow';

/** The cohorts that are over (#2064): closed at first. The server gives them to their hosts and to who manages the programs, and to nobody else */
export function CohortsOver({ cohorts, community, program }: Omit<OfCohortProps, 'cohort'> & { cohorts: Cohort[] }) {
  if (cohorts.length === 0) {
    return null;
  }
  return (
    <Collapsible className="bg-surface" title={WORDS.over(cohorts.length)}>
      <ul className="flex flex-col divide-y divide-border">
        {cohorts.map((cohort) => (
          <li key={cohort.cuid} className="flex flex-col items-start py-2 wrap-anywhere">
            <Link href={cohortHref(community, program, cohort)} className={cn(textLinkClasses, 'touch-target font-bold')}>
              <span dir="auto">{cohort.title}</span>
            </Link>
            <span className="text-sm text-muted">
              {COHORT_WORDS.days(cohort)}. {COHORT_WORDS.inIt(cohort.people_count ?? 0)}
            </span>
          </li>
        ))}
      </ul>
    </Collapsible>
  );
}
