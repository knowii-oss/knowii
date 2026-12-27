import { useCallback, useEffect, useRef, useState } from 'react';
import type { AccessGroup, AccessGroupMember, Paginated, Pagination } from '@knowii/common';
import { accessEndInWords, COMMUNITY_MEMBERS_PAGE_SIZE, endOfDayIso, knowiiApiClient, useAppData } from '@knowii/common';
import { FaCalendarDay, FaClock, FaUserMinus, FaUserPlus } from 'react-icons/fa6';
import {
  Avatar,
  Badge,
  Button,
  Checkbox,
  cn,
  Dialog,
  focusTargetClasses,
  InputError,
  InputLabel,
  LoadError,
  LoadMoreButton,
  neighbourOf,
  Skeleton,
  TextInput,
  useFocusAfterRemoval,
  useFocusAfterRender,
  useFocusOnRefusal,
  sentence,
} from '@/Components/ui';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { AccessLengthField, ChangeEndDialog, endWords, lastDayError, NO_END, useZone } from './AccessEnd';
import { EndedReasons, howItEnds, ReasonList, RemoveQuestion, whyTheyStay } from './AccessReasons';

const SOON_DAYS = 30;

type LoadState = 'loading' | 'failed' | 'retrying' | 'ready';

/**
 * The answer of the server to a moderator who adds a member by email address
 */
const EMAIL_SELECTOR_MESSAGE = 'Only the owner and the administrators add a member by email address. Use the username.';

/**
 * The next page starts one earlier: a person who was in the list on the server is not there any more, or stands after it
 */
const oneEarlier = (page: Pagination): Pagination => ({
  ...page,
  nextOffset: page.nextOffset === null ? null : Math.max(0, page.nextOffset - 1),
});

/**
 * The people of a page who are not in the list yet: the list of the ends has another order after a change
 */
const notIn = (list: AccessGroupMember[], page: AccessGroupMember[]) =>
  page.filter(({ cuid }) => list.every((shown) => shown.cuid !== cuid));

/**
 * The members of one group (#1241): add a member of the community by username or email, remove members. Only the owner
 * and the admins add by email address: a moderator adds by username.
 */
export function GroupMembersDialog(props: { communityCuid: string; group: AccessGroup | null; byEmail: boolean; onClose: () => void }) {
  const { communityCuid, group, byEmail, onClose } = props;
  const { showToast } = useAppData();
  const [members, setMembers] = useState<AccessGroupMember[]>([]);
  const [state, setState] = useState<LoadState>('loading');
  const [pagination, setPagination] = useState<Pagination | null>(null);
  const [who, setWho] = useState('');
  const [removing, setRemoving] = useState<AccessGroupMember | null>(null);
  const focus = useFocusAfterRemoval(() => document.getElementById('access-group-member'));
  const focusAfterRender = useFocusAfterRender();
  const [error, setError] = useState<string | undefined>(undefined);
  const zone = useZone();
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const [length, setLength] = useState(NO_END);
  const [lengthError, setLengthError] = useState<string | null>(null);
  // "Ends in the next 30 days"
  const [endsBefore, setEndsBefore] = useState<string | null>(null);
  const [changing, setChanging] = useState<{ member: AccessGroupMember; key: number; open: boolean } | null>(null);
  const [adding, setAdding] = useState(false);
  // The next members load ("Show more")
  const [loadingMore, setLoadingMore] = useState(false);
  // The dialog stays mounted from one group to the next (and to no group, when it closes)
  const groupCuid = group?.cuid ?? null;
  const [shownGroupCuid, setShownGroupCuid] = useState(groupCuid);
  if (shownGroupCuid !== groupCuid) {
    // Another group: "Show more" of the group before is not its business
    setShownGroupCuid(groupCuid);
    setLoadingMore(false);
    if (groupCuid !== null) {
      // The members of the group before are not in this one. While the dialog closes, its list stays
      setMembers([]);
      setPagination(null);
      setState('loading');
      setEndsBefore(null);
      setLength(NO_END);
      setLengthError(null);
    }
  }
  // The number of times the open group changed: an answer that comes after a change was asked for the group before, and
  // is not for the group that is open now
  const groupChanges = useRef(0);

  useEffect(() => {
    groupChanges.current += 1;
  }, [groupCuid]);

  // The members are on the screen: a load that fails after that keeps them, and a toast says so
  const shown = useRef(false);
  useEffect(() => {
    shown.current = state === 'ready';
  }, [state]);

  const load = useCallback(
    async (offset: number): Promise<Paginated<AccessGroupMember> | undefined> => {
      if (!group) {
        return undefined;
      }
      const asked = groupChanges.current;
      const result = await knowiiApiClient.communities.accessGroups.members.list(
        communityCuid,
        group.cuid,
        COMMUNITY_MEMBERS_PAGE_SIZE,
        offset,
        endsBefore,
      );
      if (asked !== groupChanges.current) {
        // The group changed before the answer came: these are not the members of the open group
        return undefined;
      }
      if (result.ok) {
        setMembers((current) => (offset === 0 ? result.data.items : [...current, ...notIn(current, result.data.items)]));
        setPagination(result.data.pagination);
        setState('ready');
        return result.data;
      } else if (shown.current) {
        showToast({ severity: 'error', summary: result.message });
      } else {
        setState('failed');
      }
      return undefined;
    },
    [communityCuid, group, showToast, endsBefore],
  );

  const showMore = async (offset: number) => {
    const asked = groupChanges.current;
    setLoadingMore(true);
    const page = await load(offset);
    // After a change of group, the busy state is that of the new group: leave it
    if (asked === groupChanges.current) {
      setLoadingMore(false);
    }
    if (page?.pagination.nextOffset === null) {
      // "Show more" goes away with the last members, and the focus with it: the first new row gets it. When the page brought
      // nobody new (somebody left the group meanwhile), the last row gets it, and without a row the first field
      const row = notIn(members, page.items)[0] ?? members.at(-1);
      focusAfterRender(() =>
        document.activeElement === document.body
          ? ((row && document.getElementById(focus.rowProps(row.cuid).id)) ?? document.getElementById('access-group-member'))
          : null,
      );
    }
  };

  useEffect(() => {
    if (!group) {
      return;
    }
    let active = true;
    void knowiiApiClient.communities.accessGroups.members
      .list(communityCuid, group.cuid, COMMUNITY_MEMBERS_PAGE_SIZE, 0, endsBefore)
      .then((result) => {
        if (!active) {
          return;
        }
        if (result.ok) {
          setMembers(result.data.items);
          setPagination(result.data.pagination);
        }
        setState((current) => (result.ok || current === 'ready' ? 'ready' : 'failed'));
      });
    return () => {
      active = false;
    };
  }, [communityCuid, group, endsBefore]);

  const add = async () => {
    if (!group) {
      return;
    }
    const value = who.trim();
    if (value === '') {
      setError(byEmail ? 'Enter a username or an email address' : 'Enter a username');
      return;
    }
    // An email has a character before the @ (@ada-lovelace is a username)
    const isEmail = /^[^@\s]+@\S+$/.test(value);
    if (isEmail && !byEmail) {
      setError(EMAIL_SELECTOR_MESSAGE);
      return;
    }
    const lengthProblem = lastDayError(length, zone);
    setLengthError(lengthProblem);
    if (lengthProblem !== null) {
      refused();
      return;
    }
    setAdding(true);
    const result = await knowiiApiClient.communities.accessGroups.members.add(communityCuid, group.cuid, {
      ...(isEmail ? { email: value } : { username: value.replace(/^@/, '') }),
      // The answer "Without an end" also takes away the end of a person who was added before
      ends_at: length.hasEnd ? endOfDayIso(length.value, zone) : null,
    });
    setAdding(false);
    if (!result.ok) {
      setError(Object.values(result.errors)[0]?.[0] ?? result.message);
      return;
    }
    setWho('');
    setLength(NO_END);
    setError(undefined);
    // Enter in "Last day": the field goes away with the focus in it. The next person starts at the first field
    focusAfterRender(() => (document.activeElement === document.body ? document.getElementById('access-group-member') : null));
    // By email the server answers without the member, whether a member of the community has the address or not
    showToast(
      result.data
        ? { severity: 'success', summary: sentence`${result.data.name} added to ${group.name}` }
        : {
            severity: 'info',
            summary: 'Address sent',
            detail: sentence`If a member of the community has this address, they are now in ${group.name}.`,
          },
    );
    void load(0);
  };

  // A person who is not in the list any more: the row that takes their place gets the focus
  const takeOut = (cuid: string) => {
    focus.removed(
      neighbourOf(
        members.map((item) => item.cuid),
        cuid,
      ),
    );
    setMembers((current) => current.filter((item) => item.cuid !== cuid));
    setPagination((current) => current && { ...oneEarlier(current), totalCount: Math.max(0, current.totalCount - 1) });
  };

  // The row changes in its place, wherever it is in the list, and keeps the focus
  const changed = (member: AccessGroupMember) => {
    if (endsBefore !== null && (member.ends_at === null || Date.parse(member.ends_at) >= Date.parse(endsBefore))) {
      takeOut(member.cuid);
      return;
    }
    focus.removed(member.cuid);
    setMembers((current) => current.map((item) => (item.cuid === member.cuid ? member : item)));
    if (endsBefore !== null) {
      // By their end, the person can have another place on the server, after the rows that show: one of the next ones moved up
      setPagination((current) => current && oneEarlier(current));
    }
  };

  const remove = async (member: AccessGroupMember) => {
    if (!group) {
      return undefined;
    }
    const result = await knowiiApiClient.communities.accessGroups.members.remove(communityCuid, group.cuid, member.cuid);
    if (!result.ok) {
      // Without an answer of the server, the status is 0
      return result.status === 0 ? `${LOST_CONNECTION.summary}. ${LOST_CONNECTION.detail}` : result.message;
    }
    setRemoving(null);
    const stays = result.data;
    if (stays) {
      // Another reason keeps them in the group, also one that came after this page loaded
      focus.removed(member.cuid);
      setMembers((current) => current.map((item) => (item.cuid === stays.cuid ? stays : item)));
      showToast({ severity: 'info', summary: sentence`${member.name} stays in ${group.name}`, detail: whyTheyStay(stays.reasons) });
      return undefined;
    }
    takeOut(member.cuid);
    showToast({ severity: 'success', summary: sentence`${member.name} removed from ${group.name}` });
    return undefined;
  };

  return (
    <Dialog
      open={group !== null}
      onClose={onClose}
      size="lg"
      title={sentence`Members of ${group?.name ?? ''}`}
      description="These people see the spaces that the group opens. A person stays in the group while one reason holds."
      footer={<Button onClick={onClose}>Close</Button>}
    >
      <form
        noValidate
        ref={fields}
        aria-label="Add a member to the group"
        className="flex flex-col gap-3"
        onSubmit={(event) => {
          event.preventDefault();
          void add();
        }}
      >
        <div>
          <InputLabel htmlFor="access-group-member">{byEmail ? 'Username or email' : 'Username'}</InputLabel>
          <TextInput
            id="access-group-member"
            // The dialog opens to add a member: the field gets the focus
            data-autofocus
            autoComplete="off"
            wrapperClassName="mt-1"
            value={who}
            onChange={(event) => setWho(event.target.value)}
            placeholder={byEmail ? 'ada-lovelace or ada@example.com' : 'ada-lovelace'}
            invalid={!!error}
            aria-describedby={error ? 'access-group-member-error' : undefined}
          />
          <InputError id="access-group-member-error" className="mt-2" message={error} />
        </div>
        <AccessLengthField
          mode="date"
          length={length}
          onChange={(value) => {
            setLength(value);
            setLengthError(null);
          }}
          error={lengthError}
        />
        <Button type="submit" className="sm:self-start" loading={adding} leftIcon={<FaUserPlus aria-hidden="true" />}>
          Add
        </Button>
      </form>

      <label className="mt-5 flex min-h-11 cursor-pointer items-center gap-2 border-t border-border pt-4">
        <Checkbox
          checked={endsBefore !== null}
          onChange={(event) => setEndsBefore(event.target.checked ? new Date(Date.now() + SOON_DAYS * 86_400_000).toISOString() : null)}
        />
        Ends in the next {SOON_DAYS} days
      </label>
      <p role="status" className="sr-only">
        {state === 'ready' && endsBefore !== null
          ? pagination?.totalCount === 1
            ? '1 person'
            : `${pagination?.totalCount ?? 0} people`
          : ''}
      </p>

      {state === 'loading' ? (
        <div className="mt-4">
          <Skeleton label="Loading the members of the group" rows={2} avatar />
        </div>
      ) : state !== 'ready' ? (
        <div className="mt-4">
          <LoadError
            message="The members of this group did not load."
            retrying={state === 'retrying'}
            onRetry={() => {
              setState('retrying');
              void load(0);
            }}
            focusAfterLoad={() => document.getElementById('access-group-member')}
          />
        </div>
      ) : members.length === 0 ? (
        // The last one of the list can go while "Show more" has other people
        pagination?.nextOffset == null && (
          <p className="mt-4 text-sm text-muted">
            {endsBefore === null ? 'No members in this group yet.' : `No access to this group ends in the next ${SOON_DAYS} days.`}
          </p>
        )
      ) : (
        <ul className="mt-4 flex flex-col divide-y divide-border" aria-label={`Members of ${group?.name ?? ''}`}>
          {members.map((member) => (
            <li key={member.cuid} {...focus.rowProps(member.cuid)} className={cn('flex items-start gap-3 py-3', focusTargetClasses)}>
              <Avatar name={member.name} imageUrl={member.avatar_url} size="sm" />
              <div className="flex min-w-0 flex-1 flex-col gap-1">
                <div className="flex min-w-0 items-start gap-2">
                  <div className="flex min-w-0 flex-1 flex-col">
                    <span dir="auto" className="font-bold wrap-anywhere">
                      {member.name}
                    </span>
                    <span className="truncate text-sm text-muted">@{member.username}</span>
                    {member.ends_at && (
                      <span className="mt-1 flex">
                        <Badge icon={<FaClock aria-hidden="true" />}>Ends {accessEndInWords(member.ends_at, zone)}</Badge>
                      </span>
                    )}
                  </div>
                  {member.reasons.some((reason) => reason.removable) && (
                    <Button
                      variant="ghost"
                      size="sm"
                      onClick={() => setRemoving(member)}
                      aria-label={`Remove ${member.name} from the group`}
                    >
                      <FaUserMinus aria-hidden="true" />
                      Remove
                    </Button>
                  )}
                </div>
                {/* With one reason, the badge says its end */}
                <ReasonList
                  reasons={member.reasons.length === 1 ? member.reasons.map((reason) => ({ ...reason, ends_at: null })) : member.reasons}
                  label={`Why ${member.name} is in the group`}
                />
                {!member.reasons.some((reason) => reason.removable) && <p className="text-sm text-muted">{howItEnds(member.reasons)}</p>}
                {member.reasons.some((reason) => reason.removable) && (
                  <Button
                    variant="ghost"
                    size="sm"
                    className="-ml-3 self-start"
                    leftIcon={<FaCalendarDay aria-hidden="true" />}
                    aria-label={`${endWords(member)} for ${member.name}`}
                    aria-haspopup="dialog"
                    onClick={() => setChanging((current) => ({ member, key: (current?.key ?? 0) + 1, open: true }))}
                  >
                    {endWords(member)}
                  </Button>
                )}
                {member.ended_reasons.length > 0 && <EndedReasons reasons={member.ended_reasons} />}
              </div>
            </li>
          ))}
        </ul>
      )}
      {pagination?.nextOffset != null && (
        <LoadMoreButton size="sm" loading={loadingMore} onClick={() => void showMore(pagination.nextOffset ?? 0)} className="mt-3">
          Show more
        </LoadMoreButton>
      )}
      {group && changing && (
        <ChangeEndDialog
          key={changing.key}
          communityCuid={communityCuid}
          group={group}
          member={changing.member}
          open={changing.open}
          onClose={() => setChanging((current) => (current ? { ...current, open: false } : null))}
          onAfterClose={focus.onAfterClose}
          onSaved={(member) => {
            changed(member);
            setChanging((current) => (current ? { ...current, open: false } : null));
          }}
        />
      )}
      {group && (
        <RemoveQuestion
          member={removing}
          group={group}
          onClose={() => setRemoving(null)}
          onAfterClose={focus.onAfterClose}
          onConfirm={remove}
        />
      )}
    </Dialog>
  );
}
