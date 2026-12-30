import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import { buildFooterLinkGroups, LEGAL_PAGE_SLUGS } from '@knowii/common';
import type { InstancePageProp } from '@knowii/common';
import linksByReader from '../../../../tests/Fixtures/help-links.json';
import HelpPage from './Help';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, ...props }: React.ComponentProps<'a'>) => <a {...props}>{children}</a>,
  usePage: () => ({ props: page.props, url: '/help' }),
}));
// The name of the route, with a mark for the address of the community, as in the list of the links
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params?: { communitySlug?: string }) => (params?.communitySlug === 'garden' ? `${name}:community` : name),
}));
const layout = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@/Layouts/SiteLayout', () => ({
  default: ({ children, ...props }: { children: React.ReactNode }) => {
    layout.props = props;
    return <main>{children}</main>;
  },
}));

const INSTANCE: InstancePageProp = {
  operator: 'Example Ltd',
  contactEmail: 'hello@example.org',
  publisher: null,
  footerNote: null,
  footerLinks: [{ label: 'Status', href: 'https://status.example.org' }],
  socialLinks: [{ property: 'social_link_mastodon', href: 'https://social.example.org/@example' }],
};
const VERIFIED = { cuid: 'u1', email_verified_at: '2026-11-09T10:00:00Z' };

type Reader = keyof typeof linksByReader;
type HelpProps = React.ComponentProps<typeof HelpPage>;
const NONE: HelpProps = { onlyCommunitySlug: null, runsCommunity: false };

/**
 * What the server gives for each kind of person: `HelpPageTest.php` holds it
 */
const READERS: Record<Reader, { user: object | null; communityCount?: number; props: HelpProps }> = {
  visitor: { user: null, props: NONE },
  // Their community stays closed until the address is verified
  unverified: {
    user: { cuid: 'u1', email_verified_at: null },
    communityCount: 1,
    props: { onlyCommunitySlug: 'garden', runsCommunity: true },
  },
  'member of nothing': { user: VERIFIED, communityCount: 0, props: NONE },
  member: { user: VERIFIED, communityCount: 1, props: { onlyCommunitySlug: 'garden', runsCommunity: false } },
  'member of two': { user: VERIFIED, communityCount: 2, props: NONE },
  owner: { user: VERIFIED, communityCount: 1, props: { onlyCommunitySlug: 'garden', runsCommunity: true } },
  'owner of two': { user: VERIFIED, communityCount: 2, props: { onlyCommunitySlug: null, runsCommunity: true } },
};
const readers = Object.keys(READERS) as Reader[];

function show(reader: Reader) {
  const { user, communityCount, props } = READERS[reader];
  page.props = { ...page.props, auth: { user }, ...(communityCount !== undefined && { communityCount }) };
  return render(<HelpPage {...props} />);
}

const addresses = () => screen.getAllByRole('link').map((link) => link.getAttribute('href') ?? '');
const isOfThisSite = (address: string) => !/^(https?|mailto):/.test(address);
const titles = () => screen.getAllByRole('heading', { level: 2 }).map((title) => title.textContent);

beforeEach(() => {
  page.props = { jetstream: { hasEmailVerification: true }, instance: INSTANCE, legalPages: LEGAL_PAGE_SLUGS };
});

describe('the page Help (#1580)', () => {
  it.each(readers)('has only links that open for a reader of the kind "%s": the list that HelpPageTest.php opens', (reader) => {
    show(reader);

    expect(addresses().filter(isOfThisSite)).toEqual(linksByReader[reader]);
  });

  it('has the name "Help" in the tab and as its title', () => {
    show('visitor');

    expect(layout.props['title']).toBe('Help');
    expect(screen.getByRole('heading', { level: 1, name: 'Help' })).toBeInTheDocument();
  });

  it('tells a visitor first how to take part and to sign in, and nothing about the pages of an account', () => {
    show('visitor');

    expect(titles()).toEqual([
      'Take part in a community',
      'A question about this site',
      'Rules and privacy',
      'The software behind this site',
    ]);
    expect(screen.getByText(/Open the link that you got from the community: it shows how to join\. No link\?/)).toBeInTheDocument();
  });

  it('tells a person who did not verify their address how to go on, also with a wrong address', () => {
    show('unverified');

    expect(titles()[0]).toBe('Verify your email address');
    expect(screen.getByRole('link', { name: 'Email verification' })).toHaveAttribute('href', 'verification.notice');
    expect(screen.getByText('Is the address wrong? Change it in your account settings.')).toBeInTheDocument();
    expect(titles()).not.toContain('Where things are');
  });

  it('gives a member the people of their community, the places of their account and the marks of a text', () => {
    show('member');

    expect(titles()).toEqual([
      'A question about a community',
      'Where things are',
      'Bold words, lists and links in a text',
      'A question about this site',
      'Rules and privacy',
      'The software behind this site',
    ]);
    expect(screen.getByRole('link', { name: 'See the team of your community' })).toBeInTheDocument();
    expect(screen.getAllByRole('term').map((name) => name.textContent)).toEqual([
      'Emails and notifications',
      'Your name, picture and password',
      'Join a community',
      'Events',
      'Report a text',
    ]);
    expect(within(screen.getByRole('table', { name: 'Formatting help' })).getByText('@ada')).toBeInTheDocument();
  });

  it('says where the team of each community is to a member of several', () => {
    show('member of two');

    expect(screen.getByText(/Open the community, then "See the team"\./)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /See the team/ })).toBeNull();
  });

  it('says nothing about a community to a member of nothing, but how to join one', () => {
    show('member of nothing');

    expect(titles()[0]).toBe('Where things are');
    expect(screen.getAllByRole('term').map((name) => name.textContent)).toEqual([
      'Emails and notifications',
      'Your name, picture and password',
      'Join a community',
    ]);
    expect(screen.queryByText('@ada')).toBeNull();
  });

  it.each([
    ['owner', 'one community: the link opens its settings', 1],
    ['owner of two', 'several: the words say where the settings are', 0],
  ] as const)('gives the kind "%s" the settings of the community. %s', (reader, _how, links) => {
    show(reader);

    expect(screen.getAllByRole('term').map((name) => name.textContent)).toContain('Run your community');
    expect(screen.queryAllByRole('link', { name: 'Settings of your community' })).toHaveLength(links);
    expect(screen.queryAllByText(/Open the community, then "Settings"\. On a phone, press "Spaces" first\./)).toHaveLength(1 - links);
  });

  it('says who runs the site and how to reach them, with their links as words', () => {
    show('visitor');

    const part = within(screen.getByRole('region', { name: 'A question about this site' }));
    expect(part.getByText(/runs this site/)).toHaveTextContent('Example Ltd runs this site. Write to this address:');
    expect(part.getByRole('link', { name: 'hello@example.org' })).toHaveAttribute('href', 'mailto:hello@example.org');
    expect(part.getByRole('link', { name: 'Status' })).toHaveAttribute('href', 'https://status.example.org');
    expect(part.getByRole('link', { name: 'Mastodon' })).toHaveAttribute('href', 'https://social.example.org/@example');
  });

  it('is true on an instance that sets nothing: no address, no legal text, no empty part', () => {
    page.props = { jetstream: { hasEmailVerification: true }, legalPages: [] };
    show('visitor');

    expect(titles()).toEqual(['Take part in a community', 'A question about this site', 'The software behind this site']);
    expect(screen.getByText('The people who run this site answer it. There is no address to write to here.')).toBeInTheDocument();
    expect(addresses().filter(isOfThisSite)).toEqual(['login', '/']);
  });

  it('has every link of the program that the small footer does not have', () => {
    show('member');

    const program = within(screen.getByRole('region', { name: 'The software behind this site' }));
    const groups = buildFooterLinkGroups(INSTANCE).filter(({ title }) => title === 'Product' || title === 'Open source');
    expect(program.getAllByRole('link').map((link) => link.textContent)).toEqual([
      'What Knowii is',
      ...groups.flatMap(({ links }) => links.map(({ label }) => label)),
    ]);
  });

  it.each(readers)('says nothing about prices or plans to the kind "%s"', (reader) => {
    const { container } = show(reader);

    expect(container.textContent).not.toMatch(/\b(price|prices|plan|plans|free|pay|paid|cost|costs|upgrade|subscription)\b/i);
  });

  it.each(readers)('has targets of 44 px on a phone and no automated violation (axe) for the kind "%s"', async (reader) => {
    const { container } = show(reader);

    screen.getAllByRole('link').forEach((link) => expect(link).toHaveClass('touch-target'));
    const { violations } = await axe.run(container, { rules: { 'color-contrast': { enabled: false } } });
    expect(violations.map(({ id }) => id)).toEqual([]);
  });
});
