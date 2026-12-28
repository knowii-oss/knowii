import type { Community, CourseForProgram, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, isolate, PROGRAM_URL, PROGRAMS_URL, useTypedPage } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramEditor } from '@/Components/Programs/ProgramEditor';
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
}

/**
 * The page where a person who writes the programs makes one or changes one (#1863, design 6.5)
 */
export default function EditProgramPage({ community, spaceGroups, program, course }: Props) {
  const account = useTypedPage().props.auth.user?.cuid ?? '';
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
        <ProgramEditor account={account} community={community} program={program} course={course} />
      </CommunityShell>
    </AppLayout>
  );
}
