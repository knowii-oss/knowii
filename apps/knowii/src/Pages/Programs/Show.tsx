import { useId } from 'react';
import type { Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, PROGRAMS_URL } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { shownSteps } from '@/Components/Programs/program-steps';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramHeader } from '@/Components/Programs/ProgramHeader';
import { ProgramSteps } from '@/Components/Programs/ProgramSteps';
import { useOfflineLinks } from '@/Components/Programs/use-offline-links';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';

interface Props {
  // WARNING: aligned with ProgramController::show()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  /**
   * With its path, as this reader gets it
   */
  program: Program;
}

/**
 * The page of a program (#1862, design 6.2), to read. The shell loads the program again after a live event: the scroll and
 * the open fold stay
 */
export default function ProgramPage({ community, spaceGroups, program }: Props) {
  useOfflineLinks();
  const titleId = useId();
  const stage = program.stages?.[0];
  return (
    <AppLayout
      browserPageTitle={`${program.title} - ${community.name}`}
      breadcrumbItems={[
        {
          label: community.name,
          href: route(COMMUNITY_URL, { communitySlug: community.slug }),
          icon: <CommunityIcon visibility={community.visibility} />,
        },
        {
          label: PROGRAM_WORDS.title,
          href: route(PROGRAMS_URL, { communitySlug: community.slug }),
          icon: <FaRoute aria-hidden="true" />,
        },
        { label: program.title },
      ]}
      breadcrumbHome={breadcrumbHome()}
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <article aria-labelledby={titleId} className="readable-width flex flex-col gap-10">
          <ProgramHeader community={community} program={program} titleId={titleId} />
          {/* The facts say that a draft has no steps yet */}
          {stage && shownSteps(stage.steps).length > 0 && <ProgramSteps community={community} stage={stage} />}
        </article>
      </CommunityShell>
    </AppLayout>
  );
}
