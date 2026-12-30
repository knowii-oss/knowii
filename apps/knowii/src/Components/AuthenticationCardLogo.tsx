import { Link } from '@inertiajs/react';
import { DASHBOARD_URL, HOME_URL, useTypedPage } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import ApplicationName from '@/Components/ApplicationName';
import { opensMemberPages } from '@/member-account';

/**
 * The logo above a card. It leads where the logo of the header leads (#1580): a member, on "Confirm password", to their start page, and
 * everybody else to the home page of the site
 */
export default function AuthenticationCardLogo() {
  const route = useRoute();
  const isMember = opensMemberPages(useTypedPage().props);
  return (
    <Link
      href={isMember ? route(DASHBOARD_URL) : HOME_URL}
      aria-label={isMember ? 'Knowii home' : 'Knowii home page'}
      className="block w-full rounded-lg"
    >
      <ApplicationName className="w-full" />
    </Link>
  );
}
