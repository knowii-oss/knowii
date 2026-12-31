import { Link, router } from '@inertiajs/react';
import { FaCircleInfo, FaGear, FaUserShield, FaUsers } from 'react-icons/fa6';
import type {
  Community,
  CommunityMember,
  CommunityPermissions,
  CommunityRole,
  GettingStarted,
  NavigationSpaceGroup,
  OwnAccess,
} from '@knowii/common';
import {
  COMMUNITY_ROLE_LABELS,
  COMMUNITY_SETTINGS_URL,
  COMMUNITY_URL,
  COMMUNITY_VISIBILITY_DESCRIPTIONS,
  communityVisibilityOptions,
  formatEventStart,
  MEMBER_URL,
  MODERATOR_PERMISSIONS,
  moderatorPermissionLabels,
  useFeature,
  useSocket,
  useTypedPage,
} from '@knowii/common';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { GettingStartedSection } from '@/Components/Communities/GettingStartedSection';
import LeaveCommunityButton from '@/Components/Communities/LeaveCommunityButton';
import { useCommunityDeleted } from '@/Components/Communities/use-community-deleted';
import { useJoinPauseEnd } from '@/Components/Communities/use-join-pause-end';
import { useOwnershipOfferChanged } from '@/Components/Communities/use-ownership-offer-changed';
import { YourAccess } from '@/Components/Communities/AccessReasons';
import { ACCESS_ONCE, comeBackSentence, LEAVE_GROUP_CONVERSATIONS, TEAM_SECTION_ID } from '@/Components/Communities/membership-texts';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import type { BreadcrumbItem } from '@/Components/ui';
import { Avatar, Badge, buttonClasses, Card, CardBody, CardHeader, cn, PageHeading, RelativeTime } from '@/Components/ui';

interface Props {
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  // The owner, the admins and the moderators
  team: CommunityMember[];
  permissions: CommunityPermissions;
  currentRole: CommunityRole;
  // The "Getting started" card that the member hid, or null (#1398)
  gettingStarted: GettingStarted | null;
  access: OwnAccess[];
  // An open community without a free place on its plan (#1910). The key is there on an instance with plans: a part of the page that loads
  // again keeps a prop that the answer does not have, so a free place needs a value too
  is_full?: boolean;
  // Until when nobody new can join an open community by themselves (#1910), or null. Always there, for the same reason
  joins_paused_until?: string | null;
  // The owner who asks this person to become the owner (#1910), or null
  askedToOwnBy?: string | null;
}

// "Your access" follows when a group comes or goes, with the navigation. The role of the reader ends their live connection when
// it shrinks: the event of the members does not come then, and the shell loads what it would change
const TREE_PROPS = ['access', 'team', 'permissions', 'currentRole', 'is_full', 'joins_paused_until'];

/**
 * What the current role can do, in the words of the roles and permissions page (ADR 0017)
 */
function capabilities(props: Props, hasPrograms: boolean): string[] {
  const { permissions, community, currentRole } = props;
  // Nobody else is there, and a personal community has no programs (#1575)
  const isPersonal = community.visibility === 'personal';
  const items = [isPersonal ? 'Read and write in every space' : 'Read the spaces open to members, post, comment and react'];
  if (permissions.canManageSpaces) {
    items.push(hasPrograms && !isPersonal ? 'Create, edit, move and delete spaces and programs' : 'Create, edit, move and delete spaces');
  }
  if (permissions.canAddCommunityMembers) {
    items.push(currentRole === 'owner' ? 'Invite members and give any role' : 'Invite members and change the roles below your own');
  }
  const moderates = currentRole === 'owner' || currentRole === 'admin' || currentRole === 'moderator';
  const can = (right: 'pin_posts' | 'delete_content') =>
    currentRole === 'owner' || currentRole === 'admin' || community.moderator_permissions?.[right] === true;
  if (moderates && can('pin_posts')) {
    items.push('Pin posts');
  }
  if (moderates && !isPersonal && can('delete_content')) {
    items.push('Delete the posts and comments of other members');
  }
  if (permissions.canManageModeratorPermissions) {
    items.push('Choose what moderators can do');
  }
  if (permissions.canUpdateCommunity) {
    items.push('Change the details of the community');
  }
  if (permissions.canDeleteCommunity) {
    items.push('Delete the community');
  }
  return items;
}

/**
 * The details page of a community (#1135): what it is, its team, what moderators can do, and what the current member
 * can do, with the controls of their role.
 */
export default function CommunityAboutPage(props: Props) {
  const { community, team, permissions, currentRole } = props;
  const hasPrograms = useFeature('programs');
  const labels = moderatorPermissionLabels(hasPrograms);
  // One person, always: no team, no members, no moderators (#1575)
  const isPersonal = community.visibility === 'personal';

  useCommunityDeleted(community);
  useJoinPauseEnd(props.joins_paused_until, () => router.reload({ only: ['is_full', 'joins_paused_until'] }));

  // A role changed or a member joined: the team, the count, the free places and the pause load again
  useSocket({
    channel: { type: 'community', communityCuid: community.cuid },
    event: ['community.members.changed', 'community.updated'],
    callback: () => router.reload({ only: ['community', 'team', 'permissions', 'currentRole', 'is_full', 'joins_paused_until'] }),
  });

  // The dialog of the leave names the question of now (#1910)
  useOwnershipOfferChanged(community.cuid, () => router.reload({ only: ['askedToOwnBy'] }));

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
    },
    { label: 'About', icon: <FaCircleInfo aria-hidden="true" /> },
  ];

  const visibility = communityVisibilityOptions.find((option) => option.visibility === community.visibility);
  // The layout gives the time zone to what is inside it, and not to this page
  const zone = useTypedPage().props.auth.user?.time_zone ?? null;
  // Whether the member can come back by themselves (#1578, #1910)
  const comeBack = comeBackSentence(
    community.join_policy,
    props.is_full,
    props.joins_paused_until ? formatEventStart(props.joins_paused_until, zone) : null,
  );
  const hasAccessOnce = props.access.some(({ once, state }) => once && (state === 'holds' || state === 'starts'));
  const canOpenSettings = permissions.canManageCommunity || permissions.canManageSpaces || permissions.canAddCommunityMembers;

  return (
    <AppLayout
      browserPageTitle={`${community.name} - About`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      pageActions={
        canOpenSettings ? (
          <Link
            href={route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug })}
            className={buttonClasses({ variant: 'ghost', size: 'sm' })}
          >
            <FaGear aria-hidden="true" />
            Settings
          </Link>
        ) : null
      }
    >
      <CommunityShell community={community} spaceGroups={props.spaceGroups} treeProps={TREE_PROPS}>
        <div className="flex flex-col gap-4 md:gap-6">
          <PageHeading id="about-title">
            About <span dir="auto">{community.name}</span>
          </PageHeading>
          <Card as="section" aria-labelledby="about-title">
            <CardBody className="flex flex-col gap-4 pt-5">
              {/* The part "Visibility" below says what a personal community is for */}
              {(community.description || !isPersonal) && (
                <p dir="auto" className="whitespace-pre-line">
                  {community.description || 'No description yet.'}
                </p>
              )}
              <dl className="grid gap-4 @md:grid-cols-2 @3xl:grid-cols-4">
                <div>
                  <dt className="text-sm text-muted">Visibility</dt>
                  <dd className="font-bold">
                    {visibility?.name ?? community.visibility}
                    <span className="block text-sm font-normal text-muted">{COMMUNITY_VISIBILITY_DESCRIPTIONS[community.visibility]}</span>
                  </dd>
                </div>
                {!isPersonal && (
                  <div>
                    <dt className="text-sm text-muted">Members</dt>
                    <dd className="font-bold">{community.member_count ?? team.length}</dd>
                  </div>
                )}
                <div>
                  <dt className="text-sm text-muted">Created</dt>
                  <dd className="font-bold">
                    <RelativeTime date={community.created_at} />
                  </dd>
                </div>
                <div>
                  <dt className="text-sm text-muted">Your role</dt>
                  <dd>
                    <Badge>{COMMUNITY_ROLE_LABELS[currentRole]}</Badge>
                  </dd>
                </div>
              </dl>
            </CardBody>
          </Card>

          <GettingStartedSection key={community.cuid} card={props.gettingStarted} community={community} />

          <YourAccess access={props.access} role={currentRole} />

          <div className={cn('grid grid-cols-1 gap-6', !isPersonal && '@3xl:grid-cols-2')}>
            {!isPersonal && (
              <Card as="section" aria-labelledby={TEAM_SECTION_ID}>
                <CardHeader
                  title={
                    <span id={TEAM_SECTION_ID} className="scroll-mt-6">
                      Team
                    </span>
                  }
                  icon={<FaUsers aria-hidden="true" />}
                />
                <CardBody>
                  <ul className="flex flex-col divide-y divide-border" aria-labelledby={TEAM_SECTION_ID}>
                    {team.map((member) => (
                      // With large text on a phone, the role goes under the name
                      <li key={member.cuid} className="flex flex-wrap items-center gap-3 py-3">
                        <Avatar name={member.name} imageUrl={member.avatar_url} size="sm" />
                        <div className="flex min-w-0 grow basis-16 flex-col wrap-anywhere">
                          <Link
                            dir="auto"
                            href={route(MEMBER_URL, { communitySlug: community.slug, username: member.username })}
                            className="font-bold wrap-anywhere hover:underline"
                          >
                            {member.name}
                          </Link>
                          <span className="text-sm wrap-anywhere text-muted">@{member.username}</span>
                        </div>
                        <span className="shrink-0">
                          <Badge>{COMMUNITY_ROLE_LABELS[member.role]}</Badge>
                        </span>
                      </li>
                    ))}
                  </ul>
                </CardBody>
              </Card>
            )}

            <div className="flex flex-col gap-6">
              {!isPersonal && (
                <Card as="section" aria-labelledby="moderators-can-title">
                  <CardHeader
                    title={<span id="moderators-can-title">What moderators can do</span>}
                    icon={<FaUserShield aria-hidden="true" />}
                  />
                  <CardBody>
                    <ul className="flex flex-col gap-2">
                      {MODERATOR_PERMISSIONS.map((right) => (
                        <li key={right} className="flex items-start justify-between gap-3">
                          <span>
                            <span className="font-bold">{labels[right].name}</span>
                            <span className="block text-sm text-muted">{labels[right].description}</span>
                          </span>
                          <span className={community.moderator_permissions?.[right] ? 'font-bold' : 'text-muted'}>
                            {community.moderator_permissions?.[right] ? 'Yes' : 'No'}
                          </span>
                        </li>
                      ))}
                    </ul>
                    <p className="mt-3 text-xs text-muted">The owner and the admins choose these rights. They can always do all of it.</p>
                  </CardBody>
                </Card>
              )}

              <Card as="section" aria-labelledby="you-can-title">
                <CardHeader title={<span id="you-can-title">What you can do</span>} />
                <CardBody>
                  <ul className="list-disc pl-5">
                    {capabilities(props, hasPrograms).map((item) => (
                      <li key={item}>{item}</li>
                    ))}
                  </ul>
                  {canOpenSettings && (
                    <Link
                      href={route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug })}
                      className={buttonClasses({ variant: 'secondary', size: 'sm', wraps: true }) + ' mt-4'}
                    >
                      <FaGear aria-hidden="true" />
                      Open the settings
                    </Link>
                  )}
                </CardBody>
              </Card>

              {/* The owner cannot leave: they ask a member to become the owner first (#1338) */}
              {currentRole !== 'owner' && (
                <Card as="section" aria-labelledby="leave-title">
                  <CardHeader title={<span id="leave-title">Leave the community</span>} />
                  <CardBody>
                    <p className="text-sm text-muted">
                      You lose access to the community and to your course progress. {LEAVE_GROUP_CONVERSATIONS} What you wrote stays.{' '}
                      {comeBack}
                      {hasAccessOnce && ` ${ACCESS_ONCE}`}
                    </p>
                    <LeaveCommunityButton
                      communityCuid={community.cuid}
                      communityName={community.name}
                      comeBack={comeBack}
                      hasAccessOnce={hasAccessOnce}
                      askedToOwnBy={props.askedToOwnBy}
                      className="mt-4"
                    />
                  </CardBody>
                </Card>
              )}
            </div>
          </div>
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
