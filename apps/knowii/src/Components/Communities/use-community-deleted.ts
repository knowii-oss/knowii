import type { Community } from '@knowii/common';
import { DASHBOARD_URL, LONG_TOAST_LIFE, useAppData, useSocket } from '@knowii/common';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import { sentence } from '@/Components/ui';

/**
 * The community of the open page is gone, with its owner or by their choice: the person goes to their communities and reads why (#1910)
 */
export function useCommunityDeleted({ cuid, name }: Pick<Community, 'cuid' | 'name'>): void {
  const { showToast } = useAppData();
  useSocket({
    channel: { type: 'community', communityCuid: cuid },
    event: 'community.deleted',
    callback: () => {
      showToast({ severity: 'info', summary: sentence`${name} is deleted.`, life: LONG_TOAST_LIFE });
      leaveWithoutQuestion(route(DASHBOARD_URL), { preserveState: false });
    },
  });
}
