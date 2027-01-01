import type { ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { FaKey } from 'react-icons/fa6';
import type { Community, OwnershipOffer } from '@knowii/common';
import { DPA_URL, formatEventStart, knowiiApiClient, useAppData, useTypedPage } from '@knowii/common';
import { Button, Callout, Card, CardBody, CardHeader, cn, focusTargetClasses, sentence, useAccountTimeZone } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { QUESTION_OVER, roleAfterTheYes } from './ownership-words';

export interface OwnershipOfferCardProps {
  community: Community;
  /**
   * The question to this person, or null
   */
  offer: OwnershipOffer | null;
}

/**
 * The link of the email ends with it
 */
const ANCHOR = 'ownership';

/**
 * The owner asks this person to become the owner (#1910, ADR 0035): what they get, what they are responsible for, and what the owner of
 * before becomes. Two buttons, and no question after them. When the person cannot say yes now, the reason stands in the place of
 * "Become the owner". The email leads here: without an open question, a person who comes from it reads that it is over.
 *
 * The question can come and go while the page is open: a screen reader hears that it came, and one sentence takes the place of a question that
 * ended without the answer of this page.
 */
export function OwnershipOfferCard({ community, offer }: OwnershipOfferCardProps) {
  const id = useId();
  const zone = useAccountTimeZone();
  const { showToast } = useAppData();
  const hasDpa = (useTypedPage().props.legalPages ?? []).includes('dpa');
  const [comesFromTheEmail] = useState(() => globalThis.location.hash === `#${ANCHOR}`);
  const [isAnswered, setIsAnswered] = useState(false);
  const [busy, setBusy] = useState<'yes' | 'no' | null>(null);
  const [error, setError] = useState<string | null>(null);
  // The question that the page showed last, and what the status says about its change
  const [shown, setShown] = useState(offer);
  const [change, setChange] = useState<{ gone: boolean; words: ReactNode } | null>(null);
  if (offer?.cuid !== shown?.cuid) {
    setShown(offer);
    if (offer !== null) {
      setIsAnswered(false);
      setChange({ gone: false, words: sentence`${offer.owner.name} asks you to become the owner of ${community.name}.` });
    } else if (shown !== null) {
      const isOver = busy === null && !isAnswered;
      setChange(
        isOver ? { gone: true, words: sentence`The question of ${shown.owner.name} is over. You do not need to answer it.` } : null,
      );
    }
  }
  // An answer that is in flight: a second press does nothing
  const running = useRef(false);

  // The card, or "Become the owner" alone, can leave with the focus on it
  const cannot = offer?.refusal ?? null;
  const reason = useRef<HTMLDivElement>(null);
  const before = useRef({ isOpen: offer !== null, cannot });
  useEffect(() => {
    const { isOpen, cannot: couldNotBefore } = before.current;
    before.current = { isOpen: offer !== null, cannot };
    if (!isOpen || document.activeElement !== document.body) {
      return;
    }
    if (offer === null) {
      pageTitle()?.focus();
    } else if (couldNotBefore === null && cannot !== null) {
      reason.current?.focus();
    }
  }, [offer, cannot]);

  // Always in the page, so that a screen reader hears what it says
  const status = (
    <div role="status" className={change?.gone === true ? undefined : 'sr-only'}>
      {change?.gone === true ? <Callout>{change.words}</Callout> : change?.words}
    </div>
  );
  if (offer === null) {
    return (
      <>
        {status}
        {change === null && comesFromTheEmail && !isAnswered && (
          <Callout id={ANCHOR}>{`${QUESTION_OVER} Or it was for another account.`}</Callout>
        )}
      </>
    );
  }

  const answer = async (say: 'yes' | 'no') => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(say);
    setError(null);
    const { becomeOwner, endOwnershipOffer } = knowiiApiClient.communities;
    const result = await (say === 'yes' ? becomeOwner : endOwnershipOffer)(community.cuid, offer.cuid);
    const release = () => {
      running.current = false;
      setBusy(null);
    };
    const isOver = !result.ok && result.status === 409;
    if (!result.ok && !isOver) {
      release();
      setError(result.message);
      // A rule says no: the card then shows the reason of now in the place of the button
      if (result.status === 422) {
        router.reload({ only: ['ownershipOffer'], onHttpException: () => false, onNetworkError: () => false });
      }
      return;
    }
    setIsAnswered(true);
    showToast(
      isOver
        ? { severity: 'info', summary: QUESTION_OVER }
        : {
            severity: 'success',
            // It stays until the person read it: the community is theirs now
            sticky: say === 'yes',
            summary: say === 'yes' ? sentence`You are the owner of ${community.name} now` : sentence`You said no to ${offer.owner.name}`,
          },
    );
    // After a yes, the whole page: the person has the rights of the owner. The buttons wait for it: the question has its answer
    router.reload({ ...(say === 'yes' ? {} : { only: ['ownershipOffer'] }), onFinish: release });
  };

  const members = community.member_count ?? 0;
  const max = offer.owned_max ?? null;
  return (
    <>
      {status}
      <Card id={ANCHOR} aria-labelledby={`${id}-title`} className="scroll-mt-24">
        <CardHeader
          title={<span id={`${id}-title`}>{sentence`${offer.owner.name} asks you to become the owner of ${community.name}`}</span>}
          icon={<FaKey aria-hidden="true" />}
        />
        <CardBody className="flex flex-col items-start gap-4 wrap-anywhere">
          <ul className="flex list-disc flex-col gap-2 pl-5 large-text:pl-[20px]">
            <li>
              You run the community: you choose its spaces and who helps you, and you can change its name. You can ask another member to
              become the owner, or delete the community.
            </li>
            <li>You are responsible for the community and for the data of {members > 1 ? `its ${members} members` : 'its members'}.</li>
            {max !== null && (
              <li>{max === 1 ? 'It is the one community that you can own.' : `It is one of the ${max} communities that you can own.`}</li>
            )}
            <li>
              <span dir="auto">{offer.owner.name}</span> becomes {roleAfterTheYes(offer.accept_member_role)}.
            </li>
          </ul>
          {hasDpa && (
            <p>
              When you say yes, you accept the{' '}
              <a href={route(DPA_URL)} target="_blank" rel="noreferrer" className="simple-link">
                data processing agreement
              </a>
              .
            </p>
          )}
          <p id={`${id}-end`}>{`Nothing changes before you say yes. You can answer until ${formatEventStart(offer.ends_at, zone)}.`}</p>
          <div ref={reason} role="status" tabIndex={-1} className={cn('empty:hidden', focusTargetClasses)}>
            {cannot !== null && <Callout tone="warning">{cannot}</Callout>}
          </div>
          <div className="flex flex-wrap gap-3">
            {cannot === null && (
              <Button loading={busy === 'yes'} aria-describedby={`${id}-end`} onClick={() => void answer('yes')}>
                Become the owner
              </Button>
            )}
            <Button variant="secondary" loading={busy === 'no'} onClick={() => void answer('no')}>
              No, thank you
            </Button>
          </div>
          {error !== null && cannot === null && (
            <p role="alert" className="text-sm text-danger-text">
              {error}
            </p>
          )}
        </CardBody>
      </Card>
    </>
  );
}
