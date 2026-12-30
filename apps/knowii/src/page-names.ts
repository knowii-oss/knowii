/**
 * The names of the pages of the site and of a person (#1580). A page has one name: its entry in a menu, its step in the path, its tab
 * and its title all read it here. `page-names.spec.ts` holds it. No community takes one of these names
 * (`config/communities.php`, `ReservedCommunityNamesTest.php`).
 */
export const PAGE_NAMES = {
  home: 'Home',
  account: 'Account settings',
  notificationSettings: 'Notification settings',
  notifications: 'Notifications',
  apiTokens: 'API tokens',
  events: 'Your events',
  programs: 'Your programs',
  reports: 'Your reports',
  contact: 'Contact us',
  help: 'Help',
} as const;

export type PageName = keyof typeof PAGE_NAMES;
