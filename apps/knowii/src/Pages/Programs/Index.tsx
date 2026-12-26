import { useId } from 'react';
import type { Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramCard } from '@/Components/Programs/ProgramCard';
import { useOfflineLinks } from '@/Components/Programs/use-offline-links';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { Collapsible, EmptyState } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ProgramController::index()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  /**
   * The published programs, in the order of the managers. The drafts too for the people who write the programs
   */
  programs: Program[];
  canManage: boolean;
}

/**
 * The programs of a community (#1862, design 6.1). The shell loads the list again after a live event
 */
export default function ProgramsPage({ community, spaceGroups, programs, canManage }: Props) {
  useOfflineLinks();
  const titleId = useId();
  const drafts = programs.filter((program) => program.state === 'draft');
  const published = programs.filter((program) => program.state !== 'draft');

  const cards = (shown: Program[]) => (
    <ul aria-labelledby={titleId} className="grid grid-cols-1 gap-4 @3xl:grid-cols-2">
      {shown.map((program) => (
        <ProgramCard key={program.cuid} community={community} program={program} />
      ))}
    </ul>
  );

  return (
    <AppLayout
      browserPageTitle={`${PROGRAM_WORDS.title} - ${community.name}`}
      breadcrumbItems={[
        {
          label: community.name,
          href: route(COMMUNITY_URL, { communitySlug: community.slug }),
          icon: <CommunityIcon visibility={community.visibility} />,
        },
        { label: PROGRAM_WORDS.title, icon: <FaRoute aria-hidden="true" /> },
      ]}
      breadcrumbHome={breadcrumbHome()}
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <div className="flex flex-col gap-8">
          <div className="flex flex-col gap-2">
            <h1 id={titleId} className="text-2xl font-extrabold tracking-tight sm:text-3xl md:text-3xl lg:text-3xl">
              {PROGRAM_WORDS.title}
            </h1>
            {programs.length > 0 && <p className="text-muted">{PROGRAM_WORDS.introduction}</p>}
          </div>

          {programs.length === 0 && (
            <EmptyState
              icon={<FaRoute />}
              title={PROGRAM_WORDS.emptyTitle}
              description={canManage ? PROGRAM_WORDS.emptyForManagers : PROGRAM_WORDS.emptyForMembers}
            />
          )}
          {published.length > 0 && cards(published)}
          {drafts.length > 0 && (
            <Collapsible title={PROGRAM_WORDS.drafts(drafts.length)} defaultOpen={published.length === 0}>
              {cards(drafts)}
            </Collapsible>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
