import type { Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, NEW_PROGRAM_URL } from '@knowii/common';
import { FaPlus, FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramCard } from '@/Components/Programs/ProgramCard';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { Collapsible, EmptyState, LinkButton } from '@/Components/ui';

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
  const drafts = programs.filter((program) => program.state === 'draft');
  const published = programs.filter((program) => program.state !== 'draft');

  const newProgram = canManage && (
    <LinkButton href={route(NEW_PROGRAM_URL, { communitySlug: community.slug })} className="touch-target">
      <FaPlus aria-hidden="true" className="size-3.5" />
      {PROGRAM_WORDS.newProgram}
    </LinkButton>
  );
  // The programs that the managers put first for a new member (#1864), when the person can start them or has a link that says
  // how (#1867). Without one, the list has no groups
  const isFirst = (program: Program) =>
    program.start_here_for !== null && (program.can_start !== false || Boolean(program.way_in) || Boolean(program.progress?.started_at));
  const first = published.filter(isFirst);
  const others = published.filter((program) => !isFirst(program));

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
            {programs.length > 0 && newProgram}
          </div>

          {programs.length === 0 && (
            <EmptyState
              icon={<FaRoute />}
              title={PROGRAM_WORDS.emptyTitle}
              description={canManage ? PROGRAM_WORDS.emptyForManagers : PROGRAM_WORDS.emptyForMembers}
              action={newProgram || undefined}
            />
          )}
          {first.length === 0 && others.length > 0 && cards(others, PROGRAM_WORDS.title)}
          {first.length > 0 &&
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
          {drafts.length > 0 && (
            <Collapsible title={PROGRAM_WORDS.drafts(drafts.length)} defaultOpen={published.length === 0}>
              {cards(drafts, PROGRAM_WORDS.drafts(drafts.length))}
            </Collapsible>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
