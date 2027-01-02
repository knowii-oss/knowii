import AppLayout from '@/Layouts/AppLayout';
import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import CommunityBox, { NewCommunityBox } from '@/Components/Communities/CommunityBox';
import type { Community, CommunityVisibility, GettingStarted, NewSharedCommunity, UserCohort, UserProgram } from '@knowii/common';
import { MY_PROGRAMS_URL, COMMUNITY_URL, communityDescription, communityVisibilityOptions } from '@knowii/common';
import { useImmer } from 'use-immer';
import { useRoute } from 'ziggy-js';
import { cameFromHistory } from '@/history-moves';
import { GettingStartedCard } from '@/Components/Communities/GettingStartedCard';
import CreateCommunityDialog from '@/Components/Communities/CreateCommunityDialog';
import { StartCard } from '@/Components/Communities/StartCard';
import { FaSearch } from 'react-icons/fa';
import { Link } from '@inertiajs/react';
import { cohortOfProgram, KeptPlaceCards, keptPlacesOf } from '@/Components/Programs/CohortCards';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { useReloadAtFocus } from '@/Components/ShownAgain/use-reload-at-focus';
import { UserProgramCard } from '@/Components/Programs/UserProgramCard';
import { Button, CardGroup, EmptyState, PageHeading, Select, TextInput } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';

// With fewer communities, the list is short: the search and the filter only take room
const MIN_COMMUNITIES_TO_SEARCH = 12;
const NO_MATCH = 'No community matches';

const visibilityFilterOptions = communityVisibilityOptions.map((option) => ({
  value: option.visibility,
  label: option.name,
}));

interface Props {
  communities: Community[];
  /**
   * The account owns the most shared communities that one account can own here (ADR 0077): the words of the server. Null
   * while one more can be created
   */
  sharedCommunityLimit?: string | null;
  /**
   * What a new shared community is here, when nobody can choose it (#1910). Else there is no such prop
   */
  new_community?: NewSharedCommunity;
  /**
   * The "Getting started" card of the newest community that has one, open or finished by this page load, or null (#1398)
   */
  gettingStarted: GettingStarted | null;
  /**
   * The 3 programs of the last activity that the person did not complete (#1868)
   */
  programs: UserProgram[];
  /** The kept places of the person, and the cohort of each program that they do with others (#2063) */
  cohorts?: UserCohort[];
  showCommunity: boolean;
}

/**
 * The start page of a person: the way in for a new one, their communities, then the programs that they started (#1580). The
 * list comes from the server; a community that the person creates in the dialog joins it. No live channel adds the
 * communities of others.
 */
export default function DashboardPage(props: Props) {
  const route = useRoute();

  const handleCommunityCreated = (newCommunity: Community) => {
    setCommunities((draft) => {
      if (!draft.find((community) => community.cuid === newCommunity.cuid)) {
        draft.push(newCommunity);
        draft.sort((a, b) => a.name.localeCompare(b.name));
      }
    });
  };

  // The person can have made or joined a community, or done a step of "Getting started", since the tab kept this page
  useEffect(() => {
    if (cameFromHistory()) {
      router.reload({ only: ['communities', 'showCommunity', 'gettingStarted', 'programs', 'cohorts'] });
    }
  }, []);

  // The managers can take a program back while this page is open: it has no live updates
  useReloadAtFocus(
    useCallback(() => router.reload({ only: ['programs', 'cohorts'], onHttpException: () => false, onNetworkError: () => false }), []),
  );

  const [creatingCommunity, setCreatingCommunity] = useState(false);
  const [communities, setCommunities] = useImmer<Community[]>(props.communities);
  // A new list of the server wins over the one of this page
  const [listOfServer, setListOfServer] = useState(props.communities);
  if (listOfServer !== props.communities) {
    setListOfServer(props.communities);
    setCommunities(props.communities);
  }
  const [searchTerm, setSearchTerm] = useState('');
  const [visibilityFilter, setVisibilityFilter] = useState<CommunityVisibility | null>(null);

  const cohorts = props.cohorts ?? [];

  const openCreateCommunityModal = () => {
    setCreatingCommunity(true);
  };

  const closeCreateCommunityModal = () => {
    setCreatingCommunity(false);
  };

  const matching = communities.filter((community) => {
    const matchesSearch =
      community.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
      communityDescription(community).toLowerCase().includes(searchTerm.toLowerCase());
    const matchesVisibility = visibilityFilter ? community.visibility === visibilityFilter : true;
    return matchesSearch && matchesVisibility;
  });
  const isFiltered = searchTerm !== '' || visibilityFilter !== null;
  const hasNoMatch = communities.length > 0 && matching.length === 0;
  // No shared community yet: how to join one and how to start one come first (#1575)
  const isStarting = communities.every((community) => community.visibility === 'personal');

  const search = useRef<HTMLInputElement>(null);

  const clearFilters = () => {
    setSearchTerm('');
    setVisibilityFilter(null);
    // The button goes away with the filters
    search.current?.focus();
  };

  return (
    <>
      <AppLayout browserPageTitle={PAGE_NAMES.home}>
        <PageHeading className="mb-4 md:mb-6">{PAGE_NAMES.home}</PageHeading>
        <div className="mb-8 flex flex-col gap-4 empty:hidden">
          <KeptPlaceCards cohorts={cohorts} showCommunity={props.showCommunity} />
          <GettingStartedCard card={props.gettingStarted} />
          {isStarting && <StartCard onCreate={openCreateCommunityModal} />}
        </div>
        {communities.length > 0 && (
          <h2 className="mb-4 text-lg font-extrabold md:text-xl">
            {isStarting && communities.length === 1 ? 'Your personal community' : 'Your communities'}
          </h2>
        )}
        {communities.length >= MIN_COMMUNITIES_TO_SEARCH && (
          <>
            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-center md:justify-start">
              <TextInput
                ref={search}
                type="search"
                size="sm"
                icon={<FaSearch />}
                aria-label="Search communities"
                placeholder="Search communities…"
                value={searchTerm}
                onChange={(e) => setSearchTerm(e.target.value)}
                wrapperClassName="sm:grow md:max-w-xl"
              />
              <Select<CommunityVisibility>
                size="sm"
                aria-label="Filter by visibility"
                options={visibilityFilterOptions}
                value={visibilityFilter}
                onChange={setVisibilityFilter}
                placeholder="Filter by visibility"
                className="sm:w-52"
              />
              {isFiltered && !hasNoMatch && (
                <Button variant="secondary" size="sm" onClick={clearFilters} className="h-9">
                  Clear filters
                </Button>
              )}
            </div>
            <p role="status" className="sr-only">
              {hasNoMatch ? NO_MATCH : ''}
            </p>
          </>
        )}
        {hasNoMatch && (
          <EmptyState
            title={NO_MATCH}
            description="Change the search or the filter, or show all your communities."
            action={
              <Button variant="secondary" onClick={clearFilters}>
                Clear filters
              </Button>
            }
          />
        )}
        <CardGroup className="gap-2 md:gap-4">
          {matching.map((item) => (
            <li key={item.cuid}>
              <CommunityBox
                community={item}
                link={route(COMMUNITY_URL, {
                  communitySlug: item.slug,
                })}
                isDescribed={isStarting}
              />
            </li>
          ))}
          {!isStarting && !hasNoMatch && (
            <li>
              <NewCommunityBox onClick={openCreateCommunityModal} />
            </li>
          )}
        </CardGroup>
        {props.programs.length > 0 && (
          <section aria-labelledby="your-programs" className="mt-8 flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-1">
              <h2 id="your-programs" className="text-lg font-extrabold md:text-xl">
                {PAGE_NAMES.programs}
              </h2>
              <Link href={route(MY_PROGRAMS_URL)} className="touch-target text-sm underline underline-offset-2">
                {PROGRAM_WORDS.allYourPrograms}
              </Link>
            </div>
            <ul className="grid grid-cols-1 gap-4 lg:auto-cols-fr lg:grid-flow-col lg:grid-cols-none">
              {props.programs.map((program, at) => (
                <li key={program.cuid} className="grid min-w-0">
                  <UserProgramCard
                    program={program}
                    reloads={['programs']}
                    showCommunity={props.showCommunity}
                    isFirst={at === 0 && keptPlacesOf(cohorts).length === 0}
                    level={3}
                    cohort={cohortOfProgram(cohorts, program.cuid)}
                  />
                </li>
              ))}
            </ul>
          </section>
        )}
      </AppLayout>
      <CreateCommunityDialog
        visible={creatingCommunity}
        onHide={closeCreateCommunityModal}
        onCommunityCreated={handleCommunityCreated}
        sharedLimit={props.sharedCommunityLimit ?? null}
        // A person who has no community at all can make a personal one too
        sharedOnly={isStarting && communities.length > 0}
        newShared={props.new_community}
      />
    </>
  );
}
