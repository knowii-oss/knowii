import { useId, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community } from '@knowii/common';
import { knowiiApiClient, LOGIN_URL, REGISTER_URL, USER_PROFILE_URL, useAppData, useTypedPage } from '@knowii/common';
import { FaDoorOpen } from 'react-icons/fa6';
import { Button, focusInView, LinkButton, Spinner } from '@/Components/ui';
import {
  HIDDEN_FROM_MEMBER_LIST,
  JOIN_NOTE,
  joinedMessage,
  joinLabel,
  MEMBER_LIST_SECTION_ID,
  MEMBER_LIST_SETTING_LINK,
  signUpToJoinLabel,
} from './membership-texts';
import { NO_ACCESS_BY_INVITATION } from './no-access-texts';

// A label with the name of the community wraps at a phone width
const WRAPPING_LABEL = 'h-auto min-h-10 max-w-full py-2 text-left whitespace-normal wrap-anywhere';

export interface JoinCommunityProps {
  community: Community;
  /**
   * The label of the button. Default: "Join" and the name of the community (#1578)
   */
  label?: string | undefined;
  /**
   * The element that gets the focus once the page is loaded again as a member (the comment field under a post). Default:
   * the title of the page
   */
  focusAfterJoin?: (() => HTMLElement | null | undefined) | undefined;
}

/**
 * The title of the page: the button is gone after the join, so the focus goes to the start of the content. A title is
 * not focusable by itself: it gets tabIndex -1, like the titles that the pages focus after a delete (#1565).
 */
function pageTitle(): HTMLElement | null {
  const title = document.querySelector<HTMLElement>('main h1') ?? document.querySelector<HTMLElement>('h1');
  if (title && !title.hasAttribute('tabindex')) {
    title.tabIndex = -1;
  }
  return title;
}

/**
 * The "Join" button of a signed-in person who is not a member of an open community. It names the community, and the line
 * under it says what a join does (#1578). The join is confirmed by a toast (a status message), and the focus goes to
 * the page that loads again: the button is not there anymore.
 *
 * The button stays enabled while it works (aria-busy and a guard): a disabled button loses the keyboard focus.
 */
function JoinButton({ community, label, focusAfterJoin }: JoinCommunityProps) {
  const { showToast } = useAppData();
  const id = useId();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // The state of a click that is in flight: a second click or Enter does nothing
  const running = useRef(false);
  const noteId = `${id}-note`;
  const errorId = `${id}-error`;

  const join = async () => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(true);
    setError(null);
    const result = await knowiiApiClient.communities.members.join(community.cuid);
    running.current = false;
    setBusy(false);
    if (!result.ok) {
      setError(result.message);
      return;
    }
    // A join that hid the person says so (#1396), with a link to the switch (#1795): the toast stays until it is
    // dismissed, so that the person can read it
    showToast(
      result.data.metadata.hidden_from_member_list
        ? {
            severity: 'success',
            summary: joinedMessage(community.name),
            detail: HIDDEN_FROM_MEMBER_LIST,
            sticky: true,
            action: { label: MEMBER_LIST_SETTING_LINK, href: `${route(USER_PROFILE_URL)}#${MEMBER_LIST_SECTION_ID}` },
          }
        : { severity: 'success', summary: joinedMessage(community.name) },
    );
    // The server answers the member view of the same address: the page loads again, with the spaces of the members.
    // Inertia shows the new page before onSuccess, so the element to focus is there.
    router.reload({
      onSuccess: () => {
        const target = focusAfterJoin?.() ?? pageTitle();
        if (target) {
          focusInView(target);
        }
      },
    });
  };

  return (
    <div className="flex max-w-full flex-col items-start gap-2">
      <Button
        aria-busy={busy}
        aria-describedby={error ? `${noteId} ${errorId}` : noteId}
        onClick={() => void join()}
        className={WRAPPING_LABEL}
      >
        {busy ? <Spinner size="sm" label="Joining" /> : <FaDoorOpen aria-hidden="true" className="shrink-0" />}
        {label ?? joinLabel(community.name)}
      </Button>
      <p id={noteId} className="text-sm text-muted">
        {JOIN_NOTE}
      </p>
      {error && (
        <p id={errorId} role="alert" className="text-sm text-danger-text">
          {error}
        </p>
      )}
    </div>
  );
}

/**
 * The way in of a community (#1486, ADR 0044), for someone who is not a member. In an open community, a signed-in person
 * presses "Join <community>", a visitor gets "Sign up to join <community>" and "Sign in" (the sign-up or the sign-in
 * comes back to the page that they were reading, where one click joins: nothing joins by itself). In a community by
 * invitation, both read that it is by invitation, with no button: an account does not let them in (#1578), and a member
 * signs in with the "Sign in" of the top bar (#1594). Shows nothing for a member.
 *
 * A person whom a manager removed also sees "Join"; the server refuses the join, and its message shows under the button.
 */
export function JoinCommunity({ community, label, focusAfterJoin }: JoinCommunityProps) {
  const user = useTypedPage().props.auth.user;

  if (community.is_member === true) {
    return null;
  }

  if (community.join_policy !== 'open') {
    return <p className="text-sm">{NO_ACCESS_BY_INVITATION}</p>;
  }

  if (!user) {
    return (
      <div className="flex flex-wrap items-center gap-3">
        <LinkButton href={route(LOGIN_URL)} variant="secondary">
          Sign in
        </LinkButton>
        <LinkButton href={route(REGISTER_URL)} className={WRAPPING_LABEL}>
          {signUpToJoinLabel(community.name)}
        </LinkButton>
      </div>
    );
  }

  return <JoinButton community={community} label={label} focusAfterJoin={focusAfterJoin} />;
}
