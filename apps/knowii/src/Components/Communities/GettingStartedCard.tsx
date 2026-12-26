import { useEffect, useId, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, GettingStarted, GettingStartedStep } from '@knowii/common';
import {
  COMMUNITY_ABOUT_URL,
  COMMUNITY_URL,
  knowiiApiClient,
  PROGRAM_URL,
  PROGRAMS_URL,
  SPACE_URL,
  USER_PROFILE_URL,
} from '@knowii/common';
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
 *
 * An open card reads its state again when the window gets the focus, like the number of the bell: another tab may have
 * hidden it, finished it or done a step.
 */
export function GettingStartedCard({ card: loaded, community: pageCommunity }: GettingStartedCardProps) {
  const route = useRoute();
  const id = useId();
  const [card, setCard] = useState(loaded);
  // The prop that the card follows already: only a new one from the page replaces what the card read itself
  const [followed, setFollowed] = useState(loaded);
  const [gone, setGone] = useState<'hidden' | 'closed' | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | undefined>();
  const running = useRef(false);
  const mounted = useRef(true);
  const status = useRef<HTMLParagraphElement>(null);
  const section = useRef<HTMLElement>(null);
  const closeButton = useRef<HTMLButtonElement>(null);
  // The answer of an older read never replaces a newer one, nor the choice of the member
  const readId = useRef(0);
  // The card stores its end: one request, and no read meanwhile
  const finishing = useRef(false);
  const focusAfterRender = useFocusAfterRender();

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  let kept = card;
  if (loaded !== followed) {
    kept = cardToKeep(card, loaded);
    setFollowed(loaded);
    setCard(kept);
  }

  const community = pageCommunity ?? kept?.community;

  // The history of the tab forgets the card too: "Back" to this page does not bring it again
  const forget = () => router.replaceProp('gettingStarted', null);

  /**
   * Shows the card as the server gave it now. An open card only: a finished one stays
   */
  const follow = (now: GettingStarted) => {
    const shown = latest.current;
    if (shown?.state !== 'open') {
      return;
    }
    if (now.state === 'open' && JSON.stringify(now.steps) === JSON.stringify(shown.steps)) {
      return;
    }
    const hadFocus = section.current?.contains(document.activeElement) === true;
    setError(undefined);
    if (now.state === 'hidden') {
      setGone('hidden');
      if (hadFocus) {
        focusAfterRender(() => status.current);
      }
      forget();
      return;
    }
    const next = { ...now, ...(shown.community ? { community: shown.community } : {}) };
    setCard(next);
    if (hadFocus) {
      // "Hide" is gone from a finished card
      focusAfterRender(() => (section.current?.contains(document.activeElement) ? null : closeButton.current));
    }
    router.replaceProp('gettingStarted', next);
  };

  const readAgain = async () => {
    if (running.current || finishing.current || community === undefined) {
      return;
    }
    const id = ++readId.current;
    const { get, update } = knowiiApiClient.communities.gettingStarted;
    const read = await get(community.cuid);
    // Without an answer the card stays: the next focus asks again
    if (!mounted.current || id !== readId.current || !read.ok) {
      return;
    }
    if (read.data.state !== 'open' || !read.data.all_done) {
      follow(read.data);
      return;
    }
    // The last step was done elsewhere: the card is finished, as a page load finishes it. Nothing comes after this state
    finishing.current = true;
    const finished = await update(community.cuid, 'done');
    finishing.current = false;
    if (mounted.current && finished.ok) {
      follow(finished.data);
    }
  };
  const readAgainRef = useRef(readAgain);
  const latest = useRef(kept);
  useEffect(() => {
    readAgainRef.current = readAgain;
    latest.current = kept;
  });

  // Newer props of the page win over a read that runs
  useEffect(() => {
    readId.current += 1;
  }, [loaded]);

  const isOpen = kept?.state === 'open' && community !== undefined && gone === null;
  useEffect(() => {
    if (!isOpen) {
      return;
    }
    const onFocus = () => void readAgainRef.current();
    window.addEventListener('focus', onFocus);
    return () => window.removeEventListener('focus', onFocus);
  }, [isOpen]);

  if (kept === null || community === undefined || gone === 'closed') {
    return null;
  }

  const hide = async () => {
    if (running.current) {
      return;
    }
    running.current = true;
    readId.current += 1;
    setBusy(true);
    setError(undefined);
    const result = await knowiiApiClient.communities.gettingStarted.update(community.cuid, 'hidden');
    // A finished card takes no other state (422): the member sees its end, not an error
    const now = !result.ok && result.status === 422 ? await knowiiApiClient.communities.gettingStarted.get(community.cuid) : null;
    // The member opened another page meanwhile: its props are not the ones of this card
    if (!mounted.current) {
      return;
    }
    running.current = false;
    setBusy(false);
    if (now?.ok && now.data.state !== 'open') {
      follow(now.data);
      return;
    }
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
      case 'program':
        return step.program
          ? {
              id: step.key,
              done: step.done,
              label: GETTING_STARTED_WORDS.program(step.program.title),
              help: GETTING_STARTED_WORDS.programHelp,
              href: route(PROGRAM_URL, { communitySlug: community.slug, programSlug: step.program.slug }),
            }
          : {
              id: step.key,
              done: step.done,
              label: GETTING_STARTED_WORDS.programs,
              help: GETTING_STARTED_WORDS.programsHelp(step.programs ?? 0),
              href: route(PROGRAMS_URL, { communitySlug: community.slug }),
            };
      case 'first_post':
        return {
          id: step.key,
          done: step.done,
          // Without a space that takes a post, the words name what the member can do in the others
          ...(step.space
            ? {
                label: GETTING_STARTED_WORDS.firstPost,
                help: GETTING_STARTED_WORDS.firstPostHelp,
                href: route(SPACE_URL, { communitySlug: community.slug, spaceSlug: step.space.slug }),
              }
            : { label: GETTING_STARTED_WORDS.firstComment, help: GETTING_STARTED_WORDS.firstCommentHelp }),
        };
    }
  };

  return (
    <section
      ref={section}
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
          <Button ref={closeButton} variant="secondary" size="sm" className="min-h-11 md:min-h-8" onClick={close}>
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
