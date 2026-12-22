import { useEffect, useId, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { GettingStarted } from '@knowii/common';
import { COMMUNITY_URL, knowiiApiClient } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import { Button, Card, CardBody, CardHeader, InputError, useFocusAfterRender } from '@/Components/ui';
import type { GettingStartedCommunity } from './GettingStartedCard';
import { GETTING_STARTED_WORDS } from './onboarding-texts';

export interface GettingStartedSectionProps {
  /**
   * The prop `gettingStarted` of the page "About": the card that the member hid, or null
   */
  card: GettingStarted | null;
  community: GettingStartedCommunity;
}

/**
 * The section "Getting started" of the page "About" (#1398, ADR 0083, design 6.4): only for a member who hid the card, to
 * show it again on the community home. After the click, a status line with a link to the home takes the place of the button.
 */
export function GettingStartedSection({ card: loaded, community }: GettingStartedSectionProps) {
  const route = useRoute();
  const id = useId();
  const [shown, setShown] = useState(false);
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

  if (loaded === null && !shown) {
    return null;
  }

  const show = async () => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(true);
    setError(undefined);
    const result = await knowiiApiClient.communities.gettingStarted.update(community.cuid, 'open');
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
    setShown(true);
    focusAfterRender(() => status.current);
    // The history of the tab forgets the hidden card too: "Back" to this page does not bring the button again
    router.replaceProp('gettingStarted', null);
  };

  return (
    <Card aria-labelledby={`${id}-title`}>
      <CardHeader title={<span id={`${id}-title`}>{GETTING_STARTED_WORDS.title}</span>} />
      <CardBody>
        {shown ? (
          <p
            ref={status}
            role="status"
            tabIndex={-1}
            className="rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
          >
            {GETTING_STARTED_WORDS.shown.before}
            <Link
              href={route(COMMUNITY_URL, { communitySlug: community.slug })}
              className="text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-primary"
            >
              {GETTING_STARTED_WORDS.shown.home}
            </Link>
            {GETTING_STARTED_WORDS.shown.after}
          </p>
        ) : (
          <>
            <p>{GETTING_STARTED_WORDS.stepsDone(loaded?.done_count ?? 0, loaded?.total ?? 0)}</p>
            <Button
              variant="secondary"
              size="sm"
              className="mt-3 min-h-11 md:min-h-8"
              loading={busy}
              aria-describedby={error ? `${id}-error` : undefined}
              onClick={() => void show()}
            >
              {GETTING_STARTED_WORDS.show}
            </Button>
            <InputError id={`${id}-error`} className="mt-2" message={error} />
          </>
        )}
      </CardBody>
    </Card>
  );
}
