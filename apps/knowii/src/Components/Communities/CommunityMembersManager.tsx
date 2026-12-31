import { useCallback, useEffect, useRef, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { Link } from '@inertiajs/react';
import type {
  AssignableCommunityRole,
  CommunityInvitation,
  InvitationAccessGroup,
  CommunityInvitationForm,
  CommunityJoinBlock,
  CommunityMember,
  CommunityPermissions,
  CommunityRole,
  MemberRemovalInput,
  MemberTag,
  Pagination,
  PlanNotice,
} from '@knowii/common';
import {
  canActOnRole,
  COMMUNITY_MEMBERS_PAGE_SIZE,
  COMMUNITY_ROLE_LABELS,
  communityInvitationFormSchema,
  grantableRoles,
  INVITATION_IMPORTS_URL,
  INVITATIONS_PAGE_SIZE,
  knowiiApiClient,
  MEMBER_URL,
  useAppData,
} from '@knowii/common';
import { FaEyeSlash, FaMagnifyingGlass, FaTags, FaUserLock, FaUserMinus, FaUserPlus, FaUsers, FaXmark } from 'react-icons/fa6';
import {
  Avatar,
  Badge,
  Button,
  Card,
  CardBody,
  CardHeader,
  EmptyState,
  ConfirmDialog,
  focusInView,
  InputError,
  InputLabel,
  LinkButton,
  LoadError,
  LoadMoreButton,
  RelativeTime,
  Select,
  Skeleton,
  TextInput,
  useFocusAfterRender,
  sentence,
} from '@/Components/ui';
import { MemberTagList } from '@/Components/Members/MemberTagList';
import { HiddenFromListBadge } from '@/Components/Members/HiddenFromListBadge';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { MemberTagsDialog } from './MemberTagsDialog';
import { RemoveMemberDialog } from './RemoveMemberDialog';
import type { InvitationGrants } from './InvitationGrantsPicker';
import { InvitationGrantsPicker, NO_INVITATION_GRANTS } from './InvitationGrantsPicker';
import { daysError, daysOf } from './AccessEnd';
import { PLAN_REFUSAL_WORDS, planNoticeOf } from './plan-refusal-words';
import { PlanRefusalAlert, PlanRefusals } from './PlanRefusal';
import { INVITATION_EMAIL_ID, INVITATION_WORDS } from './invitation-words';
import { useFullQuestion } from './use-full-question';
import { wordsBesideFields } from '@/refusal-words';

export interface CommunityMembersManagerProps {
  communityCuid: string;
  communitySlug: string;
  /**
   * The role of the current user: the screen offers only the roles below it (#1242)
   */
  currentRole: CommunityRole;
  permissions: Pick<CommunityPermissions, 'canAddCommunityMembers' | 'canUpdateCommunityMembers' | 'canRemoveCommunityMembers'> &
    Partial<Pick<CommunityPermissions, 'canAssignMemberTags' | 'canManageAccessGroupMembers' | 'canRemoveMembersForContent'>>;
  /**
   * Changes when the members or the invitations changed elsewhere (real-time event): the lists load again
   */
  refreshKey?: number;
  /**
   * Changes when the access groups or the member tags of the community changed: the choices of the invitation form
   * load again (#1390)
   */
  grantsRefreshKey?: number;
  /**
   * After a tag was put on a member or taken off (#1389): the section "Member tags" counts again
   */
  onMemberTagsChanged?: () => void;
  /**
   * The plan of the community has no free place for one more member (#1910). To invite somebody still works
   */
  full?: PlanNotice | undefined;
  /**
   * The same for one more admin or moderator. Everybody keeps the role, and a new member still comes in
   */
  fullTeam?: PlanNotice | undefined;
  /**
   * After a removal, a new role or a role that the plan refused in the list: a place can be free again, or the last one is taken. A
   * refused invitation says it at its role, and the page does not move
   */
  onPlacesChanged?: () => void;
}

const SEARCH_DELAY_MS = 250;

// The rows that hold the place of a list while it loads
const MEMBERS_SKELETON_ROWS = 4;
const INVITATIONS_SKELETON_ROWS = 2;

/**
 * Member management (#1242): invite by email, change roles and remove members, within the role hierarchy of ADR 0017.
 * The screen hides what the current user may not do; the API checks every action again.
 */
export function CommunityMembersManager({
  communityCuid,
  communitySlug,
  currentRole,
  permissions,
  refreshKey = 0,
  grantsRefreshKey = 0,
  onMemberTagsChanged,
  full,
  fullTeam,
  onPlacesChanged,
}: CommunityMembersManagerProps) {
  const { showToast } = useAppData();
  const roles = grantableRoles(currentRole);
  const canInvite = permissions.canAddCommunityMembers && roles.length > 0;

  const [members, setMembers] = useState<CommunityMember[]>([]);
  // Null until the first members are there: then a failed load takes the place of the list (#1588)
  const [pagination, setPagination] = useState<Pagination | null>(null);
  const [loading, setLoading] = useState(true);
  const [membersFailed, setMembersFailed] = useState(false);
  const [query, setQuery] = useState('');
  const [invitations, setInvitations] = useState<CommunityInvitation[]>([]);
  const [invitationsState, setInvitationsState] = useState<'loading' | 'failed' | 'retrying' | 'ready'>('loading');
  // The pending invitations load one page at a time (#1390): a file adds up to 1000 of them
  const [invitationsNext, setInvitationsNext] = useState<number | null>(null);
  const [loadingInvitations, setLoadingInvitations] = useState(false);
  const [invitationsStatus, setInvitationsStatus] = useState('');
  // The first invitations came, as for the members (`hasMembers`)
  const hasInvitations = useRef(false);
  const invitationsRef = useRef<HTMLUListElement>(null);
  const focusAfterRender = useFocusAfterRender();
  // What the invitation gives at the join (#1390): the choices of the community, and the choice of the form
  const canGiveAccessGroups = permissions.canManageAccessGroupMembers === true;
  const canGiveMemberTags = permissions.canAssignMemberTags === true;
  const [grantChoices, setGrantChoices] = useState<{
    accessGroups: (InvitationAccessGroup & { isForNewMembers: boolean })[];
    memberTags: MemberTag[];
  }>({
    accessGroups: [],
    memberTags: [],
  });
  // They did not come: never a form that offers nothing without a word (#1595)
  const [choicesError, setChoicesError] = useState('');
  // What the plan says about the role of the invitation, until another choice
  const [teamRefusal, setTeamRefusal] = useState<PlanNotice | null>(null);
  const [retryingChoices, setRetryingChoices] = useState(false);
  const [choiceTries, setChoiceTries] = useState(0);
  const [grants, setGrants] = useState<InvitationGrants>(NO_INVITATION_GRANTS);
  const [grantsError, setGrantsError] = useState('');
  const [joinBlocks, setJoinBlocks] = useState<CommunityJoinBlock[]>([]);
  const [pendingRemoval, setPendingRemoval] = useState<CommunityMember | null>(null);
  // The name stays in the dialog while it closes
  const [removalName, setRemovalName] = useState('');
  const [busy, setBusy] = useState(false);
  // The member whose tags the dialog shows (#1389)
  const [taggedMember, setTaggedMember] = useState<CommunityMember | null>(null);
  const requestId = useRef(0);
  // The first members came: a load that fails after that keeps them, and a toast says so
  const hasMembers = useRef(false);
  // The row that gets the focus once the removal dialog is closed, or the title of the list ('title'): the button that
  // opened the dialog is gone with its row
  const focusAfterRemoval = useRef<string | null>(null);
  const membersRef = useRef<HTMLUListElement>(null);
  const titleRef = useRef<HTMLSpanElement>(null);

  const loadMembers = useCallback(
    async (offset: number, search: string) => {
      const id = ++requestId.current;
      setLoading(true);
      const result = await knowiiApiClient.communities.members.list(communityCuid, COMMUNITY_MEMBERS_PAGE_SIZE, offset, search);
      // A newer search started meanwhile: drop this answer
      if (id !== requestId.current) {
        return;
      }
      setLoading(false);
      setMembersFailed(!result.ok);
      if (!result.ok) {
        if (hasMembers.current) {
          showToast({ severity: 'error', summary: result.message });
        }
        return;
      }
      hasMembers.current = true;
      setMembers((current) => (offset === 0 ? result.data.items : [...current, ...result.data.items]));
      setPagination(result.data.pagination);
    },
    [communityCuid, showToast],
  );

  const takeInvitations = useCallback(
    (result: Awaited<ReturnType<typeof knowiiApiClient.communities.invitations.list>>) => {
      if (result.ok) {
        hasInvitations.current = true;
        setInvitations(result.data.items);
        setInvitationsNext(result.data.pagination.nextOffset ?? null);
        setInvitationsState('ready');
      } else if (hasInvitations.current) {
        showToast({ severity: 'error', summary: result.message });
      } else {
        setInvitationsState('failed');
      }
    },
    [showToast],
  );

  // How many times this screen asked for the invitations again
  const [invitationsAsked, setInvitationsAsked] = useState(0);
  const loadInvitations = () => setInvitationsAsked((count) => count + 1);

  const loadMoreInvitations = async () => {
    if (invitationsNext === null || loadingInvitations) {
      return;
    }
    setLoadingInvitations(true);
    const pressed = document.activeElement;
    const result = await knowiiApiClient.communities.invitations.list(communityCuid, INVITATIONS_PAGE_SIZE, invitationsNext);
    setLoadingInvitations(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    // An invitation can move between two loads when the list changes on the server: never two rows for one invitation
    const added = result.data.items.filter((item) => !invitations.some((shown) => shown.cuid === item.cuid));
    setInvitations((current) => [...current, ...added.filter((item) => !current.some((shown) => shown.cuid === item.cuid))]);
    setInvitationsNext(result.data.pagination.nextOffset ?? null);
    setInvitationsStatus(INVITATION_WORDS.loaded(added.length));
    const first = added[0];
    if (first && document.activeElement === pressed) {
      // The button may go away with the last page: the reader continues on the first new row
      focusAfterRender(() =>
        Array.from(invitationsRef.current?.querySelectorAll<HTMLElement>('[data-invitation]') ?? []).find(
          (row) => row.dataset['invitation'] === first.cuid,
        ),
      );
    }
  };

  // "Invite people" on the home of the community opens the page here (#1575): the field gets the focus once, so that a keyboard
  // user does not tab through the forms above it
  useEffect(() => {
    if (window.location.hash === `#${INVITATION_EMAIL_ID}`) {
      document.getElementById(INVITATION_EMAIL_ID)?.focus();
    }
  }, []);

  useEffect(() => {
    const timer = setTimeout(() => void loadMembers(0, query.trim()), query === '' ? 0 : SEARCH_DELAY_MS);
    return () => clearTimeout(timer);
  }, [loadMembers, query, refreshKey]);

  useEffect(() => {
    if (!permissions.canAddCommunityMembers) {
      return;
    }
    let active = true;
    void knowiiApiClient.communities.invitations.list(communityCuid, INVITATIONS_PAGE_SIZE, 0).then((result) => {
      if (active) {
        takeInvitations(result);
      }
    });
    return () => {
      active = false;
    };
  }, [communityCuid, permissions.canAddCommunityMembers, refreshKey, invitationsAsked, takeInvitations]);

  // The groups and the tags that an invitation can give (#1390): only for the people who may give them
  useEffect(() => {
    if (!canInvite || (!canGiveAccessGroups && !canGiveMemberTags)) {
      return;
    }
    let active = true;
    void Promise.all([
      canGiveAccessGroups ? knowiiApiClient.communities.accessGroups.list(communityCuid) : null,
      canGiveMemberTags ? knowiiApiClient.communities.memberTags.list(communityCuid) : null,
    ]).then(([groups, tags]) => {
      if (!active) {
        return;
      }
      setRetryingChoices(false);
      setChoicesError(INVITATION_WORDS.choicesNotLoaded(groups?.ok === false, tags?.ok === false));
      setGrantChoices({
        accessGroups: groups?.ok
          ? groups.data.map((group) => ({ cuid: group.cuid, name: group.name, isForNewMembers: group.for_new_members }))
          : [],
        memberTags: tags?.ok ? tags.data : [],
      });
    });
    return () => {
      active = false;
    };
  }, [communityCuid, canInvite, canGiveAccessGroups, canGiveMemberTags, grantsRefreshKey, choiceTries]);

  // The people whom a manager removed cannot join again by themselves (#1486): the managers of the members lift it
  const loadJoinBlocks = useCallback(async () => {
    if (!permissions.canRemoveCommunityMembers) {
      return;
    }
    const result = await knowiiApiClient.communities.members.joinBlocks(communityCuid);
    if (result.ok) {
      setJoinBlocks(result.data);
    }
  }, [communityCuid, permissions.canRemoveCommunityMembers]);

  useEffect(() => {
    if (!permissions.canRemoveCommunityMembers) {
      return;
    }
    let active = true;
    void knowiiApiClient.communities.members.joinBlocks(communityCuid).then((result) => {
      if (active && result.ok) {
        setJoinBlocks(result.data);
      }
    });
    return () => {
      active = false;
    };
  }, [communityCuid, permissions.canRemoveCommunityMembers, refreshKey]);

  const form = useForm<CommunityInvitationForm>({
    resolver: zodResolver(communityInvitationFormSchema),
    defaultValues: { email: '', role: 'member' },
  });
  const { errors } = form.formState;
  const { ask, question } = useFullQuestion();

  const onInvite = form.handleSubmit(async (data) => {
    setTeamRefusal(null);
    const lengthProblem = grants.accessGroups.length > 0 ? daysError(grants.length) : null;
    setGrantsError(lengthProblem ?? '');
    if (lengthProblem !== null) {
      return;
    }
    if (full) {
      // Empty for the next one, or with the reason of a refusal
      ask({ label: INVITATION_WORDS.invite, send: () => invite(data), focusAfter: () => document.getElementById(INVITATION_EMAIL_ID) });
      return;
    }
    await invite(data);
  });

  const invite = async (data: CommunityInvitationForm): Promise<void> => {
    const result = await knowiiApiClient.communities.invitations.create(communityCuid, {
      ...data,
      access_groups: grants.accessGroups,
      member_tags: grants.memberTags,
      access_days: grants.accessGroups.length > 0 ? daysOf(grants.length) : null,
    });
    if (!result.ok) {
      setTeamRefusal(planNoticeOf(result));
      const beside = wordsBesideFields(result, (field, message) => {
        if (field === 'email' || field === 'role') {
          form.setError(field, { message });
          return true;
        }
        // "access_groups.0" is one of the groups
        if (/^(access_groups|access_days|member_tags)(\.|$)/.test(field)) {
          setGrantsError(message);
          return true;
        }
        return false;
      });
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    // The form stays on the page: the focus goes back in the email field, for the next invitation (#1618). Before the
    // reset: the reset removes the fields until the next render, and setFocus finds no field then.
    form.setFocus('email');
    form.reset({ email: '', role: data.role });
    setGrants(NO_INVITATION_GRANTS);
    showToast({ severity: 'success', summary: `Invitation sent to ${result.data.email}` });
    loadInvitations();
  };

  // The team has more people than the plan has places (#1910): who loses the role cannot get it back. An admin who becomes a moderator
  // stays in the team
  const [lastRole, setLastRole] = useState<CommunityMember | null>(null);
  const chooseRole = (member: CommunityMember, role: AssignableCommunityRole) => {
    if (role === 'member' && member.role !== 'member' && fullTeam?.is_over === true) {
      setLastRole(member);
      return;
    }
    void changeRole(member, role);
  };

  const changeRole = async (member: CommunityMember, role: AssignableCommunityRole) => {
    if (role === member.role) {
      return;
    }
    const result = await knowiiApiClient.communities.members.updateRole(communityCuid, member.cuid, role);
    if (!result.ok) {
      const { plan_url: planUrl } = planNoticeOf(result) ?? {};
      showToast({
        severity: 'error',
        summary: result.message,
        ...(planUrl === undefined ? {} : { action: { label: PLAN_REFUSAL_WORDS.seePlans, href: planUrl } }),
      });
      if (result.isOfPlan) {
        onPlacesChanged?.();
      }
      return;
    }
    setMembers((current) => current.map((item) => (item.cuid === member.cuid ? result.data : item)));
    showToast({ severity: 'success', summary: sentence`${member.name} is now ${COMMUNITY_ROLE_LABELS[role].toLowerCase()}` });
    onPlacesChanged?.();
  };

  const confirmRemoval = async (reason: MemberRemovalInput | null): Promise<RemovalErrors | void> => {
    if (!pendingRemoval) {
      return;
    }
    setBusy(true);
    const result = await knowiiApiClient.communities.members.remove(communityCuid, pendingRemoval.cuid, reason ?? {});
    setBusy(false);
    if (!result.ok) {
      const errors = removalErrorsOf(result.errors);
      if (errors) {
        return errors;
      }
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    showToast({ severity: 'success', summary: sentence`${pendingRemoval.name} was removed` });
    const index = members.findIndex((item) => item.cuid === pendingRemoval.cuid);
    focusAfterRemoval.current = (members[index + 1] ?? members[index - 1])?.cuid ?? 'title';
    setMembers((current) => current.filter((item) => item.cuid !== pendingRemoval.cuid));
    setPendingRemoval(null);
    void loadJoinBlocks();
    onPlacesChanged?.();
  };

  const afterRemovalDialog = () => {
    setRemovalName('');
    const target = focusAfterRemoval.current;
    focusAfterRemoval.current = null;
    if (target !== null) {
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      window.setTimeout(() => {
        const rows = Array.from(membersRef.current?.querySelectorAll<HTMLElement>('[data-member]') ?? []);
        const element = rows.find((row) => row.dataset['member'] === target) ?? titleRef.current;
        if (element) {
          focusInView(element);
        }
      }, 0);
    }
  };

  const liftJoinBlock = async (block: CommunityJoinBlock) => {
    const result = await knowiiApiClient.communities.members.liftJoinBlock(communityCuid, block.cuid);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    setJoinBlocks((current) => current.filter((item) => item.cuid !== block.cuid));
    showToast({ severity: 'success', summary: sentence`${block.name} may join again` });
  };

  const cancelInvitation = async (invitation: CommunityInvitation) => {
    const result = await knowiiApiClient.communities.invitations.cancel(communityCuid, invitation.cuid);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    setInvitations((current) => current.filter((item) => item.cuid !== invitation.cuid));
    showToast({ severity: 'success', summary: `Invitation to ${invitation.email} cancelled` });
  };

  const changeTags = (memberCuid: string, tags: MemberTag[]) => {
    setMembers((current) => current.map((item) => (item.cuid === memberCuid ? { ...item, tags } : item)));
    setTaggedMember((current) => (current?.cuid === memberCuid ? { ...current, tags } : current));
    onMemberTagsChanged?.();
  };

  const roleOptions = roles.map((role) => ({ value: role, label: COMMUNITY_ROLE_LABELS[role] }));

  return (
    <div className="flex flex-col gap-6">
      <Card aria-labelledby="members-title">
        <CardHeader
          title={
            <span id="members-title" ref={titleRef} tabIndex={-1}>
              Members
            </span>
          }
          icon={<FaUsers aria-hidden="true" />}
        />
        <CardBody className="flex flex-col gap-6">
          <PlanRefusals notices={[full, fullTeam]} inForm />
          {canInvite && (
            <form
              onSubmit={onInvite}
              noValidate
              className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-start"
              aria-label="Invite a member"
            >
              <div className="flex-1">
                <InputLabel htmlFor={INVITATION_EMAIL_ID}>Invite by email</InputLabel>
                <Controller
                  name="email"
                  control={form.control}
                  render={({ field }) => (
                    <TextInput
                      id={INVITATION_EMAIL_ID}
                      type="email"
                      autoComplete="off"
                      wrapperClassName="mt-1"
                      placeholder="name@example.com"
                      {...field}
                      invalid={!!errors.email}
                      aria-describedby={errors.email ? 'invitation-email-error' : undefined}
                    />
                  )}
                />
                <InputError id="invitation-email-error" className="mt-2" message={errors.email?.message} />
              </div>
              <div className="sm:w-44">
                <InputLabel htmlFor="invitation-role">Role</InputLabel>
                <Controller
                  name="role"
                  control={form.control}
                  render={({ field }) => (
                    <Select<AssignableCommunityRole>
                      id="invitation-role"
                      className="mt-1"
                      options={roleOptions}
                      value={field.value}
                      onChange={field.onChange}
                      invalid={!!errors.role}
                      aria-describedby={errors.role ? 'invitation-role-error' : undefined}
                    />
                  )}
                />
              </div>
              {/* On a wide screen under the whole row: the sentence about the plan is longer than the list */}
              {errors.role && teamRefusal && !fullTeam ? (
                <PlanRefusalAlert id="invitation-role-error" notice={teamRefusal} className="sm:order-last sm:basis-full" />
              ) : (
                <InputError
                  id="invitation-role-error"
                  className="sm:order-last sm:basis-full"
                  // The box over the form has the number already
                  message={errors.role && teamRefusal ? INVITATION_WORDS.roleNeedsPlace : errors.role?.message}
                />
              )}
              <InvitationGrantsPicker
                className="sm:mt-7"
                accessGroups={grantChoices.accessGroups}
                memberTags={grantChoices.memberTags}
                canGiveAccessGroups={canGiveAccessGroups}
                canGiveMemberTags={canGiveMemberTags}
                canChooseLength
                value={grants}
                accessGroupNote={(group) =>
                  grantChoices.accessGroups.some((one) => one.cuid === group.cuid && one.isForNewMembers)
                    ? { text: 'Every new member gets this group, without an end.', canCheck: true }
                    : null
                }
                onChange={(value) => {
                  setGrants(value);
                  setGrantsError('');
                }}
              />
              <Button type="submit" className="sm:mt-7" loading={form.formState.isSubmitting} leftIcon={<FaUserPlus aria-hidden="true" />}>
                {INVITATION_WORDS.invite}
              </Button>
              {grantsError !== '' && <InputError className="basis-full" message={grantsError} />}
              {choicesError !== '' && (
                <div className="basis-full">
                  <LoadError
                    message={choicesError}
                    retrying={retryingChoices}
                    onRetry={() => {
                      setRetryingChoices(true);
                      setChoiceTries((all) => all + 1);
                    }}
                    focusAfterLoad={() => document.getElementById(INVITATION_EMAIL_ID)}
                  />
                </div>
              )}
            </form>
          )}

          <div>
            <TextInput
              type="search"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Search by name or username"
              aria-label="Search the members"
              icon={<FaMagnifyingGlass aria-hidden="true" />}
            />
          </div>

          {pagination === null ? (
            membersFailed ? (
              <LoadError
                message="The members did not load."
                retrying={loading}
                onRetry={() => void loadMembers(0, query.trim())}
                focusAfterLoad={() => titleRef.current}
              />
            ) : (
              <Skeleton label="Loading the members" rows={MEMBERS_SKELETON_ROWS} avatar />
            )
          ) : !loading && members.length === 0 ? (
            <EmptyState size="inline" title={query === '' ? 'No members yet' : 'No member matches this search'} />
          ) : (
            <ul ref={membersRef} className="flex flex-col divide-y divide-border" aria-label="Members" aria-busy={loading}>
              {members.map((member) => {
                const manageable = canActOnRole(currentRole, member.role);
                const canChangeRole = permissions.canUpdateCommunityMembers && manageable;
                const canRemove = permissions.canRemoveCommunityMembers && manageable;
                return (
                  <li
                    key={member.cuid}
                    data-member={member.cuid}
                    tabIndex={-1}
                    className="flex flex-wrap items-center gap-3 py-3 focus-visible:outline-2 focus-visible:outline-primary"
                  >
                    <Avatar name={member.name} imageUrl={member.avatar_url} size="sm" />
                    <div className="flex min-w-0 flex-1 basis-48 flex-col">
                      <Link
                        dir="auto"
                        href={route(MEMBER_URL, { communitySlug, username: member.username })}
                        className="truncate font-bold text-primary hover:underline"
                      >
                        {member.name}
                      </Link>
                      <span className="truncate text-sm text-muted">@{member.username}</span>
                      {/* The other members do not find this member in the member list (#1466) */}
                      {!member.in_member_list && (
                        <span className="mt-1">
                          <HiddenFromListBadge />
                        </span>
                      )}
                      <MemberTagList tags={member.tags} className="mt-1" />
                    </div>
                    {permissions.canAssignMemberTags === true && (
                      <Button
                        variant="ghost"
                        size="sm"
                        iconOnly
                        aria-label={`Tags of ${member.name}`}
                        title={`Tags of ${member.name}`}
                        onClick={() => setTaggedMember(member)}
                      >
                        <FaTags aria-hidden="true" />
                      </Button>
                    )}
                    {canChangeRole ? (
                      <Select<AssignableCommunityRole>
                        className="w-40"
                        size="sm"
                        // The list shows the role: its name holds it too (WCAG 2.5.3)
                        aria-label={`Role of ${member.name}`}
                        options={roleOptions}
                        value={member.role === 'owner' ? null : member.role}
                        onChange={(role) => chooseRole(member, role)}
                      />
                    ) : (
                      <Badge>{COMMUNITY_ROLE_LABELS[member.role]}</Badge>
                    )}
                    {canRemove && (
                      <Button
                        variant="ghost"
                        size="sm"
                        iconOnly
                        aria-label={`Remove ${member.name}`}
                        title={`Remove ${member.name}`}
                        onClick={() => {
                          setRemovalName(member.name);
                          setPendingRemoval(member);
                        }}
                      >
                        <FaUserMinus aria-hidden="true" />
                      </Button>
                    )}
                  </li>
                );
              })}
            </ul>
          )}

          {pagination?.nextOffset != null && (
            <LoadMoreButton loading={loading} onClick={() => void loadMembers(pagination.nextOffset ?? 0, query.trim())}>
              Load more
            </LoadMoreButton>
          )}
        </CardBody>
      </Card>

      {permissions.canAddCommunityMembers && (
        <Card aria-labelledby="invitations-title">
          <CardHeader
            title={
              <span id="invitations-title" tabIndex={-1}>
                Pending invitations
              </span>
            }
            icon={<FaUserPlus aria-hidden="true" />}
          />
          <CardBody>
            {full && invitations.length > 0 && <p className="mb-3 text-sm">{INVITATION_WORDS.pendingFull}</p>}
            {fullTeam && invitations.some((invitation) => invitation.role !== 'member') && (
              <p className="mb-3 text-sm">{INVITATION_WORDS.fullTeam}</p>
            )}
            {invitationsState === 'loading' ? (
              <Skeleton label="Loading the pending invitations" rows={INVITATIONS_SKELETON_ROWS} />
            ) : invitationsState !== 'ready' ? (
              <LoadError
                message="The pending invitations did not load."
                retrying={invitationsState === 'retrying'}
                onRetry={() => {
                  setInvitationsState('retrying');
                  loadInvitations();
                }}
                focusAfterLoad={() => document.getElementById('invitations-title')}
              />
            ) : invitations.length === 0 ? (
              <EmptyState size="inline" title="No pending invitations" description={INVITATION_WORDS.pendingEmpty} />
            ) : (
              <ul ref={invitationsRef} className="flex flex-col divide-y divide-border" aria-label="Pending invitations">
                {invitations.map((invitation) => (
                  <li
                    key={invitation.cuid}
                    data-invitation={invitation.cuid}
                    tabIndex={-1}
                    className="flex flex-wrap items-center gap-3 py-3 focus-visible:outline-2 focus-visible:outline-primary"
                  >
                    <div className="flex min-w-0 flex-1 basis-48 flex-col">
                      <span className="truncate font-bold">{invitation.email}</span>
                      <span className="text-sm text-muted">
                        {COMMUNITY_ROLE_LABELS[invitation.role]}, sent <RelativeTime date={invitation.created_at} />{' '}
                        {invitation.is_expired && (
                          <span className="ml-1">
                            <Badge>Expired</Badge>
                          </span>
                        )}
                      </span>
                      {invitation.access_groups.length > 0 && (
                        <span className="text-sm break-words text-muted">
                          {INVITATION_WORDS.pendingAccessGroups(
                            invitation.access_groups.map((group) => group.name).join(', '),
                            invitation.access_days,
                          )}
                        </span>
                      )}
                      <MemberTagList tags={invitation.member_tags} className="mt-1" />
                      {/* The choice that the invitation carries (ADR 0079, #1795): in words, the icon is a decoration */}
                      {invitation.hidden_from_member_list && (
                        <span className="mt-1 inline-flex items-center gap-1.5 text-sm break-words text-muted">
                          <FaEyeSlash aria-hidden="true" className="shrink-0" />
                          {INVITATION_WORDS.pendingHidden}
                        </span>
                      )}
                      {/* A report of the mail provider on the invitation email (#1478): in words, not only a color */}
                      {invitation.bounce_type !== null && (
                        <span className="mt-1 text-sm font-bold text-danger-text">
                          {invitation.bounce_type === 'hard' ? INVITATION_WORDS.bounceHard : INVITATION_WORDS.bounceSoft}
                        </span>
                      )}
                    </div>
                    {roles.includes(invitation.role) && (
                      <Button
                        variant="ghost"
                        size="sm"
                        aria-label={`Cancel the invitation to ${invitation.email}`}
                        onClick={() => void cancelInvitation(invitation)}
                        leftIcon={<FaXmark aria-hidden="true" />}
                      >
                        Cancel
                      </Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
            {invitationsNext !== null && (
              <LoadMoreButton className="mt-3" loading={loadingInvitations} onClick={() => void loadMoreInvitations()}>
                {INVITATION_WORDS.loadMore}
              </LoadMoreButton>
            )}
            <p role="status" aria-live="polite" className="sr-only">
              {invitationsStatus}
            </p>
            <div className="mt-3">
              <LinkButton variant="secondary" size="sm" href={route(INVITATION_IMPORTS_URL, { communitySlug })}>
                {INVITATION_WORDS.importLink}
              </LinkButton>
            </div>
            <p className="mt-3 text-xs text-muted">
              Invitation links work for 7 days, only for an account with the invited email address. Invite again to send a new link.
            </p>
          </CardBody>
        </Card>
      )}

      {permissions.canRemoveCommunityMembers && joinBlocks.length > 0 && (
        <Card aria-labelledby="join-blocks-title">
          <CardHeader title={<span id="join-blocks-title">Removed members</span>} icon={<FaUserLock aria-hidden="true" />} />
          <CardBody>
            <ul className="flex flex-col divide-y divide-border" aria-label="Removed members">
              {joinBlocks.map((block) => (
                <li key={block.cuid} className="flex flex-wrap items-center gap-3 py-3">
                  <Avatar name={block.name} imageUrl={block.avatar_url} size="sm" />
                  <div className="flex min-w-0 flex-1 flex-col">
                    <span dir="auto" className="truncate font-bold">
                      {block.name}
                    </span>
                    <span className="text-sm text-muted">
                      @{block.username}, removed <RelativeTime date={block.removed_at} />
                    </span>
                  </div>
                  <Button
                    variant="secondary"
                    size="sm"
                    aria-label={`May join again: ${block.name}`}
                    onClick={() => void liftJoinBlock(block)}
                  >
                    May join again
                  </Button>
                </li>
              ))}
            </ul>
            <p className="mt-3 text-xs text-muted">
              These people cannot join the community by themselves, even when it is open. An invitation that they accept lets them in too.
            </p>
          </CardBody>
        </Card>
      )}

      {permissions.canAssignMemberTags === true && (
        <MemberTagsDialog communityCuid={communityCuid} member={taggedMember} onClose={() => setTaggedMember(null)} onChange={changeTags} />
      )}

      <RemoveMemberDialog
        open={pendingRemoval !== null}
        name={pendingRemoval?.name ?? removalName}
        mayRemoveForContent={permissions.canRemoveMembersForContent === true}
        busy={busy}
        onClose={() => setPendingRemoval(null)}
        onAfterClose={afterRemovalDialog}
        onRemove={confirmRemoval}
      />

      <ConfirmDialog
        open={lastRole !== null}
        onClose={() => setLastRole(null)}
        title={sentence`Take the role away from ${lastRole?.name ?? ''}?`}
        description="They become a member. You cannot give it back on this plan, because the team has more people than places."
        confirmLabel="Take the role away"
        onConfirm={async () => {
          if (lastRole !== null) {
            await changeRole(lastRole, 'member');
            setLastRole(null);
          }
        }}
      />

      {question}
    </div>
  );
}
