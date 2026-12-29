import { useState } from 'react';
import { router } from '@inertiajs/react';
import type { ClosedGates, Community, CourseForProgram, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, isolate, PROGRAM_URL, PROGRAMS_URL, useTypedPage } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { NoNewProgram } from '@/Components/Programs/NoNewProgram';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramEditor } from '@/Components/Programs/ProgramEditor';
import { draftKey, readDraft } from '@/Components/Programs/stored-draft';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';

interface Props {
  // WARNING: aligned with ProgramController::create() and ::edit()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  /**
   * With its path. Null: a new program, which the first save creates
   */
  program: Program | null;
  /**
   * For a new program: a course that it can start from
   */
  course?: CourseForProgram | null;
  /**
   * What the plan of the community does not give (#1910): a new program, or the new steps and the publication of this one
   */
  closed_gates?: ClosedGates;
}

/**
 * The page where a person who writes the programs makes one or changes one (#1863, design 6.5)
 */
export default function EditProgramPage({ community, spaceGroups, program, course, closed_gates: closed }: Props) {
  const notice = program === null ? closed?.programs : closed?.steps;
  const account = useTypedPage().props.auth.user?.cuid ?? '';
  // A program that a person writes already stays on the page, whatever the plan of the community is a moment later. After a reload,
  // the tab still has it, and only the editor offers it again
  const [canWrite, setCanWrite] = useState(
    () => program !== null || notice === undefined || readDraft(draftKey(account, community.cuid, null)) !== null,
  );
  if (!canWrite && notice === undefined) {
    setCanWrite(true);
  }
  const title = program === null ? PROGRAM_WORDS.newProgram : `${PROGRAM_WORDS.edit}: ${isolate(program.title)}`;
  return (
    <AppLayout
      browserPageTitle={`${title} - ${community.name}`}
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
        ...(program === null
          ? [{ label: PROGRAM_WORDS.newProgram }]
          : [
              { label: program.title, href: route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug }) },
              { label: PROGRAM_WORDS.edit },
            ]),
      ]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        {canWrite ? (
          <>
            {notice && <PlanRefusal notice={notice} inForm className="readable-width mb-6" />}
            <ProgramEditor
              account={account}
              community={community}
              program={program}
              course={course}
              canPublishAgain={notice === undefined}
              // Nothing is left to write: an empty editor could save nothing
              onThrownAway={
                program === null && notice !== undefined
                  ? () => router.visit(route(PROGRAMS_URL, { communitySlug: community.slug }))
                  : undefined
              }
            />
          </>
        ) : (
          notice && <NoNewProgram notice={notice} />
        )}
      </CommunityShell>
    </AppLayout>
  );
}
