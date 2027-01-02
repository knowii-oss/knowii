import type { ReactNode } from 'react';
import { useEffect, useEffectEvent, useId, useRef, useState } from 'react';
import type { Author, Cohort } from '@knowii/common';
import { useAppData } from '@knowii/common';
import type { ListRequest, ShownList } from '@/Components/ShownAgain/load-shown-again';
import { loadShownAgain } from '@/Components/ShownAgain/load-shown-again';
import { focusTargetClasses, LoadError, LoadMoreButton, neighbourOf, Skeleton, useFocusAfterRender } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';
import { PROGRAM_WORDS } from './program-words';

const PER_PAGE = 20;

export interface CohortListProps<T extends Author> {
  title: string;
  titleAs?: 'h2' | 'h3';
  /** Beside the title */
  action?: ReactNode;
  words: { load: string; notLoaded: string };
  /** The list loads again when this cohort changes: each live change gives another one */
  cohort: Cohort;
  read: ListRequest<T>;
  /** The words of a list with nobody. Without them, such a list is not on the page */
  nobody?: string;
  /** The rows. Each one has the cuid of its person in `data-person`, and can have the focus. `remove` takes one out before the next load */
  children: (people: T[], remove: (cuid: string) => void) => ReactNode;
}

interface RowsProps<T extends Author> {
  people: T[];
  remove: (cuid: string) => void;
  children: CohortListProps<T>['children'];
}
// A component, so what a row does later can read what the list shows then
const Rows = <T extends Author>({ people, remove, children }: RowsProps<T>) => children(people, remove);

/** A list of people of a cohort (#2063). A change of another person shows in it, and the row with the focus gives it to the one after it */
export function CohortList<T extends Author>({
  title,
  titleAs: Title = 'h3',
  action,
  words,
  cohort,
  read,
  nobody,
  children,
}: CohortListProps<T>) {
  const id = useId();
  const { showToast } = useAppData();
  const focusAfterRender = useFocusAfterRender();
  const section = useRef<HTMLElement>(null);
  const now = useRef<ShownList<T>>({ items: [], nextOffset: 0 });
  const [shown, setShown] = useState<ShownList<T> | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [hasFailed, setHasFailed] = useState(false);
  const [status, setStatus] = useState('');
  const rowOf = (cuid: string | undefined) => section.current?.querySelector<HTMLElement>(`[data-person="${cuid ?? ''}"]`) ?? null;
  const show = (next: ShownList<T>) => {
    const row = section.current?.contains(document.activeElement) ? document.activeElement?.closest<HTMLElement>('[data-person]') : null;
    const had = row?.dataset['person'];
    if (had !== undefined && !next.items.some(({ cuid }) => cuid === had)) {
      const neighbour = neighbourOf(
        now.current.items.map(({ cuid }) => cuid),
        had,
      );
      focusAfterRender(() => rowOf(neighbour) ?? document.getElementById(id));
    }
    now.current = next;
    setShown(next);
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
  useEffect(() => void loadNow(), [cohort]);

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
      focusAfterRender(() => rowOf(added[0]?.cuid));
    }
  };

  const remove = (gone: string) =>
    show({ items: now.current.items.filter(({ cuid }) => cuid !== gone), nextOffset: now.current.nextOffset });
  const more = shown?.nextOffset ?? null;
  const isEmpty = shown?.items.length === 0;
  if (isEmpty && nobody === undefined) {
    return null;
  }
  return (
    <section ref={section} aria-labelledby={id} className="flex flex-col gap-2">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <Title id={id} tabIndex={-1} className={`font-bold ${Title === 'h2' ? 'text-xl' : ''} ${focusTargetClasses}`}>
          {title}
        </Title>
        {action}
      </div>
      {shown === null && !hasFailed && <Skeleton label={words.load} lines={1} avatar />}
      {shown === null && hasFailed && (
        <LoadError
          message={words.notLoaded}
          onRetry={() => {
            setIsLoading(true);
            void load();
          }}
          retrying={isLoading}
          focusAfterLoad={() => document.getElementById(id)}
        />
      )}
      {shown !== null &&
        (isEmpty ? (
          <p>{nobody}</p>
        ) : (
          <Rows people={shown.items} remove={remove}>
            {children}
          </Rows>
        ))}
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

export const LOADING_PEOPLE = { load: COHORT_WORDS.peopleLoad, notLoaded: COHORT_WORDS.peopleNotLoaded };
