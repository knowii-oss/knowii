import { useEffect, useId, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, GettingStarted, GettingStartedStep, SpaceType } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, COMMUNITY_URL, knowiiApiClient, SPACE_URL, USER_PROFILE_URL } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import type { ChecklistItem } from '@/Components/ui';
import { Button, Checklist, InputError, LinkButton, useFocusAfterRender } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { GETTING_STARTED_WORDS } from './onboarding-texts';

export type GettingStartedCommunity = Pick<Community, 'cuid' | 'name' | 'slug'>;

export interface GettingStartedCardProps {
  /**
   * The prop `gettingStarted` of the page: an open card, a card that this page load finished, or null
   */
  card: GettingStarted | null;
  /**
   * The community of the page. Without it (the dashboard), the card names its own community and links to it. Give the card a
   * `key` with the cuid of the community: another community is another card
   */
  community?: GettingStartedCommunity;
}

/**
 * The types of space where a member writes a post or a message: only these get the link of the step "first post"
 */
const FIRST_POST_SPACE_TYPES: readonly SpaceType[] = ['discussion', 'chat'];

/**
 * The card to show after the props of the page loaded again. The page load that finds every step done stores it, so the next
 * load gives null, or on the dashboard the card of another community. The screen keeps what the member has in front of
 * them: a finished card stays until "Close" or until the member leaves the page, and null takes no card away. The card
 * follows a newer one of the same community only.
 */
function cardToKeep(kept: GettingStarted | null, loaded: GettingStarted | null): GettingStarted | null {
  if (kept === null || loaded === null) {
    return kept ?? loaded;
  }
  return kept.community?.cuid === loaded.community?.cuid ? loaded : kept;
}

/**
 * The "Getting started" card of a new member (#1398, ADR 0083, design 6.2 and 6.3): two or three first steps that tick
 * themselves when a page loads. It renders nothing without a card. "Hide" replaces it by a status line that says where to
 * find it. A finished card shows one last time, with "Close".
 */
export function GettingStartedCard({ card: loaded, community: pageCommunity }: GettingStartedCardProps) {
  const route = useRoute();
  const id = useId();
  const [card, setCard] = useState(loaded);
  const [gone, setGone] = useState<'hidden' | 'closed' | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | undefined>();
  const running = useRef(false);
  const mounted = useRef(true);
  const status = useRef<HTMLParagraphElement>(null);
  const focusAfterRender = useFocusAfterRender();

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  const kept = cardToKeep(card, loaded);
  if (kept !== card) {
    setCard(kept);
  }

  const community = pageCommunity ?? kept?.community;
  if (kept === null || community === undefined || gone === 'closed') {
    return null;
  }

  // The history of the tab forgets the card too: "Back" to this page does not bring it again
  const forget = () => router.replaceProp('gettingStarted', null);

  const hide = async () => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(true);
    setError(undefined);
    const result = await knowiiApiClient.communities.gettingStarted.update(community.cuid, 'hidden');
    // The member opened another page meanwhile: its props are not the ones of this card
    if (!mounted.current) {
      return;
    }
    running.current = false;
    setBusy(false);
    if (!result.ok) {
      setError(result.message);
      return;
    }
    setGone('hidden');
    focusAfterRender(() => status.current);
    forget();
  };

  const close = () => {
    setGone('closed');
    focusAfterRender(pageTitle);
    forget();
  };

  if (gone === 'hidden') {
    const { before, about, after } = GETTING_STARTED_WORDS.hidden;
    return (
      <p
        ref={status}
        role="status"
        tabIndex={-1}
        className="rounded-xl border border-border bg-surface p-4 text-sm wrap-anywhere focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
      >
        {before}
        <Link
          href={route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })}
          className="text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-primary"
        >
          {about}
        </Link>
        {after(community.name)}
      </p>
    );
  }

  const done = kept.state === 'done';
  const steps = kept.steps ?? [];
  const title = pageCommunity ? GETTING_STARTED_WORDS.title : GETTING_STARTED_WORDS.titleIn(community.name);

  const landing = steps.find((step) => step.key === 'landing_space')?.space;
  const landingHref = landing && route(SPACE_URL, { communitySlug: community.slug, spaceSlug: landing.slug });
  const itemOf = (step: GettingStartedStep): ChecklistItem => {
    switch (step.key) {
      case 'profile':
        return {
          id: step.key,
          done: step.done,
          label: GETTING_STARTED_WORDS.profile,
          help: GETTING_STARTED_WORDS.profileHelp,
          href: route(USER_PROFILE_URL),
        };
      case 'landing_space':
        return {
          id: step.key,
          done: step.done,
          label: GETTING_STARTED_WORDS.landingSpace(landing?.name ?? ''),
          help: GETTING_STARTED_WORDS.landingSpaceHelp,
          href: landingHref,
        };
      case 'first_post':
        return {
          id: step.key,
          done: step.done,
          label: GETTING_STARTED_WORDS.firstPost,
          help: GETTING_STARTED_WORDS.firstPostHelp,
          href: landing?.can_contribute && FIRST_POST_SPACE_TYPES.includes(landing.type) ? landingHref : undefined,
        };
    }
  };

  return (
    <section
      aria-labelledby={`${id}-title`}
      data-testid="getting-started-card"
      className="flex flex-col gap-4 rounded-xl border border-border bg-surface p-5 text-primary"
    >
      <div>
        <h2 id={`${id}-title`} className="text-lg leading-tight font-extrabold wrap-anywhere">
          {done ? GETTING_STARTED_WORDS.allSet : title}
        </h2>
        <p className="mt-2 text-sm wrap-anywhere text-muted">
          {done ? GETTING_STARTED_WORDS.finished(community.name) : GETTING_STARTED_WORDS.intro}
        </p>
        {!done && <p className="mt-1 text-sm font-bold">{GETTING_STARTED_WORDS.progress(kept.done_count ?? 0, kept.total ?? 0)}</p>}
      </div>

      <Checklist items={steps.map(itemOf)} />

      <div className="flex flex-wrap items-center gap-3">
        {!pageCommunity && (
          <LinkButton
            href={route(COMMUNITY_URL, { communitySlug: community.slug })}
            size="sm"
            className="h-auto min-h-11 max-w-full py-1 whitespace-normal wrap-anywhere md:min-h-8"
          >
            {GETTING_STARTED_WORDS.openCommunity(community.name)}
          </LinkButton>
        )}
        {done ? (
          <Button variant="secondary" size="sm" className="min-h-11 md:min-h-8" onClick={close}>
            {GETTING_STARTED_WORDS.close}
          </Button>
        ) : (
          <>
            <Button
              variant="secondary"
              size="sm"
              className="min-h-11 md:min-h-8"
              loading={busy}
              aria-describedby={error ? `${id}-help ${id}-error` : `${id}-help`}
              onClick={() => void hide()}
            >
              {GETTING_STARTED_WORDS.hide}
            </Button>
            <span id={`${id}-help`} className="text-sm text-muted">
              {GETTING_STARTED_WORDS.hideHelp}
            </span>
          </>
        )}
      </div>
      <InputError id={`${id}-error`} message={error} />
    </section>
  );
}
