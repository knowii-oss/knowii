import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, CommunityPermissions, CommunityRole, EndedOwnershipOffer, OwnershipOffer } from '@knowii/common';
import { COMMUNITY_URL, HttpStatus, isolate, knowiiApiClient, LONG_TOAST_LIFE, useAppData } from '@knowii/common';
import { FaKey } from 'react-icons/fa6';
import { endedQuestion } from '@/Components/Communities/ownership-words';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import type { RefusedAnswer } from '@/Components/Spaces/refused-reload';
import { Callout, focusTargetClasses, LinkButton, NoAccessPanel, sentence } from '@/Components/ui';
import { pageTitle } from '@/page-title';

interface Question {
  community: Community;
  permissions: Pick<CommunityPermissions, 'canTransferOwnership'>;
  ownershipOffer?: OwnershipOffer | null;
  endedOwnershipOffer?: EndedOwnershipOffer | null;
}

const isOwnerNow = (name: string, communityName: string): string => `${isolate(name)} is the owner of ${isolate(communityName)} now`;

/**
 * The answer of a member while the settings of the owner are open (#1910, ADR 0035). A no is a message. After a yes, the page says who owns the
 * community and what this person is: an admin keeps the page, and a member, whom the server refuses, leaves it (`leave`).
 *
 * The server says who the owner is, never the question of this page: it can be older than another question that got the yes.
 */
export function useHandover({ community, permissions, ownershipOffer = null, endedOwnershipOffer = null }: Question) {
  const { showToast } = useAppData();
  const isOwner = permissions.canTransferOwnership === true;
  const isAsking = ownershipOffer !== null;
  const [wasAsking, setWasAsking] = useState(isAsking);
  const [hasGivenIt, setHasGivenIt] = useState(false);
  if (isAsking !== wasAsking) {
    setWasAsking(isAsking);
    setHasGivenIt(wasAsking && !isOwner);
  }
  // The owner of now, for a person whom the server refuses the page
  const [ownerOfMember, setOwnerOfMember] = useState<string | null>(null);

  // Whether a question was open the last time that this person was the owner
  const asked = useRef(false);
  useEffect(() => {
    const before = asked.current;
    asked.current = isAsking;
    if (before && !isAsking && isOwner && endedOwnershipOffer?.said_no === true) {
      showToast({ severity: 'info', summary: endedQuestion(endedOwnershipOffer), life: LONG_TOAST_LIFE });
    }
  }, [isOwner, isAsking, endedOwnershipOffer, showToast]);

  const { cuid, slug } = community;
  const leave = useCallback(
    (response: RefusedAnswer): boolean => {
      if (response.status !== HttpStatus.FORBIDDEN || !asked.current) {
        return false;
      }
      // The history of the tab keeps no page of the settings
      router.clearHistory();
      void knowiiApiClient.communities.get(cuid).then((answer) => {
        if (answer.ok && answer.data.is_member !== false && answer.data.owner) {
          setOwnerOfMember(answer.data.owner.name);
        } else {
          // The person is not in the community any more: its page says it
          leaveWithoutQuestion(route(COMMUNITY_URL, { communitySlug: slug }));
        }
      });
      return true;
    },
    [cuid, slug],
  );

  return { newOwner: hasGivenIt && !isOwner ? (community.owner?.name ?? null) : null, ownerOfMember, leave };
}

/**
 * In the place of the section "Transfer the ownership", for the owner of before who is in the team. It takes the focus of the button that is gone
 */
export function HandoverNotice({ newOwner, communityName, role }: { newOwner: string; communityName: string; role: CommunityRole }) {
  const { showToast } = useAppData();
  const notice = useRef<HTMLDivElement>(null);
  const words = `${isOwnerNow(newOwner, communityName)}. You are ${role === 'moderator' ? 'a moderator' : 'an admin'}.`;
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
 * In the place of the settings, for the owner of before who is a member: the team had no free place, or this person left it since
 */
export function GivenAway({ newOwner, community }: { newOwner: string; community: Community }) {
  useEffect(() => pageTitle()?.focus(), []);

  return (
    <NoAccessPanel
      icon={<FaKey />}
      title={isOwnerNow(newOwner, community.name)}
      reason="You are a member now, without a place in the team. The settings are for the people who manage the community."
    >
      <LinkButton href={route(COMMUNITY_URL, { communitySlug: community.slug })} wraps className="touch-target">
        {sentence`Go to ${community.name}`}
      </LinkButton>
    </NoAccessPanel>
  );
}
