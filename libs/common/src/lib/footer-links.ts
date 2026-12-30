import metadata from './metadata.json';
import {
  CONTACT_URL,
  CONTENT_POLICY_REPORT_ANCHOR,
  CONTENT_POLICY_URL,
  DPA_URL,
  HELP_URL,
  SECURITY_URL,
  IMPRINT_URL,
  PRIVACY_POLICY_URL,
  TERMS_OF_SERVICE_URL,
} from './constants';
import type { LegalPageSlug } from './constants';
import type { InstancePageProp } from './types/jetstream/jetstream-inertia.intf';

/**
 * A link of the footer (#938): an external URL (`href`), a path of the app (`path`) or a named Laravel route (`routeName`)
 */
export type FooterLink =
  { label: string; href: string } | { label: string; path: string } | { label: string; routeName: string; hash?: string };

export interface FooterLinkGroup {
  title: string;
  links: readonly FooterLink[];
}

const repositoryFile = (file: string) => `${metadata.repositoryUrl}/blob/main/${file}`;

/**
 * The code of the program that the person uses: every page has it, as the licence (AGPL-3.0) asks
 */
const sourceCode: FooterLink = { label: 'Source code', href: metadata.repositoryUrl };

/**
 * The links of the "Legal" column, in their order, each with the page that it opens
 */
const legalLinks: readonly { page: LegalPageSlug; label: string; routeName: string }[] = [
  { page: 'terms-of-service', label: 'Terms of service', routeName: TERMS_OF_SERVICE_URL },
  { page: 'privacy-policy', label: 'Privacy policy', routeName: PRIVACY_POLICY_URL },
  { page: 'dpa', label: 'Data processing agreement', routeName: DPA_URL },
  { page: 'content-policy', label: 'Content policy', routeName: CONTENT_POLICY_URL },
  { page: 'imprint', label: 'Imprint', routeName: IMPRINT_URL },
  { page: 'security', label: 'Security', routeName: SECURITY_URL },
];

/**
 * The link columns of the footer, in their order. The links of the project (the repository, its files) are the same on
 * every instance. The "Community" column starts with "Help" (#1580), then it belongs to the instance (#1653): the links that it
 * configures (INSTANCE_FOOTER_LINKS), then "Contact us" when it gives a contact address. The "Legal" column holds only the
 * pages that the instance has a text for (`legalPages`, the shared prop): a page without a text answers 404. A column without
 * a link is left out, so an instance without a legal text has no "Legal" column.
 *
 * `reportContent`: a person who reads a community without being a member has no report dialog, so the "Legal" column gets
 * "Report content" (#1394): the section of the content policy, or the contact page on an instance without a content policy.
 */
export function buildFooterLinkGroups(
  instance?: InstancePageProp | null,
  legalPages?: readonly LegalPageSlug[] | null,
  reportContent = false,
): FooterLinkGroup[] {
  const communityLinks: FooterLink[] = [
    { label: 'Help', routeName: HELP_URL },
    ...(instance?.footerLinks ?? []).map((link) => ({ label: link.label, href: link.href })),
  ];
  if (instance?.contactEmail) {
    communityLinks.push({ label: 'Contact us', path: CONTACT_URL });
  }

  const reportLinks: FooterLink[] = !reportContent
    ? []
    : (legalPages ?? []).includes('content-policy')
      ? [{ label: 'Report content', routeName: CONTENT_POLICY_URL, hash: CONTENT_POLICY_REPORT_ANCHOR }]
      : instance?.contactEmail
        ? [{ label: 'Report content', path: CONTACT_URL }]
        : [];

  const groups: FooterLinkGroup[] = [
    {
      title: 'Product',
      links: [
        { label: 'Roadmap', href: `${metadata.repositoryUrl}/milestones` },
        { label: 'Changelog', href: repositoryFile('CHANGELOG.md') },
        { label: 'Self-hosting guide', href: repositoryFile('SELF_HOSTING.md') },
        { label: 'Report a problem', href: `${metadata.repositoryUrl}/issues` },
      ],
    },
    {
      title: 'Community',
      links: communityLinks,
    },
    {
      title: 'Open source',
      links: [
        sourceCode,
        { label: 'Licence (AGPL-3.0)', href: repositoryFile('LICENSE') },
        { label: 'Contributing', href: repositoryFile('CONTRIBUTING.md') },
        { label: 'Source First', href: 'https://sourcefirst.com/' },
      ],
    },
    {
      title: 'Legal',
      links: [
        ...legalLinks
          .filter((link) => (legalPages ?? []).includes(link.page))
          .map((link) => ({ label: link.label, routeName: link.routeName })),
        ...reportLinks,
      ],
    },
  ];

  return groups.filter((group) => group.links.length > 0);
}

/**
 * The links of the compact footer (#1580), in one row: the "Community" links of buildFooterLinkGroups, with "Help" first, the
 * "Legal" ones, then the source code. An instance that sets nothing still has "Help" and the source code.
 */
export function buildCompactFooterLinks(...values: Parameters<typeof buildFooterLinkGroups>): FooterLink[] {
  const groups = buildFooterLinkGroups(...values);
  const linksOf = (title: string) => groups.find((group) => group.title === title)?.links ?? [];

  return [...linksOf('Community'), ...linksOf('Legal'), sourceCode];
}
