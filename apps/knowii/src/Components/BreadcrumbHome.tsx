import { DASHBOARD_URL } from '@knowii/common';
import { FaHome } from 'react-icons/fa';
import type { BreadcrumbItem } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';

/**
 * First breadcrumb item of the pages below the start page
 */
export function breadcrumbHome(): BreadcrumbItem {
  return {
    label: PAGE_NAMES.home,
    href: route(DASHBOARD_URL),
    icon: <FaHome />,
  };
}
