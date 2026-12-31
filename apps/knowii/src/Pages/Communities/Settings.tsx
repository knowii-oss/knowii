import AppLayout from '@/Layouts/AppLayout';
import type {
  ClosedGates,
  Community,
  CommunityPermissions,
  CommunityRole,
  EndedOwnershipOffer,
  OwnershipOffer,
  Space,
  SpaceGroup,
} from '@knowii/common';
import {
  COMMUNITY_URL,
  DASHBOARD_URL,
  LOCK_SCREEN_EDIT_URL,
  SPACE_URL,
  secondFactorIsOn,
  useSocket,
  useSocketReconnected,
  useTypedPage,
} from '@knowii/common';
import { breadcrumbHome } from '../../Components/BreadcrumbHome';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import { cameFromHistory } from '@/history-moves';
import { AccessGroupsManager } from '@/Components/Communities/AccessGroupsManager';
import { router } from '@inertiajs/react';
import type { BreadcrumbItem } from '@/Components/ui';
import { Divider, PageHeading } from '@/Components/ui';
import { FaGear } from 'react-icons/fa6';
import DeleteCommunityForm from '@/Pages/Communities/Partials/DeleteCommunityForm';
import { GivenAway, HandoverNotice, useHandover } from '@/Pages/Communities/Partials/handover';
import TransferOwnershipForm from '@/Pages/Communities/Partials/TransferOwnershipForm';
import { SpaceTreeEditor } from '@/Components/Spaces/SpaceTreeEditor';
import type { RefusedAnswer } from '@/Components/Spaces/refused-reload';
import { isPlainRefusal, isServerFailure } from '@/Components/Spaces/refused-reload';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import { DirectMessagesSetting } from '@/Components/Communities/DirectMessagesSetting';
import { IndexingSetting } from '@/Components/Communities/IndexingSetting';
import { JoinPolicySetting } from '@/Components/Communities/JoinPolicySetting';
import { NewMembersSetting } from '@/Components/Communities/NewMembersSetting';
import { ModeratorPermissionsForm } from '@/Components/Communities/ModeratorPermissionsForm';
import { CommunityMembersManager } from '@/Components/Communities/CommunityMembersManager';
import { InviteLinksManager } from '@/Components/Communities/InviteLinksManager';
import { MemberTagsManager } from '@/Components/Communities/MemberTagsManager';
import { useOwnershipOfferChanged } from '@/Components/Communities/use-ownership-offer-changed';
import { PlanCard } from '@/Components/Communities/PlanCard';
import { StorageCard } from '@/Components/Communities/StorageCard';
import { UpdateCommunityForm } from '@/Components/Communities/UpdateCommunityForm';
import { ModerationRulesProvider } from '@/Components/Moderation/ModerationRules';
import { useCallback, useEffect, useState } from 'react';

interface Props {
  community: Community;
  spaceGroups: SpaceGroup[];
  permissions: CommunityPermissions;
  currentRole: CommunityRole;
  // What the plan of the community does not give, for a person who could do it (#1910). An instance without plans has no such prop
  closed_gates?: ClosedGates;
  // The question of the owner to a member that is still open, or null (#1910)
  ownershipOffer?: OwnershipOffer | null;
  // How the last question of the owner ended, or null
  endedOwnershipOffer?: EndedOwnershipOffer | null;
}

// The spaces, and whether the plan of the community has a place for one more
const TREE_PROPS = ['spaceGroups', 'closed_gates'];

// What the server gives this page
const EVERY_PROP = ['community', 'permissions', 'currentRole', 'ownershipOffer', 'endedOwnershipOffer', ...TREE_PROPS];

// Who owns the community, and what this person can do in it
const OWNER_PROPS = ['permissions', 'currentRole', 'ownershipOffer', 'endedOwnershipOffer', 'closed_gates'];

export default function CommunitySettingsPage(props: Props) {
  // The account of the page: the transfer of the ownership asks for the code of an owner with two-factor authentication
  const page = useTypedPage();
  useSocket({
    channel: {
      type: 'community',
      communityCuid: props.community.cuid,
    },
    event: 'community.deleted',
    callback: (_event, _deletedCommunity) => {
      // The current community has been deleted. Can't stay here anymore
      leaveWithoutQuestion(route(DASHBOARD_URL), {
        preserveState: false,
      });
    },
  });

  // The server refused a choice that the page still offers: the page is older than the end of a plan (#1910)
  const readGatesAgain = () => router.reload({ only: ['closed_gates'], onHttpException: () => false, onNetworkError: () => false });
  // Somebody came or went. An instance without plans has no such prop, and no request for it
  const readPlacesAgain = () => {
    if (props.closed_gates !== undefined) {
      readGatesAgain();
    }
  };

  // An owner can be an admin after the yes of a member, or a member, who does not open the settings (#1910). By name and not the whole page,
  // so that nothing asks to discard a change
  const { slug } = props.community;
  const handover = useHandover(props);
  const { isOut, leave } = handover;
  const readAgain = useCallback(
    (only: string[], onFinish?: () => void) =>
      router.reload({
        only,
        onHttpException: (response: RefusedAnswer) => {
          if (leave(response)) {
            return false;
          }
          if (isPlainRefusal(response)) {
            leaveWithoutQuestion(route(COMMUNITY_URL, { communitySlug: slug }));
            return false;
          }
          return isServerFailure(response) ? false : undefined;
        },
        onNetworkError: () => false,
        ...(onFinish ? { onFinish } : {}),
      }),
    [slug, leave],
  );
  useOwnershipOfferChanged(props.community.cuid, () => readAgain(OWNER_PROPS));
  const reloadSpaceTree = useCallback(() => readAgain(TREE_PROPS), [readAgain]);

  // Since the tab kept this page, the person can have made the first space (#1575), or a member can have said yes
  useEffect(() => {
    if (cameFromHistory()) {
      readAgain([...TREE_PROPS, 'permissions', 'currentRole', 'ownershipOffer', 'endedOwnershipOffer']);
    }
  }, [readAgain]);

  // The toast after a new space opens it (#1576)
  const spaceHref = (space: Space) => route(SPACE_URL, { communitySlug: props.community.slug, spaceSlug: space.slug });
  // The lock screen editor of a space for access groups (#1421, design 6.3)
  const lockScreenHref = (space: Space) => route(LOCK_SCREEN_EDIT_URL, { communitySlug: props.community.slug, spaceSlug: space.slug });

  useSocket({
    channel: {
      type: 'community',
      communityCuid: props.community.cuid,
    },
    event: 'community.space_tree.changed',
    callback: reloadSpaceTree,
  });

  // Another manager changed the community: its name, a setting, the rights of the moderators. The forms keep what the person
  // changed and did not save
  useSocket({
    channel: {
      type: 'community',
      communityCuid: props.community.cuid,
    },
    event: 'community.updated',
    // A yes of a member changes it too: whichever live event comes first, `readAgain` knows what to say
    callback: () => readAgain(['community', 'permissions', 'closed_gates']),
  });

  // The members or the invitations changed (#1242): the member lists load again
  const [membersVersion, setMembersVersion] = useState(0);
  useSocket({
    channel: {
      type: 'community',
      communityCuid: props.community.cuid,
    },
    event: 'community.members.changed',
    callback: () => {
      setMembersVersion((version) => version + 1);
      // The question can come from another tab
      if (props.permissions.canTransferOwnership) {
        readAgain(OWNER_PROPS);
      } else {
        readPlacesAgain();
      }
    },
  });

  const canManageMembers = props.permissions.canAddCommunityMembers;
  const canManageInviteLinks = props.permissions.canManageInviteLinks === true && props.community.visibility !== 'personal';

  // Member tags (#1389): no event tells the page, so each section tells the other one. A tag put on a member changes
  // the counts of the tags; a renamed or deleted tag changes the rows of the members
  const [memberTagsVersion, setMemberTagsVersion] = useState(0);
  const [membersTagsVersion, setMembersTagsVersion] = useState(0);
  const canSeeMemberTags = props.permissions.canViewMemberTags;

  // The access groups changed (#1241): the list loads again
  const [accessGroupsVersion, setAccessGroupsVersion] = useState(0);
  useSocket({
    channel: {
      type: 'community',
      communityCuid: props.community.cuid,
    },
    event: 'community.access_groups.changed',
    callback: () => setAccessGroupsVersion((version) => version + 1),
  });
  // The event does not come to the page that made the change: "New members" and "Access groups" tell each other (#1398)
  const accessGroupsChanged = () => setAccessGroupsVersion((version) => version + 1);
  // The delete of a group, and a right or a role that goes, end the live connections (ADR 0075), so their events can miss this
  // page: after a new connection, everything that an event loads here loads again. A connection that drops many times loads it
  // once per SHELL_RELOAD_GAP_MS at most, as the shell of the other pages
  useSocketReconnected(
    useSpacedRun((done) => {
      accessGroupsChanged();
      setMembersVersion((version) => version + 1);
      readAgain(EVERY_PROP, done);
    }, SHELL_RELOAD_GAP_MS),
  );
  const canSeeAccessGroups = props.permissions.canManageAccessGroups || props.permissions.canManageAccessGroupMembers;

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: props.community.name,
      href: route(COMMUNITY_URL, { communitySlug: props.community.slug }),
    },
    { label: 'Settings', icon: <FaGear /> },
  ];

  const layout = {
    contentWidth: 'form',
    browserPageTitle: `${props.community.name} - Settings`,
    breadcrumbItems,
    breadcrumbHome: breadcrumbHome(),
    titleInContent: true,
  } as const;
  if (isOut && handover.newOwner !== null) {
    return (
      <AppLayout {...layout}>
        <GivenAway newOwner={handover.newOwner} community={props.community} />
      </AppLayout>
    );
  }

  return (
    <AppLayout {...layout}>
      <PageHeading className="mb-6">Settings</PageHeading>
      {/* This page has no CommunityShell: the dialog that removes a member gets the rules here (#1480) */}
      <ModerationRulesProvider community={props.community}>
        {props.permissions.canUpdateCommunity && (
          <>
            <UpdateCommunityForm
              community={props.community}
              onSaved={() => router.reload({ only: ['community', 'closed_gates'] })}
              closed={props.closed_gates?.private}
              onRefusedByPlan={readGatesAgain}
            />
            <Divider className="my-10" />
            {/* A personal community has nobody to write to (#1575) */}
            {props.community.visibility !== 'personal' && (
              <>
                <DirectMessagesSetting community={props.community} onSaved={() => router.reload({ only: ['community'] })} />
                <Divider className="my-10" />
              </>
            )}
          </>
        )}

        {/* Owner and admins: who can join (#1486). A personal community has nobody to let in */}
        {props.permissions.canManageJoinPolicy === true && props.community.visibility !== 'personal' && (
          <>
            <JoinPolicySetting
              community={props.community}
              onSaved={() => router.reload({ only: ['community', 'closed_gates'] })}
              closed={props.closed_gates?.invitation}
              onRefusedByPlan={readGatesAgain}
            />
            <Divider className="my-10" />
          </>
        )}

        {/* Owner and admins of a shared community: what every new member gets, and where they land (#1398, ADR 0083) */}
        {props.permissions.canManageOnboarding === true && (
          <>
            <NewMembersSetting
              communityCuid={props.community.cuid}
              spaceGroups={props.spaceGroups}
              refreshKey={accessGroupsVersion}
              onSaved={accessGroupsChanged}
              onOutdated={reloadSpaceTree}
            />
            <Divider className="my-10" />
          </>
        )}

        {/* Owner and admins: search engines and the public spaces (#1487). A personal community has no public space */}
        {props.permissions.canManageIndexing === true && props.community.visibility !== 'personal' && (
          <>
            <IndexingSetting community={props.community} onSaved={() => router.reload({ only: ['community'] })} />
            <Divider className="my-10" />
          </>
        )}

        {/* Owner and admins, on an instance with plans (#1910) */}
        {props.permissions.canViewPlan === true && (
          <>
            <PlanCard community={props.community} />
            <Divider className="my-10" />
          </>
        )}

        {/* Owner and admins: how much the files take (#1909) */}
        {props.permissions.canViewStorage === true && (
          <>
            <StorageCard community={props.community} />
            <Divider className="my-10" />
          </>
        )}

        {props.permissions.canManageSpaces && (
          <SpaceTreeEditor
            communityCuid={props.community.cuid}
            spaceGroups={props.spaceGroups}
            onChanged={reloadSpaceTree}
            spaceHref={spaceHref}
            lockScreenHref={lockScreenHref}
            personalCommunity={props.community.visibility === 'personal'}
            closed={props.closed_gates?.spaces}
          />
        )}

        {props.permissions.canManageModeratorPermissions && (
          <>
            {props.permissions.canManageSpaces && <Divider className="my-10" />}
            <ModeratorPermissionsForm community={props.community} />
          </>
        )}

        {canManageMembers && (
          <>
            {(props.permissions.canManageSpaces || props.permissions.canManageModeratorPermissions) && <Divider className="my-10" />}
            <CommunityMembersManager
              communityCuid={props.community.cuid}
              communitySlug={props.community.slug}
              currentRole={props.currentRole}
              permissions={props.permissions}
              refreshKey={membersVersion + membersTagsVersion}
              grantsRefreshKey={accessGroupsVersion + membersTagsVersion}
              onMemberTagsChanged={() => setMemberTagsVersion((version) => version + 1)}
              full={props.closed_gates?.members}
              fullTeam={props.closed_gates?.team}
              onPlacesChanged={readPlacesAgain}
            />
          </>
        )}

        {/* Invite links (#1391, ADR 0062): the owner and the admins of a shared community, after the members */}
        {canManageInviteLinks && (
          <>
            {(props.permissions.canManageSpaces || props.permissions.canManageModeratorPermissions || canManageMembers) && (
              <Divider className="my-10" />
            )}
            <InviteLinksManager
              communityCuid={props.community.cuid}
              permissions={props.permissions}
              refreshKey={accessGroupsVersion + memberTagsVersion + membersTagsVersion}
              isFull={props.closed_gates?.members !== undefined}
              pausedUntil={props.community.joins_paused_until}
            />
          </>
        )}

        {canSeeMemberTags && (
          <>
            {(props.permissions.canManageSpaces ||
              props.permissions.canManageModeratorPermissions ||
              canManageMembers ||
              canManageInviteLinks) && <Divider className="my-10" />}
            <MemberTagsManager
              communityCuid={props.community.cuid}
              permissions={props.permissions}
              refreshKey={memberTagsVersion}
              onChanged={() => setMembersTagsVersion((version) => version + 1)}
            />
          </>
        )}

        {canSeeAccessGroups && (
          <>
            {(props.permissions.canManageSpaces ||
              props.permissions.canManageModeratorPermissions ||
              canManageMembers ||
              canSeeMemberTags) && <Divider className="my-10" />}
            <AccessGroupsManager
              communityCuid={props.community.cuid}
              permissions={props.permissions}
              refreshKey={accessGroupsVersion}
              onChanged={accessGroupsChanged}
            />
          </>
        )}

        {props.permissions.canTransferOwnership && (
          <>
            <Divider className="my-10" />
            <TransferOwnershipForm
              communityCuid={props.community.cuid}
              communityName={props.community.name}
              refreshKey={membersVersion}
              offer={props.ownershipOffer ?? null}
              ended={props.endedOwnershipOffer ?? null}
              onChanged={() => readAgain(OWNER_PROPS)}
              twoFactor={secondFactorIsOn(page.props.auth.user)}
              hasPlans={props.closed_gates !== undefined}
            />
          </>
        )}

        {handover.newOwner !== null && (
          <>
            <Divider className="my-10" />
            <HandoverNotice newOwner={handover.newOwner} communityName={props.community.name} />
          </>
        )}

        {(props.permissions.canManageSpaces ||
          props.permissions.canManageModeratorPermissions ||
          canManageMembers ||
          canSeeMemberTags ||
          canSeeAccessGroups) &&
          props.permissions.canDeleteCommunity && <Divider className="my-10" />}

        {props.permissions.canDeleteCommunity && (
          <DeleteCommunityForm communityCuid={props.community.cuid} communityName={props.community.name} />
        )}
      </ModerationRulesProvider>
    </AppLayout>
  );
}
