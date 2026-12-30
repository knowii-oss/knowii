import { useId } from 'react';
import type { Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, PROGRAMS_URL } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { FoldedNextPrograms } from '@/Components/Programs/NextPrograms';
import { LeaveProgram } from '@/Components/Programs/LeaveProgram';
import { hasStages, isOverFor, nextStepOf, shownSteps } from '@/Components/Programs/program-steps';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramHeader } from '@/Components/Programs/ProgramHeader';
import { ProgramStages } from '@/Components/Programs/ProgramStages';
import { ProgramSteps } from '@/Components/Programs/ProgramSteps';
import { useProgramProgress } from '@/Components/Programs/use-program-progress';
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
 * The page of a program (#1862, design 6.2): what it gives, and what the person did in it (#1864). The shell loads the program again after a live event: the scroll and
 * the open fold stay
 */
export default function ProgramPage({ community, spaceGroups, program: loaded }: Props) {
  // Another program is another page: Inertia keeps the component when only the address changes
  return <TheProgram key={loaded.cuid} community={community} spaceGroups={spaceGroups} program={loaded} />;
}

function TheProgram({ community, spaceGroups, program: loaded }: Props) {
  const { program, follow } = useProgramProgress(community, loaded);
  const titleId = useId();
  const stage = program.stages?.[0];
  const { started_at: startedAt, completed_at: completedAt } = program.progress ?? {};
  const isAtItsEnd = Boolean(completedAt) || (Boolean(startedAt) && (program.progress?.done ?? 0) > 0 && nextStepOf(program) === null);
  return (
    <AppLayout
      browserPageTitle={`${program.title} - ${PROGRAM_WORDS.title} - ${community.name}`}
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
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <article aria-labelledby={titleId} className="readable-width flex flex-col gap-10">
          <ProgramHeader community={community} program={program} titleId={titleId} follow={follow} />
          {/* The facts say that a draft has no steps yet */}
          {hasStages(program) ? (
            <ProgramStages community={community} program={program} follow={follow} />
          ) : (
            stage &&
            shownSteps(stage.steps).length > 0 && <ProgramSteps community={community} stage={stage} program={program} follow={follow} />
          )}
          {/* At the end, it is under the action (`ProgramAction`) */}
          {!isAtItsEnd && !isOverFor(program) && <FoldedNextPrograms community={community} programs={program.next_programs ?? []} />}
          <LeaveProgram program={program} follow={follow} />
        </article>
      </CommunityShell>
    </AppLayout>
  );
}
