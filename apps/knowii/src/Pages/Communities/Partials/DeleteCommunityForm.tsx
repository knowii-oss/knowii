import { useState } from 'react';
import ActionSection from '@/Components/ActionSection';
import { Button, ConfirmDialog, InputLabel, TextInput, sentence } from '@/Components/ui';
import { DASHBOARD_URL, knowiiApiClient, useAppData } from '@knowii/common';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';

interface Props {
  communityName: string;
  communityCuid: string;
}

/**
 * The same comparison as the server (DeleteCommunity.php): the case and the spaces around the name do not count
 */
function isSameName(typed: string, name: string): boolean {
  return typed.trim().toLowerCase() === name.trim().toLowerCase();
}

/**
 * The owner deletes the community, after a question that says what goes and asks for its name (#1577)
 */
export default function DeleteCommunityForm({ communityName, communityCuid }: Props) {
  const { showToast } = useAppData();
  const [confirming, setConfirming] = useState(false);
  const [typedName, setTypedName] = useState('');
  // The community is gone, and the dashboard loads: the dialog stays busy
  const [deleted, setDeleted] = useState(false);

  const deleteCommunity = async () => {
    // The server checks the name again: the request names the community that it deletes
    const result = await knowiiApiClient.communities.delete({ community: { cuid: communityCuid }, name: typedName });
    if (!result.ok) {
      // The reason of the field (another name) says more than the message of the answer
      return result.errors['name']?.[0] ?? result.message;
    }
    setDeleted(true);
    showToast({ severity: 'success', summary: sentence`${communityName} deleted` });
    leaveWithoutQuestion(route(DASHBOARD_URL), { preserveState: false, onFinish: () => setDeleted(false) });
    return undefined;
  };

  return (
    <ActionSection title="Delete the community" description="Permanently delete this community.">
      <div className="max-w-xl text-sm text-muted">
        Once your community is deleted, its spaces, posts, resources and interactions will all be permanently removed.
      </div>

      <div className="mt-5 flex items-center">
        <Button variant="danger" onClick={() => setConfirming(true)}>
          Delete the community
        </Button>
      </div>

      <ConfirmDialog
        open={confirming}
        onClose={() => setConfirming(false)}
        onAfterClose={() => setTypedName('')}
        size="md"
        title={sentence`Delete ${communityName}?`}
        // WARNING: aligned with Community::purge() and the cascades of the database
        description="All its spaces, posts, comments, chat messages, direct messages, events, replays, pages, courses, resources and members' progress are deleted. Its members lose access."
        cannotBeUndone
        hasRequiredField
        confirmLabel="Delete the community"
        confirmDisabled={!isSameName(typedName, communityName)}
        onConfirm={deleteCommunity}
        busy={deleted}
      >
        <InputLabel htmlFor="confirm-community-name">{sentence`Type the name of the community to confirm: ${communityName}`}</InputLabel>
        <TextInput
          id="confirm-community-name"
          wrapperClassName="mt-1"
          value={typedName}
          onChange={(event) => setTypedName(event.target.value)}
          autoFocus
          autoComplete="off"
          required
        />
      </ConfirmDialog>
    </ActionSection>
  );
}
