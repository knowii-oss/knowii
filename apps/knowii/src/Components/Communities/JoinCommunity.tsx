import { useEffect, useId, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, JoinableCommunity, ToastMessage } from '@knowii/common';
import { HttpStatus, knowiiApiClient, LOGIN_URL, REGISTER_URL, USER_PROFILE_URL, useAppData, useTypedPage } from '@knowii/common';
import { FaDoorOpen } from 'react-icons/fa6';
import { isPlainRefusal, isServerFailure } from '@/Components/Spaces/refused-reload';
import { Button, cn, focusInView, LinkButton, Spinner, useAccountTimeZone } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import {
  closedDoorWords,
  HIDDEN_FROM_MEMBER_LIST,
  JOIN_NOTE,
  joinedMessage,
  joinLabel,
  MEMBER_LIST_SECTION_ID,
  MEMBER_LIST_SETTING_LINK,
  pausedInWords,
  signUpToJoinLabel,
} from './membership-texts';
import { useJoinPauseEnd } from './use-join-pause-end';
import { NO_ACCESS_BY_INVITATION, PROGRAM_LINK_NOT_FOUND } from './no-access-texts';

// A label with the name of the community wraps at a phone width
const WRAPPING_LABEL = 'h-auto min-h-10 max-w-full py-2 text-left whitespace-normal wrap-anywhere';
// The sentence in the place of "Join" holds the name of the community, which can be one long word
const CLOSED_SENTENCE = 'text-sm wrap-anywhere';

// The server refuses a longer `from` (`Landing::MAX_LENGTH`)
const MAX_LENGTH_FROM = 2048;

const pathOfPage = () => window.location.pathname.replace(/(?<=.)\/+$/, '');

/**
 * The page where the person presses "Join", with the question of a link to the search or to the members
 */
function pageWithQuestion(): string {
  const question = new URLSearchParams(window.location.search).get('query');
  const address = question === null ? '' : `${pathOfPage()}?query=${encodeURIComponent(question)}`;
  return address === '' || address.length > MAX_LENGTH_FROM ? pathOfPage() : address;
}

/**
 * Loads the page again, without a word when that fails: the page then says what is true by now
 */
export function loadAgain(onSuccess?: () => void) {
  router.reload({
    ...(onSuccess && { onSuccess }),
    // The page without access is a 403 answer too: the router takes it, and only a plain error changes nothing
    onHttpException: (response) => (isPlainRefusal(response) || isServerFailure(response) ? false : undefined),
    onNetworkError: () => false,
  });
}

export interface JoinCommunityProps {
  community: Community | JoinableCommunity;
  /**
   * The label of the button. Default: "Join" and the name of the community (#1578)
   */
  label?: string | undefined;
  /**
   * The element that gets the focus once the page is loaded again as a member (the comment field under a post). Default:
   * the title of the page
   */
  focusAfterJoin?: (() => HTMLElement | null | undefined) | undefined;
  /**
   * The page is the one of a link to a program (#1883): the button has the full width of a phone, and a join that opens another
   * page says that the program was not found
   */
  fromProgramLink?: boolean | undefined;
}

/**
 * The confirmation of a join. A message that says more than "You joined ..." stays until the person closes it, so that they can
 * read it: a join that hid the person (#1396), with a link to the switch (#1795), and a link to a program that is not there for
 * them (#1883)
 */
function joinToast(communityName: string, hidden: boolean, programNotFound: boolean): ToastMessage {
  const details = [programNotFound && PROGRAM_LINK_NOT_FOUND, hidden && HIDDEN_FROM_MEMBER_LIST].filter(Boolean);
  return {
    severity: 'success',
    summary: joinedMessage(communityName),
    ...(details.length > 0 ? { detail: details.join(' '), sticky: true } : {}),
    ...(hidden ? { action: { label: MEMBER_LIST_SETTING_LINK, href: `${route(USER_PROFILE_URL)}#${MEMBER_LIST_SECTION_ID}` } } : {}),
  };
}

/**
 * The "Join" button of a signed-in person who is not a member of an open community. It names the community, and the line
 * under it says what a join does (#1578). The join is confirmed by a toast (a status message). Then the page loads again
 * when the member now reads it, else the page after the join opens (#1398), and the focus goes to that page: the button
 * is not there anymore.
 *
 * When the plan of the community has no free place any more, or when nobody new can join for some days (#1910), `onClosed` gets the
 * sentence for the place of the button. After another refusal the page loads again under the message, so it never says "Anyone can
 * join" above "by invitation only".
 *
 * The button stays enabled while it works (aria-busy and a guard): a disabled button loses the keyboard focus.
 */
function JoinButton({
  community,
  label,
  focusAfterJoin,
  fromProgramLink = false,
  onClosed,
}: JoinCommunityProps & { onClosed: (words: string) => void }) {
  const { showToast } = useAppData();
  const zone = useAccountTimeZone();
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
    // The page of the person: the server answers it as the page after the join when the member now reads it (#1398). The
    // answer has no slash at its end, but for "/"
    const result = await knowiiApiClient.communities.members.join(community.cuid, pageWithQuestion());
    running.current = false;
    setBusy(false);
    // The answer of a join can get lost: the next press learns that the person is a member, and goes on as after a join (#1883)
    if (!result.ok && !('landing' in result)) {
      if ('pausedUntil' in result) {
        onClosed(pausedInWords(community.name, result.pausedUntil, zone));
      } else if (result.isOfPlan) {
        onClosed(result.message);
      } else {
        setError(result.message);
        if (result.status === HttpStatus.FORBIDDEN || result.status === HttpStatus.UNPROCESSABLE_ENTITY) {
          // The community can be by invitation by now: the page then says so in the place of "Join" and of this message
          loadAgain(() => {
            if (document.activeElement === document.body) {
              pageTitle()?.focus();
            }
          });
        }
      }
      return;
    }
    const { landing, hidden_from_member_list: hidden } = result.ok
      ? result.data.metadata
      : { landing: result.landing, hidden_from_member_list: false };
    const isSamePage = landing.split('?')[0] === pathOfPage();
    showToast(joinToast(community.name, hidden, fromProgramLink && !isSamePage));
    // The page after the join (#1398). The same page: it loads again as the member view, with the spaces of the members,
    // and the focus goes to the element that the page chooses. Another page (the landing space or the community home):
    // a visit, and the focus goes to its title. Inertia shows the new page before onSuccess, so the element to focus is
    // there. The toast stays during the visit: the toaster is outside the pages.
    if (isSamePage) {
      router.reload({
        onSuccess: () => {
          const target = focusAfterJoin?.() ?? pageTitle();
          if (target) {
            focusInView(target);
          }
        },
      });
      return;
    }
    router.visit(landing, {
      onSuccess: () => {
        const target = pageTitle();
        if (target) {
          focusInView(target);
        }
      },
    });
  };

  return (
    <div className={cn('flex max-w-full flex-col items-start gap-2', fromProgramLink && 'max-sm:w-full')}>
      <Button
        aria-busy={busy}
        aria-describedby={error ? `${noteId} ${errorId}` : noteId}
        onClick={() => void join()}
        className={cn(WRAPPING_LABEL, fromProgramLink && 'max-sm:w-full')}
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
 * A community without a free place, or with a pause of the joins (#1910), says so in the place of the buttons, so nobody makes an account
 * for nothing. When that comes while the page is open, the sentence of the refused join stands in the place of "Join", with its focus, and
 * the page loads again: another way in and the text around then say the same.
 *
 * A person whom a manager removed also sees "Join"; the server refuses the join, and its message shows under the button.
 */
export function JoinCommunity({ community, label, focusAfterJoin, fromProgramLink }: JoinCommunityProps) {
  const user = useTypedPage().props.auth.user;
  const zone = useAccountTimeZone();
  const [refusal, setRefusal] = useState<string | null>(null);
  const closedSentence = useRef<HTMLParagraphElement>(null);
  useJoinPauseEnd(community.joins_paused_until, loadAgain);
  useEffect(() => {
    // The button that had the focus is gone. A person who writes somewhere else by now stays there
    if (refusal !== null && document.activeElement === document.body) {
      closedSentence.current?.focus();
    }
  }, [refusal]);

  if ('is_member' in community && community.is_member === true) {
    return null;
  }

  if (community.join_policy !== 'open') {
    return <p className="text-sm">{NO_ACCESS_BY_INVITATION}</p>;
  }

  // Until the page loaded again, the refusal knows more
  const closed = closedDoorWords(community, zone) ?? refusal;
  if (closed !== null) {
    return (
      <p ref={closedSentence} tabIndex={-1} className={CLOSED_SENTENCE}>
        {closed}
      </p>
    );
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

  const showAsClosed = (words: string) => {
    setRefusal(words);
    // The page knows more now, also that people can join again
    loadAgain(() => setRefusal(null));
  };

  return (
    <JoinButton
      community={community}
      label={label}
      focusAfterJoin={focusAfterJoin}
      fromProgramLink={fromProgramLink}
      onClosed={showAsClosed}
    />
  );
}
