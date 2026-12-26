import AppLayout from '@/Layouts/AppLayout';
import { useCallback, useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import CommunityBox from '@/Components/Communities/CommunityBox';
import type { Community, CommunityVisibility, GettingStarted } from '@knowii/common';
import { COMMUNITY_URL, communityVisibilityOptions } from '@knowii/common';
import { useImmer } from 'use-immer';
import { useRoute } from 'ziggy-js';
import { cameFromHistory } from '@/history-moves';
import { GettingStartedCard } from '@/Components/Communities/GettingStartedCard';
import CreateCommunityDialog from '@/Components/Communities/CreateCommunityDialog';
import { FaHome, FaSearch } from 'react-icons/fa';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import type { BreadcrumbItem } from '@/Components/ui';
import { Button, CardGroup, PageHeading, Select, TextInput } from '@/Components/ui';

const visibilityFilterOptions = communityVisibilityOptions.map((option) => ({
  value: option.visibility,
  label: option.name,
  icon: <CommunityIcon visibility={option.visibility} />,
}));

interface Props {
  communities: Community[];
  /**
   * The account owns the most shared communities that one account can own here (ADR 0077): the words of the server. Null
   * while one more can be created
   */
  sharedCommunityLimit?: string | null;
  /**
   * The "Getting started" card of the newest community that has one, open or finished by this page load, or null (#1398)
   */
  gettingStarted: GettingStarted | null;
}

/**
 * The communities of the person. The list comes from the server; a community that the person creates in the dialog joins
 * it. No live channel adds the communities of others.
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

  // The member can have done a step of "Getting started" since the tab kept this page
  useEffect(() => {
    if (cameFromHistory()) {
      router.reload({ only: ['gettingStarted'] });
    }
  }, []);

  const breadcrumbItems: BreadcrumbItem[] = [{ label: 'Home', icon: <FaHome /> }];

  const [creatingCommunity, setCreatingCommunity] = useState(false);
  const [communities, setCommunities] = useImmer<Community[]>(props.communities);
  const [searchTerm, setSearchTerm] = useState('');
  const [visibilityFilter, setVisibilityFilter] = useState<CommunityVisibility | null>(null);

  const openCreateCommunityModal = () => {
    setCreatingCommunity(true);
  };

  const closeCreateCommunityModal = () => {
    setCreatingCommunity(false);
  };

  const filteredCommunities = useCallback(() => {
    return communities.filter((community) => {
      const matchesSearch =
        community.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
        community.description.toLowerCase().includes(searchTerm.toLowerCase());
      const matchesVisibility = visibilityFilter ? community.visibility === visibilityFilter : true;
      return matchesSearch && matchesVisibility;
    });
  }, [communities, searchTerm, visibilityFilter]);

  const clearFilters = () => {
    setSearchTerm('');
    setVisibilityFilter(null);
  };

  return (
    <>
      <AppLayout browserPageTitle="Dashboard" breadcrumbItems={breadcrumbItems}>
        <PageHeading className="mb-4 md:mb-6">Dashboard</PageHeading>
        <div className="mb-8 empty:hidden">
          <GettingStartedCard card={props.gettingStarted} />
        </div>
        <h2 className="mb-4 text-lg font-extrabold md:text-xl">My Communities</h2>
        <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-center md:justify-start">
          <TextInput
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
          <Button variant="secondary" size="sm" onClick={clearFilters} className="h-9">
            Clear filters
          </Button>
        </div>
        <CardGroup className="mt-4">
          {filteredCommunities().map((item) => (
            <li key={item.cuid}>
              <CommunityBox
                community={item}
                creationMode={false}
                link={route(COMMUNITY_URL, {
                  communitySlug: item.slug,
                })}
              />
            </li>
          ))}
          <li>
            <CommunityBox creationMode={true} clickHandler={openCreateCommunityModal} />
          </li>
        </CardGroup>
      </AppLayout>
      <CreateCommunityDialog
        visible={creatingCommunity}
        onHide={closeCreateCommunityModal}
        onCommunityCreated={handleCommunityCreated}
        sharedLimit={props.sharedCommunityLimit ?? null}
      />
    </>
  );
}
