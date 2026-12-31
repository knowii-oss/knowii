import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { InviteLinkPageProps } from '@knowii/common';
import { COMMUNITY_URL, INVITE_LINK_JOIN_URL, LOGIN_URL, REGISTER_URL, useTypedPage } from '@knowii/common';
import { FaDoorOpen, FaLinkSlash } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { loadAgain } from '@/Components/Communities/JoinCommunity';
import { closedDoorWords } from '@/Components/Communities/membership-texts';
import { useJoinPauseEnd } from '@/Components/Communities/use-join-pause-end';
import { INVITE_LINK_WORDS } from '@/Components/InviteLinks/invite-link-words';
import { Button, LinkButton, NoAccessPanel, PageHeading, Spinner } from '@/Components/ui';
import { inWords } from '@/visit-action';

// The links and the button of the next step: 44 px high on a phone (WCAG 2.5.8)
const NEXT_STEP_TARGET = 'touch-target';

/**
 * The page of an invite link (#1391, ADR 0062). Neither its address nor its props hold the token: the server keeps the
 * link of this browser in the session. The page shows the community and what the person can do: a visitor signs up or
 * signs in and comes back here, a signed-in person presses "Join" (nothing joins by itself), a member opens the community,
 * a person whom a manager removed reads why they cannot join. A link that does not work shows one text and nothing of a
 * community. A community without a free place, or with a pause of the joins (#1910), says so in the place of "Join" and of "Sign up to
 * join". The page never shows the name of the link, what it gives or how many people joined.
 *
 * "Join" is a POST to the page (`invite-links.join`) with the cuid of the community of the page: when another tab opened a
 * newer link, the server refuses and the page shows the newer link with the reason. A refusal comes back in the errors
 * of the page: the one of a community that nobody can join now has a key of its own.
 */
export default function InviteLinkPage({ community, state, is_full, joins_paused_until }: InviteLinkPageProps) {
  // The sentence in the place of "Join", or null: the person can join
  const { props } = useTypedPage();
  // The layout gives the time zone to what is inside it, and not to this page
  const zone = props.auth.user?.time_zone ?? null;
  const closed = community === null ? null : closedDoorWords({ name: community.name, is_full, joins_paused_until }, zone, true);
  const isClosed = closed !== null;
  // The whole page: without `only`, a key that is gone leaves the props
  useJoinPauseEnd(joins_paused_until, loadAgain);
  const isVisitor = !props.auth.user;
  // The refusal of the last "Join" (InviteLinkController::ERROR_KEY, and CLOSED_KEY for a community that nobody can join now)
  const refusalOf = (key: string): string | null => {
    const words: unknown = props.errors?.[key];
    return typeof words === 'string' ? words : null;
  };
  const refusedAsClosed = refusalOf('closed');
  // The sentence in the place of "Join" says it already. Another refusal (a newer link in another tab) has its own alert
  const error = refusalOf('join') ?? (isClosed ? null : refusedAsClosed);
  const [busy, setBusy] = useState(false);
  // A click that is in flight: a second click or Enter does nothing
  const running = useRef(false);
  // The last place went, or a pause started, while this page was open: the button that had the focus is gone, and the sentence in its place gets it
  const closedSentence = useRef<HTMLParagraphElement>(null);
  const lostItsButton = isClosed && (error !== null || refusedAsClosed !== null);
  useEffect(() => {
    if (lostItsButton && document.activeElement === document.body) {
      closedSentence.current?.focus();
    }
  }, [lostItsButton]);

  if (state === 'unusable' || community === null) {
    return (
      <AppLayout
        browserPageTitle={INVITE_LINK_WORDS.unusableTitle}
        breadcrumbItems={[{ label: INVITE_LINK_WORDS.unusableTitle }]}
        breadcrumbHome={breadcrumbHome()}
        titleInContent
        contentWidth="form"
      >
        <NoAccessPanel
          icon={<FaLinkSlash />}
          title={INVITE_LINK_WORDS.unusableTitle}
          reason={INVITE_LINK_WORDS.unusableMessage}
          className="mx-auto mt-6 max-w-3xl"
        />
      </AppLayout>
    );
  }

  const join = () => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(true);
    router.post(
      route(INVITE_LINK_JOIN_URL),
      { community: community.cuid },
      {
        ...inWords('add you to the community'),
        preserveScroll: true,
        // The server sends the one message of the join with the page of the community (#1795): "Welcome to
        // <community>", or the welcome with the words of a join that hid the person
        onFinish: () => {
          running.current = false;
          setBusy(false);
        },
      },
    );
  };

  const title = INVITE_LINK_WORDS.pageTitle(community.name);

  return (
    <AppLayout
      browserPageTitle={title}
      breadcrumbItems={[{ label: title }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      contentWidth="form"
    >
      <section aria-labelledby="invite-link-title" className="mx-auto mt-6 flex max-w-3xl flex-col gap-4">
        <PageHeading id="invite-link-title">{title}</PageHeading>
        {/* Plain text: the description of a community is never Markdown */}
        {community.description && (
          <p dir="auto" className="text-base whitespace-pre-line text-muted">
            {community.description}
          </p>
        )}

        {isClosed && (
          <p ref={closedSentence} tabIndex={-1} className="text-base font-bold wrap-anywhere">
            {closed}
          </p>
        )}

        {isClosed && error !== null && (
          <p role="alert" className="text-sm text-danger-text">
            {error}
          </p>
        )}

        {isVisitor && isClosed && (
          <div className="flex flex-col items-start gap-2">
            <p className="text-sm text-muted">{INVITE_LINK_WORDS.memberAlready}</p>
            <LinkButton href={route(LOGIN_URL)} variant="secondary" className={NEXT_STEP_TARGET}>
              {INVITE_LINK_WORDS.signIn}
            </LinkButton>
          </div>
        )}

        {isVisitor && !isClosed && (
          <>
            <div className="flex flex-wrap items-center gap-3">
              <LinkButton href={route(REGISTER_URL)} className={NEXT_STEP_TARGET}>
                {INVITE_LINK_WORDS.signUpToJoin}
              </LinkButton>
              <LinkButton href={route(LOGIN_URL)} variant="secondary" className={NEXT_STEP_TARGET}>
                {INVITE_LINK_WORDS.signIn}
              </LinkButton>
            </div>
            <p className="text-sm text-muted">{INVITE_LINK_WORDS.visitorHint}</p>
          </>
        )}

        {!isVisitor && state === 'join' && !isClosed && (
          <div className="flex flex-col items-start gap-2">
            <Button
              aria-busy={busy}
              aria-describedby={error ? 'invite-link-join-error' : undefined}
              onClick={join}
              className={NEXT_STEP_TARGET}
            >
              {busy ? <Spinner size="sm" label={INVITE_LINK_WORDS.joining} /> : <FaDoorOpen aria-hidden="true" />}
              {INVITE_LINK_WORDS.join}
            </Button>
            {error && (
              <p id="invite-link-join-error" role="alert" className="text-sm text-danger-text">
                {error}
              </p>
            )}
          </div>
        )}

        {!isVisitor && state === 'member' && (
          <div className="flex flex-col items-start gap-3">
            <p className="text-base">{INVITE_LINK_WORDS.alreadyMember}</p>
            <LinkButton href={route(COMMUNITY_URL, { communitySlug: community.slug })} className={NEXT_STEP_TARGET}>
              {INVITE_LINK_WORDS.openCommunity}
            </LinkButton>
          </div>
        )}

        {!isVisitor && state === 'blocked' && <p className="text-base">{INVITE_LINK_WORDS.blocked}</p>}
      </section>
    </AppLayout>
  );
}
