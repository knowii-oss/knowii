import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, CommunityPermissions, EndedOwnershipOffer, OwnershipOffer } from '@knowii/common';
import { COMMUNITY_URL, HttpStatus, isolate, LONG_TOAST_LIFE, useAppData } from '@knowii/common';
import { FaKey } from 'react-icons/fa6';
import { endedQuestion } from '@/Components/Communities/ownership-words';
import type { RefusedAnswer } from '@/Components/Spaces/refused-reload';
import { Callout, focusTargetClasses, LinkButton, NoAccessPanel, sentence } from '@/Components/ui';
import { pageTitle } from '@/page-title';

interface Question {
  permissions: Pick<CommunityPermissions, 'canTransferOwnership'>;
  ownershipOffer?: OwnershipOffer | null;
  endedOwnershipOffer?: EndedOwnershipOffer | null;
}

const isOwnerNow = (name: string, communityName: string): string => `${isolate(name)} is the owner of ${isolate(communityName)} now`;

/**
 * The answer of a member while the settings of the owner are open (#1910, ADR 0035). A no is a message. After a yes, the page says who owns the
 * community and what this person is: an admin keeps the page, and a member, whom the server refuses, leaves it (`leave`).
 */
export function useHandover({ permissions, ownershipOffer = null, endedOwnershipOffer = null }: Question) {
  const { showToast } = useAppData();
  const isOwner = permissions.canTransferOwnership === true;
  const [newOwner, setNewOwner] = useState<string | null>(null);
  const [isOut, setIsOut] = useState(false);

  // The question that was open the last time that this person was the owner
  const asked = useRef<string | null>(null);
  useEffect(() => {
    const before = asked.current;
    asked.current = ownershipOffer?.member.name ?? null;
    if (before === null || ownershipOffer !== null) {
      return;
    }
    if (!isOwner) {
      setNewOwner(before);
    } else if (endedOwnershipOffer?.said_no === true) {
      showToast({ severity: 'info', summary: endedQuestion(endedOwnershipOffer), life: LONG_TOAST_LIFE });
    }
  }, [isOwner, ownershipOffer, endedOwnershipOffer, showToast]);

  const leave = useCallback((response: RefusedAnswer): boolean => {
    if (response.status !== HttpStatus.FORBIDDEN || asked.current === null) {
      return false;
    }
    setNewOwner(asked.current);
    setIsOut(true);
    // The history of the tab keeps no page of the settings
    router.clearHistory();
    return true;
  }, []);

  return { newOwner, isOut, leave };
}

/**
 * In the place of the section "Transfer the ownership", for the owner of before who is an admin. It takes the focus of the button that is gone
 */
export function HandoverNotice({ newOwner, communityName }: { newOwner: string; communityName: string }) {
  const { showToast } = useAppData();
  const notice = useRef<HTMLDivElement>(null);
  const words = `${isOwnerNow(newOwner, communityName)}. You are an admin.`;
  useEffect(() => {
    // The section can be far from what the person reads
    showToast({ severity: 'info', summary: words, life: LONG_TOAST_LIFE });
    if (document.activeElement === document.body) {
      notice.current?.focus();
    }
  }, [showToast, words]);

  return (
    <div ref={notice} data-testid="handover" data-focus-place tabIndex={-1} className={focusTargetClasses}>
      <Callout>{words}</Callout>
    </div>
  );
}

/**
 * In the place of the settings, for the owner of before who is a member: the team had no free place
 */
export function GivenAway({ newOwner, community }: { newOwner: string; community: Community }) {
  useEffect(() => pageTitle()?.focus(), []);

  return (
    <NoAccessPanel
      icon={<FaKey />}
      title={isOwnerNow(newOwner, community.name)}
      reason="The team has no free place, so you are a member now. The settings are for the people who manage the community."
    >
      <LinkButton href={route(COMMUNITY_URL, { communitySlug: community.slug })} wraps className="touch-target">
        {sentence`Go to ${community.name}`}
      </LinkButton>
    </NoAccessPanel>
  );
}
