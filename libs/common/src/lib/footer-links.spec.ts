import { describe, expect, it } from 'vitest';
import { LEGAL_PAGE_SLUGS } from './constants';
import type { LegalPageSlug } from './constants';
import { buildCompactFooterLinks, buildFooterLinkGroups } from './footer-links';
import type { InstancePageProp } from './types/jetstream/jetstream-inertia.intf';
import metadata from './metadata.json';

function instanceValues(values: Partial<InstancePageProp> = {}): InstancePageProp {
  return {
    operator: 'Example Ltd',
    contactEmail: 'contact@example.com',
    publisher: null,
    footerNote: null,
    footerLinks: [],
    socialLinks: [],
    ...values,
  };
}

const HELP = { label: 'Help', routeName: 'help.show' };

const legalLinksOf = (legalPages?: readonly LegalPageSlug[] | null) =>
  buildFooterLinkGroups(instanceValues(), legalPages).find((group) => group.title === 'Legal')?.links;

describe('buildFooterLinkGroups (#1653)', () => {
  it('returns the four columns in their order', () => {
    expect(buildFooterLinkGroups(instanceValues(), LEGAL_PAGE_SLUGS).map((group) => group.title)).toEqual([
      'Product',
      'Community',
      'Open source',
      'Legal',
    ]);
  });

  it('puts "Help" and the configured links in the "Community" column, then "Contact us"', () => {
    const groups = buildFooterLinkGroups(
      instanceValues({
        footerLinks: [
          { label: 'Example Community', href: 'https://community.example.com' },
          { label: 'Blog', href: 'https://blog.example.com' },
        ],
      }),
    );

    expect(groups.find((group) => group.title === 'Community')?.links).toEqual([
      HELP,
      { label: 'Example Community', href: 'https://community.example.com' },
      { label: 'Blog', href: 'https://blog.example.com' },
      { label: 'Contact us', path: '/contact' },
    ]);
  });

  it('shows "Help" and "Contact us" when the instance configures no link', () => {
    expect(buildFooterLinkGroups(instanceValues()).find((group) => group.title === 'Community')?.links).toEqual([
      HELP,
      { label: 'Contact us', path: '/contact' },
    ]);
  });

  it('leaves "Contact us" out without a contact address', () => {
    const groups = buildFooterLinkGroups(
      instanceValues({ contactEmail: '', footerLinks: [{ label: 'Blog', href: 'https://blog.example.com' }] }),
    );

    expect(groups.find((group) => group.title === 'Community')?.links).toEqual([HELP, { label: 'Blog', href: 'https://blog.example.com' }]);
  });

  it('has "Help" on every instance, also on one that sets nothing (#1580)', () => {
    for (const instance of [instanceValues({ contactEmail: '' }), null, undefined]) {
      expect(buildFooterLinkGroups(instance).find((group) => group.title === 'Community')?.links).toEqual([HELP]);
    }
  });

  describe('the "Legal" column', () => {
    it('holds every legal page of an instance that has every text, in the order of the footer', () => {
      expect(legalLinksOf(LEGAL_PAGE_SLUGS)).toEqual([
        { label: 'Terms of service', routeName: 'terms-of-service.show' },
        { label: 'Privacy policy', routeName: 'privacy-policy.show' },
        { label: 'Data processing agreement', routeName: 'dpa.show' },
        { label: 'Content policy', routeName: 'content-policy.show' },
        { label: 'Imprint', routeName: 'imprint.show' },
        { label: 'Security', routeName: 'security.show' },
      ]);
    });

    it('holds only the pages that exist, in the order of the footer and not in the order of the list', () => {
      expect(legalLinksOf(['security', 'privacy-policy'])).toEqual([
        { label: 'Privacy policy', routeName: 'privacy-policy.show' },
        { label: 'Security', routeName: 'security.show' },
      ]);
      expect(legalLinksOf(['imprint'])).toEqual([{ label: 'Imprint', routeName: 'imprint.show' }]);
    });

    it('has a link for each slug of a legal page', () => {
      for (const page of LEGAL_PAGE_SLUGS) {
        expect(legalLinksOf([page])).toEqual([expect.objectContaining({ routeName: `${page}.show` })]);
      }
    });

    it('is left out when the instance has no legal text, and without the list', () => {
      for (const legalPages of [[], null, undefined]) {
        expect(legalLinksOf(legalPages)).toBeUndefined();
        expect(buildFooterLinkGroups(instanceValues(), legalPages).map((group) => group.title)).toEqual([
          'Product',
          'Community',
          'Open source',
        ]);
      }
      expect(buildFooterLinkGroups().map((group) => group.title)).toEqual(['Product', 'Community', 'Open source']);
    });
  });

  it('builds the links of the project from the address of the repository, the only key of the metadata', () => {
    expect(Object.keys(metadata)).toEqual(['repositoryUrl']);

    const groups = buildFooterLinkGroups();
    expect(groups.find((group) => group.title === 'Open source')?.links[0]).toEqual({
      label: 'Source code',
      href: 'https://github.com/knowii-oss/knowii',
    });
    expect(groups.find((group) => group.title === 'Product')?.links).toContainEqual({
      label: 'Self-hosting guide',
      href: 'https://github.com/knowii-oss/knowii/blob/main/SELF_HOSTING.md',
    });
  });

  it('offers "Report content" only to a person who reads a community without being a member (#1394)', () => {
    const reportLink = (contactEmail: string, legalPages: readonly LegalPageSlug[], reportContent: boolean) =>
      buildFooterLinkGroups(instanceValues({ contactEmail }), legalPages, reportContent)
        .find((group) => group.title === 'Legal')
        ?.links.find((link) => link.label === 'Report content');

    expect(reportLink('contact@example.com', LEGAL_PAGE_SLUGS, false)).toBeUndefined();
    expect(reportLink('contact@example.com', LEGAL_PAGE_SLUGS, true)).toEqual({
      label: 'Report content',
      routeName: 'content-policy.show',
      hash: 'how-to-report-content',
    });
    // Without a content policy: the contact page, and nothing without an address
    expect(reportLink('contact@example.com', [], true)).toEqual({ label: 'Report content', path: '/contact' });
    expect(reportLink('', [], true)).toBeUndefined();
  });
});

describe('buildCompactFooterLinks (#1580)', () => {
  const blog = { label: 'Blog', href: 'https://blog.example.com' };
  const labels = (...values: Parameters<typeof buildCompactFooterLinks>) => buildCompactFooterLinks(...values).map((link) => link.label);

  it('holds "Help", the links of the instance, "Contact us", the legal pages, "Report content" for who needs it, and the source code', () => {
    const instance = instanceValues({ footerLinks: [blog] });

    expect(labels(instance, ['imprint', 'content-policy'])).toEqual([
      'Help',
      'Blog',
      'Contact us',
      'Content policy',
      'Imprint',
      'Source code',
    ]);
    expect(labels(instance, ['imprint', 'content-policy'], true)).toEqual([
      'Help',
      'Blog',
      'Contact us',
      'Content policy',
      'Imprint',
      'Report content',
      'Source code',
    ]);
    expect(buildCompactFooterLinks(instance).slice(0, 2)).toEqual([HELP, blog]);
  });

  it('has "Contact us" only with a contact address', () => {
    expect(labels(instanceValues())).toEqual(['Help', 'Contact us', 'Source code']);
    expect(labels(instanceValues({ contactEmail: '' }))).toEqual(['Help', 'Source code']);
  });

  it('always has "Help" and the source code, also when the instance sets nothing', () => {
    for (const links of [buildCompactFooterLinks(), buildCompactFooterLinks(null, null), buildCompactFooterLinks(undefined, [])]) {
      expect(links).toEqual([HELP, { label: 'Source code', href: 'https://github.com/knowii-oss/knowii' }]);
    }
  });
});
