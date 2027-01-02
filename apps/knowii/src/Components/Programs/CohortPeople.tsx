import type { Ref } from 'react';
import { useEffect, useEffectEvent, useId, useRef, useState } from 'react';
import type { ApiResult, Author, Paginated } from '@knowii/common';
import { knowiiApiClient, useAppData } from '@knowii/common';
import type { ShownList } from '@/Components/ShownAgain/load-shown-again';
import { loadShownAgain } from '@/Components/ShownAgain/load-shown-again';
import { Avatar, focusTargetClasses, LoadError, LoadMoreButton, Skeleton, useFocusAfterRender } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';
import type { OfCohortProps } from './CohortNow';
import { PROGRAM_WORDS } from './program-words';

const PER_PAGE = 20;
const NOBODY_YET: ShownList<Author> = { items: [], nextOffset: 0 };

/** The hosts, or the people in it: the names only, as the notice says */
export const NameList = ({ people, ref }: { people: Author[]; ref?: Ref<HTMLUListElement> }) => (
  <ul ref={ref} className="flex flex-wrap gap-x-5 gap-y-2">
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

/** The people who said yes, by name (#2063). It reads the list again when somebody came or left */
export function CohortPeople({ community, program, cohort, titleAs: Title = 'h3' }: OfCohortProps & { titleAs?: 'h2' | 'h3' }) {
  const id = useId();
  const { showToast } = useAppData();
  const focusAfterRender = useFocusAfterRender();
  const list = useRef<HTMLUListElement>(null);
  const now = useRef(NOBODY_YET);
  const [shown, setShown] = useState<ShownList<Author> | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [hasFailed, setHasFailed] = useState(false);
  const [status, setStatus] = useState('');
  const show = (next: ShownList<Author>) => {
    now.current = next;
    setShown(next);
  };
  const read = async (limit: number, offset: number): Promise<ApiResult<Paginated<Author>>> => {
    const result = await knowiiApiClient.communities.cohorts.people(community.cuid, program.cuid, cohort.cuid, 'in', limit, offset);
    return result.ok ? { ...result, data: { ...result.data, items: result.data.items.map(({ person }) => person) } } : result;
  };
  // As many as the person sees. An answer that does not come leaves the names of before
  const load = () =>
    loadShownAgain(read, now.current, PER_PAGE).then((loaded) => {
      setIsLoading(false);
      setHasFailed(loaded === null);
      if (loaded !== null) {
        show(loaded);
      }
    });
  const loadNow = useEffectEvent(load);
  useEffect(() => void loadNow(), [cohort.people_count]);

  const loadMore = async (offset: number) => {
    setIsLoading(true);
    const pressed = document.activeElement;
    const result = await read(PER_PAGE, offset);
    setIsLoading(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const before = now.current.items;
    const added = result.data.items.filter(({ cuid }) => !before.some((one) => one.cuid === cuid));
    show({ items: [...before, ...added], nextOffset: result.data.pagination.nextOffset });
    setStatus(PROGRAM_WORDS.loaded(added.length));
    if (document.activeElement === pressed) {
      focusAfterRender(() => list.current?.querySelector<HTMLElement>(`[data-person="${added[0]?.cuid ?? ''}"]`));
    }
  };

  const more = shown?.nextOffset ?? null;
  return (
    <section aria-labelledby={id} className="flex flex-col gap-2">
      <Title id={id} tabIndex={-1} className={`font-bold ${focusTargetClasses}`}>
        {COHORT_WORDS.people}
      </Title>
      {shown === null && !hasFailed && <Skeleton label={COHORT_WORDS.peopleLoad} lines={1} avatar />}
      {shown === null && hasFailed && (
        <LoadError
          message={COHORT_WORDS.peopleNotLoaded}
          onRetry={() => {
            setIsLoading(true);
            void load();
          }}
          retrying={isLoading}
          focusAfterLoad={() => document.getElementById(id)}
        />
      )}
      {shown !== null && (shown.items.length === 0 ? <p>{COHORT_WORDS.inIt(0)}</p> : <NameList ref={list} people={shown.items} />)}
      {more !== null && (
        <LoadMoreButton align="start" size="sm" onClick={() => void loadMore(more)} loading={isLoading}>
          {PROGRAM_WORDS.loadMore}
        </LoadMoreButton>
      )}
      <p role="status" className="sr-only">
        {status}
      </p>
    </section>
  );
}
