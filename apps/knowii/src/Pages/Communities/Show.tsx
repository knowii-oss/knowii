import { useEffect } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import type {
  Community,
  CommunityPermissions,
  CommunityResource,
  GettingStarted,
  AfterProgram,
  UserProgram,
  SpaceEvent,
  NavigationSpaceGroup,
} from '@knowii/common';
import { COMMUNITY_ABOUT_URL, COMMUNITY_SETTINGS_URL, DASHBOARD_URL, RESOURCE_URL, useSocket } from '@knowii/common';
import { breadcrumbHome } from '../../Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import ResourceIcon from '@/Components/Resources/ResourceIcon';
import { ResourceCard } from '@/Components/Resources/ResourceCard';
import CommunityMembersIcon from '@/Components/Communities/CommunityMembersIcon';
import { GettingStartedCard } from '@/Components/Communities/GettingStartedCard';
import { Link, router } from '@inertiajs/react';
import { FaCircleInfo, FaGear } from 'react-icons/fa6';
import type { BreadcrumbItem } from '@/Components/ui';
import { buttonClasses, Card, CardBody, CardHeader, PageHeading } from '@/Components/ui';
import { CatchUpCard } from '@/Components/Notifications/CatchUpCard';
import { NextEvents } from '@/Components/Events/NextEvents';
import { AfterProgramCard } from '@/Components/Programs/AfterProgramCard';
import { UserProgramCard } from '@/Components/Programs/UserProgramCard';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { cameFromHistory } from '@/history-moves';

interface Props {
  community: Community;
  permissions: CommunityPermissions;
  // The newest resources of the resources spaces that the member can see (ADR 0015)
  recentResources: CommunityResource[];
  // The next upcoming events of the events spaces that the member can see, 3 at most (#1514)
  nextEvents: SpaceEvent[];
  spaceGroups: NavigationSpaceGroup[];
  // The "Getting started" card of the member, open or finished by this page load, or null (#1398)
  gettingStarted: GettingStarted | null;
  // The program that the member goes on with, or null (#1864)
  runningProgram: UserProgram | null;
  // After the last program that runs: what comes next (#1868)
  afterProgram: AfterProgram | null;
}

// What the spaces that the member can open give to the home, and the link to the settings: they follow the navigation
const TREE_PROPS = ['permissions', 'recentResources', 'nextEvents', 'runningProgram', 'afterProgram'];

export default function CommunityPage(props: Props) {
  useSocket({
    channel: {
      type: 'community',
      communityCuid: props.community.cuid,
    },
    event: 'community.deleted',
    callback: (_event, _deletedCommunity) => {
      // The current community has been deleted. Can't stay here anymore
      router.visit(route(DASHBOARD_URL), {
        preserveState: false,
      });
    },
  });

  // The member can have done a step, or a line of "Getting started", since the tab kept this page
  useEffect(() => {
    if (cameFromHistory()) {
      router.reload({ only: ['runningProgram', 'afterProgram', 'gettingStarted'] });
    }
  }, [props.community.cuid]);

  const breadcrumbItems: BreadcrumbItem[] = [
    { label: props.community.name, icon: <CommunityIcon visibility={props.community.visibility} /> },
  ];

  const recentResources = props.recentResources;

  return (
    <AppLayout
      browserPageTitle={props.community.name}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      pageActions={
        <>
          {/* The details page: what the community is, its team, what each role can do (#1135) */}
          <Link
            href={route(COMMUNITY_ABOUT_URL, { communitySlug: props.community.slug })}
            className={buttonClasses({ variant: 'ghost', size: 'sm' })}
          >
            <FaCircleInfo aria-hidden="true" />
            About
          </Link>
          {/* Moderators with the "manage spaces" or "manage members" right reach their part of the settings (#1240, #1242) */}
          {(props.permissions.canManageCommunity || props.permissions.canManageSpaces || props.permissions.canAddCommunityMembers) && (
            <Link
              href={route(COMMUNITY_SETTINGS_URL, { communitySlug: props.community.slug })}
              preserveState={true}
              className={buttonClasses({ variant: 'ghost', size: 'sm' })}
            >
              <FaGear aria-hidden="true" />
              Settings
            </Link>
          )}
        </>
      }
    >
      <CommunityShell community={props.community} spaceGroups={props.spaceGroups} treeProps={TREE_PROPS}>
        <PageHeading dir="auto" className="mb-4 md:mb-6">
          {props.community.name}
        </PageHeading>
        <div className="flex flex-col gap-6 lg:flex-row">
          {/* First Column */}
          <div className="flex flex-col gap-6 lg:w-4/5">
            {/* The program of the member (#1864): one press to the next step. It is first, because the member came back for it */}
            {props.runningProgram ? (
              <UserProgramCard
                key={props.runningProgram.cuid}
                program={props.runningProgram}
                reloads={['runningProgram', 'afterProgram']}
                isFirst
              />
            ) : (
              <AfterProgramCard community={props.community} after={props.afterProgram} />
            )}

            {/* "Getting started" (#1398): the first card of a new member */}
            <GettingStartedCard key={props.community.cuid} card={props.gettingStarted} community={props.community} />

            {/* "Catch up" (#1476): only after a week away and when the community has lines */}
            <CatchUpCard community={props.community} />

            {/* "Next events" (#1514): only when an event is planned */}
            <NextEvents community={props.community} events={props.nextEvents} showSpace />

            {/* Recent resources */}
            <Card aria-labelledby="recent-resources-title" className="overflow-hidden">
              <CardHeader title={<span id="recent-resources-title">Recent Resources</span>} icon={<ResourceIcon />} />
              <CardBody>
                {recentResources.length > 0 ? (
                  <ul className="flex flex-col gap-3">
                    {recentResources.map((recentResource) => (
                      <li key={recentResource.cuid}>
                        <ResourceCard
                          resource={recentResource}
                          href={route(RESOURCE_URL, {
                            communitySlug: props.community.slug,
                            spaceSlug: recentResource.space?.slug ?? '',
                            resourceSlug: recentResource.slug,
                          })}
                        />
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="text-sm text-muted">No resources yet.</p>
                )}
              </CardBody>
            </Card>
          </div>

          {/* Third Column */}
          <div className="flex flex-col gap-6 lg:h-full lg:w-1/5">
            {/* Members */}
            {'personal' !== props.community.visibility && (
              <Card aria-labelledby="members-title">
                <CardHeader title={<span id="members-title">Members</span>} icon={<CommunityMembersIcon />} />
                <CardBody className="flex flex-col gap-2">
                  {props.community.member_count !== undefined && (
                    <p>
                      <span className="text-2xl font-bold">{props.community.member_count}</span>{' '}
                      {props.community.member_count === 1 ? 'member' : 'members'}
                    </p>
                  )}
                  <Link
                    href={route(COMMUNITY_ABOUT_URL, { communitySlug: props.community.slug })}
                    className="touch-target self-start text-sm underline"
                  >
                    See the team
                  </Link>
                </CardBody>
              </Card>
            )}
          </div>
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
