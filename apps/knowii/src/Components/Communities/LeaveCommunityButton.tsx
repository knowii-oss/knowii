import { useState } from 'react';
import { router } from '@inertiajs/react';
import { FaRightFromBracket } from 'react-icons/fa6';
import { DASHBOARD_URL, isolate, knowiiApiClient, useAppData } from '@knowii/common';
import { Button, ConfirmDialog, sentence } from '@/Components/ui';
import { ACCESS_ONCE, LEAVE_GROUP_CONVERSATIONS } from './membership-texts';

interface Props {
  communityCuid: string;
  communityName: string;
  /**
   * Whether the member can come back by themselves (#1578): the words of comeBackSentence()
   */
  comeBack: string | null;
  /**
   * The member has an access for a number of days, which a new join does not give again
   */
  hasAccessOnce: boolean;
  /**
   * The owner who asks this person to become the owner (#1910), or null
   */
  askedToOwnBy?: string | null | undefined;
  className?: string;
}

/**
 * A member leaves the community by themselves (#1338), after a confirmation. The owner never sees it: they ask a
 * member to become the owner first, or delete the community.
 */
export default function LeaveCommunityButton({ communityCuid, communityName, comeBack, hasAccessOnce, askedToOwnBy, className }: Props) {
  const { showToast } = useAppData();
  const [confirming, setConfirming] = useState(false);
  // The member left, and the next page loads: the dialog stays busy
  const [left, setLeft] = useState(false);

  const leave = async () => {
    const result = await knowiiApiClient.communities.members.leave(communityCuid);
    if (!result.ok) {
      return result.message;
    }
    setLeft(true);
    showToast({ severity: 'success', summary: sentence`You left ${communityName}` });
    router.visit(route(DASHBOARD_URL), { preserveState: false, onFinish: () => setLeft(false) });
    return undefined;
  };

  return (
    <>
      <Button variant="danger" size="sm" wraps onClick={() => setConfirming(true)} {...(className === undefined ? {} : { className })}>
        <FaRightFromBracket aria-hidden="true" />
        Leave this community
      </Button>

      <ConfirmDialog
        open={confirming}
        onClose={() => setConfirming(false)}
        title={sentence`Leave ${communityName}?`}
        description={[
          'You lose access to the community, to its access groups and to your course progress.',
          LEAVE_GROUP_CONVERSATIONS,
          'What you wrote stays.',
          comeBack,
          hasAccessOnce ? ACCESS_ONCE : null,
          askedToOwnBy ? `${isolate(askedToOwnBy)} asks you to become the owner. This question ends when you leave.` : null,
        ]
          .filter((line) => line !== null)
          .join(' ')}
        confirmLabel="Leave"
        onConfirm={leave}
        busy={left}
      />
    </>
  );
}
