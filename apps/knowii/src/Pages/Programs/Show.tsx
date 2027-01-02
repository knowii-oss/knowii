import { useId } from 'react';
import type { ClosedGates, Cohort, Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, NEW_COHORT_URL, PROGRAMS_URL } from '@knowii/common';
import { FaPlus, FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { COHORT_HOST_WORDS } from '@/Components/Programs/cohort-host-words';
import { CohortAbout, LeaveCohort, ownCohortOf } from '@/Components/Programs/CohortNow';
import { CohortPart } from '@/Components/Programs/CohortPart';
import { CohortsOver } from '@/Components/Programs/CohortsOver';
import { FoldedNextPrograms } from '@/Components/Programs/NextPrograms';
import { LeaveProgram } from '@/Components/Programs/LeaveProgram';
import { hasStages, isOverFor, nextStepOf, shownSteps } from '@/Components/Programs/program-steps';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramHeader } from '@/Components/Programs/ProgramHeader';
import { ProgramStages } from '@/Components/Programs/ProgramStages';
import { ProgramSteps } from '@/Components/Programs/ProgramSteps';
import { useProgramProgress } from '@/Components/Programs/use-program-progress';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { LinkButton } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ProgramController::show()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  /**
   * With its path, as this reader gets it
   */
  program: Program;
  /** In the order of the page (#2063): the one that the person is in comes first */
  cohorts?: Cohort[];
  /** The ones that are over, for who runs them (#2064) */
  cohortsOver?: Cohort[];
  /** They write the programs, and this one is published (#2064) */
  canMakeCohort?: boolean;
  closed_gates?: ClosedGates;
}

/**
 * The page of a program (#1862, design 6.2): what it gives, and what the person did in it (#1864). The shell loads the program again after a live event: the scroll and
 * the open fold stay
 */
export default function ProgramPage({ program: loaded, ...props }: Props) {
  // Another program is another page: Inertia keeps the component when only the address changes
  return <TheProgram key={loaded.cuid} program={loaded} {...props} />;
}

function TheProgram({
  community,
  spaceGroups,
  program: loaded,
  cohorts = [],
  cohortsOver = [],
  canMakeCohort = false,
  closed_gates: closed,
}: Props) {
  const { program, follow } = useProgramProgress(community, loaded);
  const titleId = useId();
  const mine = ownCohortOf(cohorts);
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
          <ProgramHeader community={community} program={program} titleId={titleId} follow={follow} cohorts={cohorts} />
          {canMakeCohort && (
            <CohortPart title={COHORT_HOST_WORDS.cohorts}>
              <p>{COHORT_HOST_WORDS.about}</p>
              {closed?.cohorts ? (
                <PlanRefusal notice={closed.cohorts} />
              ) : (
                <div>
                  <LinkButton
                    variant="secondary"
                    href={route(NEW_COHORT_URL, { communitySlug: community.slug, programSlug: program.slug })}
                  >
                    <FaPlus aria-hidden="true" /> {COHORT_HOST_WORDS.newCohort}
                  </LinkButton>
                </div>
              )}
            </CohortPart>
          )}
          <CohortsOver community={community} program={program} cohorts={cohortsOver} />
          {mine && <CohortAbout key={mine.cuid} community={community} program={program} cohort={mine} />}
          {/* The facts say that a draft has no steps yet */}
          {hasStages(program) ? (
            <ProgramStages community={community} program={program} follow={follow} />
          ) : (
            stage &&
            shownSteps(stage.steps).length > 0 && <ProgramSteps community={community} stage={stage} program={program} follow={follow} />
          )}
          {/* At the end, it is under the action (`ProgramAction`) */}
          {!isAtItsEnd && !isOverFor(program) && <FoldedNextPrograms community={community} programs={program.next_programs ?? []} />}
          <LeaveCohort community={community} program={program} cohort={mine} />
          <LeaveProgram program={program} follow={follow} cohort={mine} />
        </article>
      </CommunityShell>
    </AppLayout>
  );
}
