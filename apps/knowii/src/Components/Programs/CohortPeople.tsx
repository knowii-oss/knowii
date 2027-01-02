import type { Author, CohortPerson } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { ListRequest } from '@/Components/ShownAgain/load-shown-again';
import { Avatar, focusTargetClasses } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';
import { CohortList, LOADING_PEOPLE } from './CohortList';
import type { OfCohortProps } from './CohortNow';

/** The hosts, or the people in it: the names only, as the notice says */
export const NameList = ({ people }: { people: Author[] }) => (
  <ul className="flex flex-wrap gap-x-5 gap-y-2">
    {people.map(({ cuid, name, avatar_url: picture }) => (
      <li key={cuid} data-person={cuid} tabIndex={-1} className={`flex min-w-0 items-center gap-2 ${focusTargetClasses}`}>
        <Avatar name={name} imageUrl={picture ?? null} size="sm" />
        <span dir="auto" className="min-w-0 wrap-anywhere">
          {name}
        </span>
      </li>
    ))}
  </ul>
);

/** One list of the people of a cohort, each row with its person first */
export const peopleOf =
  ({ community, program, cohort }: OfCohortProps, state: 'in' | 'ended'): ListRequest<Author & Omit<CohortPerson, 'person'>> =>
  async (limit, offset) => {
    const result = await knowiiApiClient.communities.cohorts.people(community.cuid, program.cuid, cohort.cuid, state, limit, offset);
    return result.ok
      ? { ...result, data: { ...result.data, items: result.data.items.map(({ person, ...end }) => ({ ...person, ...end })) } }
      : result;
  };

/** The people who said yes, by name (#2063) */
export const CohortPeople = (of: OfCohortProps) => (
  <CohortList title={COHORT_WORDS.people} words={LOADING_PEOPLE} cohort={of.cohort} read={peopleOf(of, 'in')} nobody={COHORT_WORDS.inIt(0)}>
    {(people) => <NameList people={people} />}
  </CohortList>
);
