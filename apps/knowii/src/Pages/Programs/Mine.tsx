import { useCallback, useState } from 'react';
import type { Community, Paginated, UserCohort, UserProgram } from '@knowii/common';
import { DASHBOARD_URL, knowiiApiClient, PROGRAMS_URL, USER_PROGRAMS_PER_PAGE, useAppData } from '@knowii/common';
import { Link, router } from '@inertiajs/react';
import { FaArrowRight, FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { cohortOfProgram } from '@/Components/Programs/CohortCards';
import { countOf, PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { loadShownAgain } from '@/Components/ShownAgain/load-shown-again';
import { useReloadAtFocus } from '@/Components/ShownAgain/use-reload-at-focus';
import { UserProgramCard } from '@/Components/Programs/UserProgramCard';
import { Collapsible, EmptyState, LinkButton, LoadMoreButton, PageHeading, useFocusAfterRender } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';

type CommunityWithPrograms = Pick<Community, 'cuid' | 'name' | 'slug'> & { programs_count: number };

interface Props {
  // WARNING: aligned with MyProgramsController::index
  // The first 20: the ones that run, then the completed ones
  programs: Paginated<UserProgram>;
  // The cohort of each program that the person does with others (#2063)
  cohorts?: UserCohort[];
  // The account is in more than one community: each card names the community of its program
  showCommunity: boolean;
  // The communities of the person that have a program for them. Empty for a person who started one
  communities: CommunityWithPrograms[];
}

const QUIET = { onHttpException: () => false, onNetworkError: () => false };
const RELOADS = ['programs', 'communities', 'cohorts'];
const isCompleted = (program: UserProgram) => program.is_here && program.completed_at !== null;

/**
 * "Your programs" (#1868, design 6.4): what the person started, in every community, and one press to go on
 */
export default function MyProgramsPage({ programs: loaded, cohorts = [], showCommunity, communities }: Props) {
  const { programs, hasMore, loading, loadMore, status } = useProgramPages(loaded);
  const running = programs.filter((program) => !isCompleted(program));
  const completed = programs.filter(isCompleted);
  const firstOpen = running.find((program) => program.is_here && program.next !== null);
  const list = (shown: UserProgram[], name: string) => (
    <ul aria-label={name} className="flex flex-col gap-4">
      {shown.map((program) => (
        <li key={program.cuid} data-program-row={program.cuid}>
          <UserProgramCard
            program={program}
            reloads={RELOADS}
            showCommunity={showCommunity}
            isFirst={program === firstOpen}
            cohort={cohortOfProgram(cohorts, program.cuid)}
          />
        </li>
      ))}
    </ul>
  );
  // Under the list that goes on: the completed programs come last
  const more = hasMore && (
    <LoadMoreButton onClick={loadMore} loading={loading}>
      {PROGRAM_WORDS.loadMore}
    </LoadMoreButton>
  );
  return (
    <AppLayout
      contentWidth="form"
      browserPageTitle={PAGE_NAMES.programs}
      breadcrumbItems={[{ label: PAGE_NAMES.programs, icon: <FaRoute aria-hidden="true" /> }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <div className="flex max-w-3xl flex-col gap-6">
        <PageHeading>{PAGE_NAMES.programs}</PageHeading>
        {programs.length === 0 && <NoneStarted communities={communities} />}
        {running.length > 0 && list(running, PAGE_NAMES.programs)}
        {completed.length === 0 && more}
        {completed.length > 0 && (
          <Collapsible
            title={hasMore ? PROGRAM_WORDS.completedPrograms() : PROGRAM_WORDS.completedPrograms(completed.length)}
            defaultOpen={running.length === 0}
          >
            <div className="flex flex-col gap-4">
              {list(completed, PROGRAM_WORDS.completedList)}
              {more}
            </div>
          </Collapsible>
        )}
        <p role="status" className="sr-only">
          {status}
        </p>
      </div>
    </AppLayout>
  );
}

/**
 * The first page of the server with the ones that the person loaded after it. When the page loads its programs again (a mark, a
 * program that the person left), the list starts again
 */
function useProgramPages(first: Paginated<UserProgram>) {
  const { showToast } = useAppData();
  const focusAfterRender = useFocusAfterRender();
  const [loading, setLoading] = useState(false);
  const fresh = { first, items: first.items, nextOffset: first.pagination.nextOffset, status: '' };
  const [kept, setKept] = useState(fresh);
  const pages = kept.first === first ? kept : fresh;
  // The managers can take a program back while the page is open: the list has no live updates. A list with more pages reads them all
  // again and keeps its length
  useReloadAtFocus(
    useCallback(() => {
      // Its answer comes after the rows of now, and would put them back
      if (loading) {
        return;
      }
      if (pages.items === first.items) {
        router.reload({ only: RELOADS, ...QUIET });
        return;
      }
      void loadShownAgain((limit, offset) => knowiiApiClient.users.programs.list(offset, limit), pages, USER_PROGRAMS_PER_PAGE).then(
        (loaded) => {
          if (loaded !== null) {
            setKept((current) => (current === pages ? { first, items: loaded.items, nextOffset: loaded.nextOffset, status: '' } : current));
          }
        },
      );
    }, [pages, first, loading]),
  );
  const loadMore = async () => {
    if (pages.nextOffset === null || loading) {
      return;
    }
    setLoading(true);
    const pressed = document.activeElement;
    const result = await knowiiApiClient.users.programs.list(pages.nextOffset);
    setLoading(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    // A program can move between two pages when the person uses another tab
    const added = result.data.items.filter((program) => !pages.items.some((shown) => shown.cuid === program.cuid));
    setKept({
      first,
      items: [...pages.items, ...added],
      nextOffset: result.data.pagination.nextOffset,
      status: PROGRAM_WORDS.loaded(added.length),
    });
    const cuid = added[0]?.cuid;
    if (cuid !== undefined && document.activeElement === pressed) {
      // The button can go with the last page. "Completed" can be closed: its title then gets the focus
      focusAfterRender(() => {
        const row = [...document.querySelectorAll<HTMLElement>('[data-program-row]')].find((one) => one.dataset['programRow'] === cuid);
        return row?.closest('details:not([open])')?.querySelector<HTMLElement>('summary') ?? row?.querySelector<HTMLElement>('a, button');
      });
    }
  };
  return { programs: pages.items, hasMore: pages.nextOffset !== null, loading, loadMore: () => void loadMore(), status: pages.status };
}

/**
 * A person who started nothing: what a program is, and where theirs are
 */
function NoneStarted({ communities }: { communities: CommunityWithPrograms[] }) {
  const only = communities.length === 1 ? communities[0] : undefined;
  return (
    <>
      <EmptyState
        icon={<FaRoute />}
        title={PROGRAM_WORDS.noneStartedTitle}
        description={communities.length === 0 ? PROGRAM_WORDS.noneStartedNoWhere : PROGRAM_WORDS.noneStarted}
        action={
          communities.length < 2 && (
            <LinkButton
              href={only ? route(PROGRAMS_URL, { communitySlug: only.slug }) : route(DASHBOARD_URL)}
              className="h-auto min-h-11 py-2 whitespace-normal"
            >
              {only ? PROGRAM_WORDS.seeProgramsOf(only.name) : PROGRAM_WORDS.seeCommunities}
            </LinkButton>
          )
        }
      />
      {communities.length > 1 && (
        <section aria-labelledby="with-programs" className="flex flex-col gap-3">
          <h2 id="with-programs" className="text-lg font-extrabold md:text-lg">
            {PROGRAM_WORDS.communitiesWithPrograms}
          </h2>
          <ul className="overflow-hidden rounded-xl border border-border bg-surface">
            {communities.map(({ cuid, name, slug, programs_count: count }) => (
              <li key={cuid} className="border-b border-border last:border-b-0">
                <Link
                  href={route(PROGRAMS_URL, { communitySlug: slug })}
                  className="flex min-h-14 items-center gap-4 px-4 py-3 hover:bg-overlay/5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
                >
                  <span dir="auto" className="min-w-0 grow font-bold wrap-break-word">
                    {name}
                  </span>
                  <span className="shrink-0 text-sm text-muted">{countOf(count, 'program')}</span>
                  <FaArrowRight aria-hidden="true" className="size-3.5 shrink-0 text-muted" />
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}
    </>
  );
}
