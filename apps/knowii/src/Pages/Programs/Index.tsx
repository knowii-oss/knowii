import { useState } from 'react';
import type { ClosedGates, Community, CourseForProgram, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, NEW_PROGRAM_URL } from '@knowii/common';
import { FaArrowsUpDown, FaPlus, FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { HaveCourse } from '@/Components/Programs/HaveCourse';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramCard } from '@/Components/Programs/ProgramCard';
import { ProgramOrder } from '@/Components/Programs/ProgramOrder';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { Button, Collapsible, EmptyState, LinkButton } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ProgramController::index()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  /**
   * The published programs, in the order of the managers. The drafts too for the people who write the programs
   */
  programs: Program[];
  canManage: boolean;
  /**
   * For the empty catalog of the people who write the programs
   */
  course?: CourseForProgram | null;
  /**
   * What the plan of the community does not give (#1910), for the people who write the programs
   */
  closed_gates?: ClosedGates;
}

/**
 * The programs of a community (#1862, design 6.1). The shell loads the list again after a live event
 */
export default function ProgramsPage({ community, spaceGroups, programs: loaded, canManage, course, closed_gates: closed }: Props) {
  const [wantsOrder, setWantsOrder] = useState(false);
  // The order of the last move, until the page loads its programs again
  const [order, setOrder] = useState<{ of: Program[]; cuids: string[] } | null>(null);
  const programs =
    order?.of === loaded ? loaded.toSorted((one, other) => order.cuids.indexOf(one.cuid) - order.cuids.indexOf(other.cuid)) : loaded;
  const drafts = programs.filter((program) => program.state === 'draft');
  const published = programs.filter((program) => program.state !== 'draft' && program.state !== 'archived');
  const archived = programs.filter((program) => program.state === 'archived');

  // A person who writes no programs any more reads nothing about new ones
  const noNewProgram = canManage ? closed?.programs : undefined;
  const newProgram = canManage && noNewProgram === undefined && (
    <LinkButton href={route(NEW_PROGRAM_URL, { communitySlug: community.slug })} className="touch-target">
      <FaPlus aria-hidden="true" className="size-3.5" />
      {PROGRAM_WORDS.newProgram}
    </LinkButton>
  );
  // The programs that the managers put first for a new member (#1864), when the person can start them or has a link that says
  // how (#1867), and until they complete it. Without one, the list has no groups
  const isFirst = (program: Program) =>
    program.start_here_for !== null &&
    !program.progress?.completed_at &&
    (program.can_start !== false || Boolean(program.way_in) || Boolean(program.progress?.started_at));
  const first = published.filter(isFirst);
  const others = published.filter((program) => !isFirst(program));

  const toOrder = programs.filter((program) => program.state !== 'archived');
  // Another manager can take the second one away meanwhile
  const canOrder = canManage && toOrder.length > 1;
  const ordering = canOrder && wantsOrder;
  const orderGroups = [
    { name: PROGRAM_WORDS.startHere, programs: toOrder.filter((program) => program.start_here_for !== null) },
    { name: PROGRAM_WORDS.morePrograms, programs: toOrder.filter((program) => program.start_here_for === null) },
  ].filter((group) => group.programs.length > 0);

  const cards = (shown: Program[], name: string, level: 2 | 3 = 2) => (
    <ul aria-label={name} className="grid grid-cols-1 gap-4 @3xl:grid-cols-2">
      {shown.map((program) => (
        <ProgramCard key={program.cuid} community={community} program={program} level={level} />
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
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <div className="flex flex-col gap-8">
          <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
            <div className="flex min-w-0 flex-col gap-2">
              <h1 className="text-2xl font-extrabold tracking-tight sm:text-3xl md:text-3xl lg:text-3xl">{PROGRAM_WORDS.title}</h1>
              {programs.length > 0 && <p className="text-muted">{PROGRAM_WORDS.introduction}</p>}
            </div>
            {programs.length > 0 && (
              <div className="flex flex-wrap items-center gap-2">
                {!ordering && newProgram}
                {canOrder && (
                  <Button variant={ordering ? 'primary' : 'ghost'} className="touch-target" onClick={() => setWantsOrder(!ordering)}>
                    {!ordering && <FaArrowsUpDown aria-hidden="true" className="size-3.5" />}
                    {ordering ? PROGRAM_WORDS.orderDone : PROGRAM_WORDS.changeOrder}
                  </Button>
                )}
              </div>
            )}
          </div>
          {noNewProgram && programs.length > 0 && <PlanRefusal notice={noNewProgram} className="readable-width -mt-4" />}
          {ordering && (
            <div className="readable-width flex flex-col gap-4">
              <p className="text-muted">{PROGRAM_WORDS.orderHelp}</p>
              <ProgramOrder community={community} groups={orderGroups} onOrder={(cuids) => setOrder({ of: loaded, cuids })} />
            </div>
          )}

          {programs.length === 0 && (
            <EmptyState
              icon={<FaRoute />}
              title={PROGRAM_WORDS.emptyTitle}
              description={canManage ? PROGRAM_WORDS.emptyForManagers : PROGRAM_WORDS.emptyForMembers}
              action={
                newProgram ? (
                  <div className="flex flex-col items-center gap-4">
                    {newProgram}
                    <HaveCourse community={community} course={course} />
                  </div>
                ) : (
                  noNewProgram && <PlanRefusal notice={noNewProgram} className="text-left" />
                )
              }
            />
          )}
          {!ordering && first.length === 0 && others.length > 0 && cards(others, PROGRAM_WORDS.title)}
          {!ordering &&
            first.length > 0 &&
            [
              { name: PROGRAM_WORDS.startHere, shown: first },
              { name: PROGRAM_WORDS.morePrograms, shown: others },
            ].map(
              ({ name, shown }) =>
                shown.length > 0 && (
                  <section key={name} aria-label={name} className="flex flex-col gap-4">
                    <h2 className="text-xl font-extrabold md:text-xl">{name}</h2>
                    {cards(shown, name, 3)}
                  </section>
                ),
            )}
          {!ordering && (drafts.length > 0 || archived.length > 0) && (
            <div className="flex flex-col gap-3">
              {drafts.length > 0 && (
                <Collapsible title={PROGRAM_WORDS.drafts(drafts.length)} defaultOpen={published.length === 0}>
                  {cards(drafts, PROGRAM_WORDS.drafts(drafts.length))}
                </Collapsible>
              )}
              {archived.length > 0 && (
                <Collapsible title={PROGRAM_WORDS.archivedPrograms(archived.length)}>
                  {cards(archived, PROGRAM_WORDS.archivedPrograms(archived.length))}
                </Collapsible>
              )}
            </div>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
