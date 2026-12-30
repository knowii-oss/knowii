import { useCallback, useRef } from 'react';
import type { Community } from '@knowii/common';
import { FaBell } from 'react-icons/fa';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { NotificationsPanel } from '@/Components/Notifications/NotificationsPanel';
import { PageHeading } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';

interface Props {
  // WARNING: aligned with NotificationsPageController.php
  communities: Community[];
}

/**
 * The page "Notifications" (#1476, design 5.1 and 5.5): the heading "Notifications", then the "Catch up" card of each
 * community that has lines, "Needs you", "Following" and "Earlier". It reuses the lists of the panel of the bell: the same
 * lines, menus, buttons, focus rules and status text. For a signed-in member: a visitor goes to the sign-in page.
 */
export default function NotificationsPage({ communities }: Props) {
  // The focus goes to the title of the page when a list is empty
  const heading = useRef<HTMLHeadingElement>(null);
  const focusHeading = useCallback(() => heading.current?.focus(), []);

  // Opening a line leaves the page: nothing to close here
  const leave = useCallback(() => undefined, []);

  return (
    <AppLayout
      contentWidth="form"
      browserPageTitle={PAGE_NAMES.notifications}
      breadcrumbItems={[{ label: PAGE_NAMES.notifications, icon: <FaBell /> }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <PageHeading ref={heading} tabIndex={-1} className="mb-6 w-fit">
        {PAGE_NAMES.notifications}
      </PageHeading>
      <NotificationsPanel
        variant="page"
        onClose={leave}
        focusHeading={focusHeading}
        catchUpCommunities={communities.map((community) => ({ cuid: community.cuid, slug: community.slug, name: community.name }))}
      />
    </AppLayout>
  );
}
