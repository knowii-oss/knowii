import { USER_NOTIFICATIONS_URL, USER_PROFILE_URL, useTypedPage } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import { isCurrentUrl, LinkTabs } from '@/Components/ui';
import { opensMemberPages } from '@/member-account';
import { PAGE_NAMES } from '@/page-names';

/**
 * The two pages of the settings of an account, under the title of each one (#1580). Not for a person who did not verify their address:
 * one of the two does not open for them.
 */
export function AccountTabs() {
  const route = useRoute();
  const page = useTypedPage();
  if (!opensMemberPages(page.props)) {
    return null;
  }
  const items = [
    { label: PAGE_NAMES.account, href: route(USER_PROFILE_URL) },
    { label: PAGE_NAMES.notificationSettings, href: route(USER_NOTIFICATIONS_URL) },
  ];
  return (
    <div className="mb-6 border-b border-border">
      <LinkTabs
        ariaLabel="Settings of your account"
        items={items.map((item) => ({ ...item, current: isCurrentUrl(item.href, page.url) }))}
      />
    </div>
  );
}
