import { Link } from '@inertiajs/react';
import type { FooterLink } from '@knowii/common';
import { useRoute } from 'ziggy-js';

/**
 * A link of the site (`buildFooterLinkGroups`): in the footer and on the page Help. A page of the application opens without a full
 * load, another address opens as a plain link
 */
export function SiteLink({ link, className }: { link: FooterLink; className: string }) {
  return 'href' in link ? (
    <a className={className} href={link.href}>
      {link.label}
    </a>
  ) : (
    <SitePageLink link={link} className={className} />
  );
}

function SitePageLink({ link, className }: { link: Exclude<FooterLink, { href: string }>; className: string }) {
  const route = useRoute();
  return (
    <Link className={className} href={'path' in link ? link.path : `${route(link.routeName)}${link.hash ? `#${link.hash}` : ''}`}>
      {link.label}
    </Link>
  );
}

/**
 * The key of a link in a list: the words that an operator gives to a link can be the ones of another link ("Help")
 */
export const siteLinkKey = (link: FooterLink): string => ('href' in link ? `${link.label} ${link.href}` : link.label);
