import { useEffect, useRef, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import type {
  ClosedGates,
  Community,
  CommunityNextStep,
  CommunityPermissions,
  CommunityResource,
  GettingStarted,
  AfterProgram,
  UserCohort,
  UserProgram,
  SpaceEvent,
  NavigationSpaceGroup,
  OwnershipOffer,
} from '@knowii/common';
import { COMMUNITY_ABOUT_URL, COMMUNITY_SETTINGS_URL, isLockedSpace, RESOURCE_URL, SPACE_URL, useSocket } from '@knowii/common';
import { breadcrumbHome } from '../../Components/BreadcrumbHome';
import { PRODUCT_ICONS } from '@/Components/product-icons';
import { ResourceCard } from '@/Components/Resources/ResourceCard';
import { GettingStartedCard } from '@/Components/Communities/GettingStartedCard';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { OwnershipOfferCard } from '@/Components/Communities/OwnershipOfferCard';
import { useCommunityDeleted } from '@/Components/Communities/use-community-deleted';
import { useOwnershipOfferChanged } from '@/Components/Communities/use-ownership-offer-changed';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { INVITATION_EMAIL_ID } from '@/Components/Communities/invitation-words';
import { Link, router } from '@inertiajs/react';
import { FaCircleInfo, FaGear, FaPlus, FaUserPlus } from 'react-icons/fa6';
import type { BreadcrumbItem } from '@/Components/ui';
import {
  Button,
  buttonClasses,
  Card,
  CardBody,
  CardHeader,
  cn,
  EmptyState,
  focusTargetClasses,
  PageHeading,
  useFocusAfterEmptyBox,
} from '@/Components/ui';
import { CatchUpCard } from '@/Components/Notifications/CatchUpCard';
import { NextEvents } from '@/Components/Events/NextEvents';
import { AfterProgramCard } from '@/Components/Programs/AfterProgramCard';
import { cohortOfProgram, KeptPlaceCards, keptPlacesOf } from '@/Components/Programs/CohortCards';
import { UserProgramCard } from '@/Components/Programs/UserProgramCard';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { FirstSpaceDialog } from '@/Components/Spaces/FirstSpaceDialog';
import { SpacesCard } from '@/Components/Spaces/SpacesCard';
import { cameFromHistory } from '@/history-moves';

interface Props {
  community: Community;
  permissions: CommunityPermissions;
  // The newest resources of the resources spaces that the member can see (ADR 0015)
  recentResources: CommunityResource[];
  // The next upcoming events of the events spaces that the member can see, 3 at most (#1514)
  nextEvents: SpaceEvent[];
  spaceGroups: NavigationSpaceGroup[];
  // The owner asks this person to become the owner, or null (#1910)
  ownershipOffer?: OwnershipOffer | null;
  // What this person can do first here, or null (#1575)
  nextStep: CommunityNextStep | null;
  // What the plan of the community does not give, for a person who could do it (#1910). An instance without plans has no such prop
  closed_gates?: ClosedGates;
  // The "Getting started" card of the member, open or finished by this page load, or null (#1398)
  gettingStarted: GettingStarted | null;
  // The program that the member goes on with, or null (#1864)
  runningProgram: UserProgram | null;
  // After the last program that runs: what comes next (#1868)
  afterProgram: AfterProgram | null;
  // The kept places here, and the cohort of the program that runs (#2063)
  cohorts?: UserCohort[];
}

// What the spaces that the member can open give to the home, and the link to the settings: they follow the navigation
// The question to this person can have come while the connection was away
const TREE_PROPS = [
  'permissions',
  'recentResources',
  'nextEvents',
  'nextStep',
  'closed_gates',
  'runningProgram',
  'afterProgram',
  'cohorts',
  'ownershipOffer',
];

const WORDS = FIRST_STEPS_WORDS.noSpace;
const INVITE_WORDS = FIRST_STEPS_WORDS.invite;

export default function CommunityPage(props: Props) {
  useCommunityDeleted(props.community);

  // The first member joined: the count, and the owner is not alone any more. Only this person listens: in a large community, each join would
  // load the home of everybody again
  useSocket({
    channel: { type: 'community', communityCuid: props.community.cuid },
    event: 'community.members.changed',
    callback: () => router.reload({ only: ['community', 'nextStep'], onHttpException: () => false, onNetworkError: () => false }),
    enabled: props.nextStep === 'invite',
  });
  // The owner asks this person, or the question is over (#1910)
  useOwnershipOfferChanged(props.community.cuid, () =>
    router.reload({ only: ['ownershipOffer'], onHttpException: () => false, onNetworkError: () => false }),
  );

  // The person can have made the first space, done a step, or a line of "Getting started", since the tab kept this page
  useEffect(() => {
    if (cameFromHistory()) {
      router.reload({ only: ['spaceGroups', 'gettingStarted', ...TREE_PROPS] });
    }
  }, [props.community.cuid]);

  const breadcrumbItems: BreadcrumbItem[] = [{ label: props.community.name }];

  const recentResources = props.recentResources;
  const isPersonal = props.community.visibility === 'personal';
  const spaces = props.spaceGroups.flatMap((group) => group.spaces ?? []);
  const hasResourcesSpace = spaces.some((space) => !isLockedSpace(space) && space.type === 'resources');
  // The cards of the spaces come first when there is one. Without them, the home is the way to the spaces
  const hasNothingToShow = recentResources.length === 0 && props.nextEvents.length === 0 && !props.runningProgram && !props.afterProgram;
  const [addsFirstSpace, setAddsFirstSpace] = useState(false);
  const noSpaceInThePlan = props.nextStep === 'first_space' ? props.closed_gates?.spaces : undefined;
  // A box can go with the focus on its button: another manager adds a space, the plan ends, or the first member joins
  const content = useRef<HTMLDivElement>(null);
  useFocusAfterEmptyBox(content, props.nextStep === 'first_space' && noSpaceInThePlan === undefined);
  useFocusAfterEmptyBox(content, noSpaceInThePlan !== undefined);
  useFocusAfterEmptyBox(content, props.nextStep === 'invite');
  const cohorts = props.cohorts ?? [];
  const hasKeptPlace = keptPlacesOf(cohorts).length > 0;
  useFocusAfterEmptyBox(content, hasKeptPlace);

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
        {/* Two columns need a wide window and a wide place: with large text, the cards stand under each other. The narrow one
            keeps the room of its title */}
        <div className="flex flex-col gap-6 lg:@4xl:flex-row">
          {/* First Column */}
          <div
            ref={content}
            data-focus-place
            tabIndex={-1}
            className={cn('flex min-w-0 flex-col gap-6', isPersonal ? 'grow' : 'lg:@4xl:w-4/5', focusTargetClasses)}
          >
            {/* A question that waits for an answer of this person (#1910) */}
            <OwnershipOfferCard key={`owner-${props.community.cuid}`} community={props.community} offer={props.ownershipOffer ?? null} />

            <KeptPlaceCards cohorts={cohorts} />
            {/* The program of the member (#1864): one press to the next step. It is first, because the member came back for it */}
            {props.runningProgram ? (
              <UserProgramCard
                key={props.runningProgram.cuid}
                program={props.runningProgram}
                reloads={['runningProgram', 'afterProgram', 'cohorts']}
                isFirst={!hasKeptPlace}
                cohort={cohortOfProgram(cohorts, props.runningProgram.cuid)}
              />
            ) : (
              <AfterProgramCard community={props.community} after={props.afterProgram} />
            )}

            {/* "Getting started" (#1398): the first card of a new member */}
            <GettingStartedCard key={props.community.cuid} card={props.gettingStarted} community={props.community} />

            {/* "Catch up" (#1476): only after a week away and when the community has lines */}
            <CatchUpCard community={props.community} />

            {/* The first space (#1575), for the people who can make it. Another member learns who opens spaces, without a button */}
            {noSpaceInThePlan !== undefined ? (
              <>
                <PlanRefusal notice={noSpaceInThePlan} />
                <EmptyState titleAs="h2" icon="🌱" title={WORDS.closedTitle} />
              </>
            ) : props.nextStep === 'first_space' ? (
              <EmptyState
                titleAs="h2"
                icon={isPersonal ? '📝' : '🌱'}
                title={isPersonal ? WORDS.personalTitle : WORDS.title}
                description={isPersonal ? WORDS.personalText : WORDS.text}
                action={
                  <Button onClick={() => setAddsFirstSpace(true)}>
                    <FaPlus aria-hidden="true" />
                    {WORDS.button}
                  </Button>
                }
              />
            ) : (
              spaces.length === 0 && (
                <EmptyState
                  titleAs="h2"
                  icon="🌱"
                  title={WORDS.memberTitle}
                  description={WORDS.memberText}
                  // A moderator who manages the spaces and sees none
                  action={
                    props.permissions.canManageSpaces && (
                      <Link href={route(COMMUNITY_SETTINGS_URL, { communitySlug: props.community.slug })} className={buttonClasses()}>
                        {WORDS.settings}
                      </Link>
                    )
                  }
                />
              )
            )}

            {/* An owner who is alone: the way to the invitations, at the field of the email address */}
            {props.nextStep === 'invite' && (
              <EmptyState
                titleAs="h2"
                icon="👋"
                title={INVITE_WORDS.title}
                description={INVITE_WORDS.text}
                action={
                  <Link
                    href={`${route(COMMUNITY_SETTINGS_URL, { communitySlug: props.community.slug })}#${INVITATION_EMAIL_ID}`}
                    className={buttonClasses()}
                  >
                    <FaUserPlus aria-hidden="true" />
                    {INVITE_WORDS.button}
                  </Link>
                }
              />
            )}

            {spaces.length > 0 && hasNothingToShow && <SpacesCard community={props.community} spaces={spaces} />}

            {/* "Next events" (#1514): only when an event is planned */}
            <NextEvents community={props.community} events={props.nextEvents} showSpace />

            {/* Recent resources: only where a resource can be */}
            {hasResourcesSpace && (
              <Card aria-labelledby="recent-resources-title" className="overflow-hidden">
                <CardHeader
                  title={<span id="recent-resources-title">Recent resources</span>}
                  icon={<PRODUCT_ICONS.resource aria-hidden="true" />}
                />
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
                    <EmptyState size="inline" {...FIRST_STEPS_WORDS.noRecentResources} />
                  )}
                </CardBody>
              </Card>
            )}
          </div>

          {/* Third Column. A personal community has one member */}
          {!isPersonal && (
            <div className="flex flex-col gap-6 lg:@4xl:h-full lg:@4xl:w-1/5 lg:@4xl:min-w-40">
              <Card aria-labelledby="members-title">
                <CardHeader title={<span id="members-title">Members</span>} icon={<PRODUCT_ICONS.members aria-hidden="true" />} />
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
            </div>
          )}
        </div>
        <FirstSpaceDialog
          key={props.community.cuid}
          open={addsFirstSpace}
          communityCuid={props.community.cuid}
          personal={isPersonal}
          spaceHref={(space) => route(SPACE_URL, { communitySlug: props.community.slug, spaceSlug: space.slug })}
          onClose={() => setAddsFirstSpace(false)}
          // Another person can have made a space: the refusal then comes with a tree that this page does not have yet
          onRefusedByPlan={() =>
            router.reload({ only: ['spaceGroups', ...TREE_PROPS], onHttpException: () => false, onNetworkError: () => false })
          }
        />
      </CommunityShell>
    </AppLayout>
  );
}
