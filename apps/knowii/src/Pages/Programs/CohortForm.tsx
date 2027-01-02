import type { Author, ClosedGates, Cohort, Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, PROGRAM_COHORT_URL, PROGRAMS_URL, useTypedPage } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { COHORT_HOST_WORDS } from '@/Components/Programs/cohort-host-words';
import { COHORT_WORDS } from '@/Components/Programs/cohort-words';
import { CohortForm } from '@/Components/Programs/CohortForm';
import { programCrumb } from '@/Components/Programs/program-crumb';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { PageHeading } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ProgramController::cohortForm()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  program: Program;
  // Null: a new cohort
  cohort: Cohort | null;
  closed_gates?: ClosedGates;
}

/** "New cohort", and the settings of one (#2064, design 4.1): a page, because it is long and a page is simpler on a phone */
export default function CohortFormPage({ community, spaceGroups, program, cohort, closed_gates: closed }: Props) {
  const user = useTypedPage().props.auth.user;
  const me: Author = {
    cuid: user?.cuid ?? '',
    name: user?.name ?? '',
    username: user?.username ?? '',
    avatar_url: user?.avatar_url ?? null,
  };
  const title = cohort === null ? COHORT_HOST_WORDS.newCohort : COHORT_HOST_WORDS.settings;
  const of = { communitySlug: community.slug, programSlug: program.slug };
  return (
    <AppLayout
      browserPageTitle={`${cohort === null ? title : `${title}: ${cohort.title}`} - ${program.title} - ${community.name}`}
      breadcrumbItems={[
        { label: community.name, href: route(COMMUNITY_URL, { communitySlug: community.slug }) },
        { label: PROGRAM_WORDS.title, href: route(PROGRAMS_URL, { communitySlug: community.slug }), icon: <FaRoute aria-hidden="true" /> },
        programCrumb(community, program),
        ...(cohort === null ? [] : [{ label: cohort.title, href: route(PROGRAM_COHORT_URL, { ...of, cohortSlug: cohort.slug }) }]),
        { label: title },
      ]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <div className="readable-width flex flex-col gap-6">
          <header className="flex flex-col gap-2">
            <p className="wrap-anywhere text-muted">{COHORT_WORDS.aCohortOf(program.title)}</p>
            <PageHeading>{title}</PageHeading>
            {cohort === null && <p>{COHORT_HOST_WORDS.intro}</p>}
          </header>
          {closed?.cohorts ? (
            <PlanRefusal notice={closed.cohorts} />
          ) : (
            <CohortForm
              key={cohort?.cuid ?? 'new'}
              community={community}
              program={program}
              cohort={cohort}
              me={me}
              spaceGroups={spaceGroups}
            />
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
