import { useId } from 'react';
import type { UserCohort } from '@knowii/common';
import { PROGRAM_COHORT_URL } from '@knowii/common';
import { Card, LinkButton } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';
import type { OfCohortProps } from './CohortNow';
import { CommunityLine } from './UserProgramCard';

export const keptPlacesOf = (cohorts: UserCohort[]): UserCohort[] => cohorts.filter(({ mine }) => mine.state === 'kept');

/** The cohort that the server chose for the card of a program that the person is in */
export const cohortOfProgram = (cohorts: UserCohort[], programCuid: string): UserCohort | undefined =>
  cohorts.find(({ mine, program }) => mine.state === 'in' && program.cuid === programCuid);

type CohortLinkProps = Pick<OfCohortProps, 'cohort'> & Record<'community' | 'program', { slug: string }> & { isMain: boolean };

/** The button of a card to the page of a cohort: what it is for a person who can enter it */
export const CohortLink = ({ community, program, cohort, isMain }: CohortLinkProps) => (
  <LinkButton
    href={route(PROGRAM_COHORT_URL, { communitySlug: community.slug, programSlug: program.slug, cohortSlug: cohort.slug })}
    size="lg"
    variant={isMain ? 'primary' : 'secondary'}
    className="w-full @md:w-auto"
  >
    <span>
      {cohort.mine.can_enter ? COHORT_WORDS.seeWhat : COHORT_WORDS.open}
      <span className="sr-only">{COHORT_WORDS.ofCohort(cohort.title)}</span>
    </span>
  </LinkButton>
);

/** On the home and on the dashboard (#2063, design 3.1): a card stays until the person answers or the cohort is over */
export function KeptPlaceCards({ cohorts, showCommunity = false }: { cohorts: UserCohort[]; showCommunity?: boolean }) {
  const id = useId();
  return keptPlacesOf(cohorts).map((cohort, at) => (
    <Card key={cohort.cuid} aria-labelledby={`${id}-${at}`} className="@container flex flex-col items-start gap-4 p-5">
      <div className="flex max-w-full min-w-0 flex-col gap-1">
        <h2 id={`${id}-${at}`} className="text-lg leading-tight font-extrabold wrap-anywhere">
          {COHORT_WORDS.keeps(cohort.mine.kept_by)}
        </h2>
        {showCommunity && <CommunityLine name={cohort.community.name} />}
        <p className="wrap-anywhere">
          <span dir="auto" className="font-bold">
            {cohort.title}
          </span>
          , {COHORT_WORDS.of(cohort.program.title)}
        </p>
        <p>{COHORT_WORDS.days(cohort)}</p>
      </div>
      <CohortLink community={cohort.community} program={cohort.program} cohort={cohort} isMain={at === 0} />
    </Card>
  ));
}

/** On the page of a program (#2063, design 3.1): a cohort that the person is not in, or not in first */
export function CohortOffer({ cohort, ...of }: CohortLinkProps) {
  const id = useId();
  const { mine, week, places, places_left: left, state } = cohort;
  const isKept = mine.state === 'kept';
  const facts = [
    COHORT_WORDS.hosts(cohort.hosts),
    ...(mine.state === 'in' ? [COHORT_WORDS.alsoIn] : mine.state === 'host' ? [COHORT_WORDS.youHost] : []),
    ...(state === undefined ? [] : [COHORT_WORDS.states[state], COHORT_WORDS.counts(cohort.people_count ?? 0, cohort.kept_count ?? 0)]),
    ...(mine.can_enter && !isKept && places !== null && left !== null ? [COHORT_WORDS.free(places, left)] : []),
    ...(mine.refusal?.reason === 'cohort_full' ? [mine.refusal.message] : []),
  ];
  return (
    <Card aria-labelledby={id} className="flex flex-col items-start gap-4 p-4 sm:p-5">
      <div className="flex max-w-full min-w-0 flex-col gap-1">
        {mine.can_enter && !isKept && <p className="text-muted">{COHORT_WORDS.together}</p>}
        <h2 id={id} className="text-lg leading-tight font-extrabold wrap-anywhere">
          {isKept ? COHORT_WORDS.keeps(mine.kept_by) : <span dir="auto">{cohort.title}</span>}
        </h2>
        {isKept && (
          <p dir="auto" className="font-bold wrap-anywhere">
            {cohort.title}
          </p>
        )}
        <p>
          {COHORT_WORDS.days(cohort)}
          {week !== null && `. ${COHORT_WORDS.week(week)} now`}
        </p>
        <p className="wrap-anywhere">{facts.join(' ')}</p>
      </div>
      {/* A full one has nothing more to say */}
      {(mine.can_enter || mine.state !== 'none' || state !== undefined) && <CohortLink cohort={cohort} {...of} />}
    </Card>
  );
}
