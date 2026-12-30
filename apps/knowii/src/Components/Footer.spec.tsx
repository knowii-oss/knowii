import { render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { InstancePageProp, LegalPageSlug } from '@knowii/common';
import { LEGAL_PAGE_SLUGS } from '@knowii/common';
import Footer from './Footer';

const pageProps: {
  newsletter?: { enabled: boolean; turnstileSiteKey: string | null };
  instance?: InstancePageProp;
  legalPages?: LegalPageSlug[];
  auth: { user: { email: string } | null };
  community?: { is_member?: boolean };
} = {
  auth: { user: null },
};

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

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} data-visit {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: pageProps }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
// The form has its own spec: here only its presence matters
vi.mock('@/Components/NewsletterForm', () => ({
  default: ({ defaultEmail }: { defaultEmail?: string }) => <form aria-label="Newsletter" data-email={defaultEmail ?? ''} />,
}));

describe('Footer', () => {
  beforeEach(() => {
    delete pageProps.newsletter;
    delete pageProps.community;
    pageProps.instance = instanceValues();
    // An instance with every legal text, unless a test says otherwise
    pageProps.legalPages = [...LEGAL_PAGE_SLUGS];
    pageProps.auth.user = null;
  });

  it('opens a page of the application without a full load, and any other address as a plain link (#1580)', () => {
    pageProps.instance = instanceValues({ footerLinks: [{ label: 'Status', href: 'https://status.example.org' }] });
    render(<Footer variant="compact" />);

    const links = screen.getAllByRole('link').map((link) => [link.getAttribute('href') ?? '', link.hasAttribute('data-visit')] as const);
    expect(links).toContainEqual(['/help.show', true]);
    expect(links).toContainEqual(['https://status.example.org', false]);
    expect(links.filter(([address, visits]) => address.startsWith('/') !== visits)).toEqual([]);
  });

  it('shows one navigation landmark per link column (#938)', () => {
    render(<Footer />);

    expect(screen.getByRole('contentinfo')).toBeInTheDocument();
    for (const name of ['Product', 'Community', 'Open source', 'Legal']) {
      expect(screen.getByRole('navigation', { name })).toBeInTheDocument();
    }
    const legal = screen.getByRole('navigation', { name: 'Legal' });
    expect(within(legal).getByRole('link', { name: 'Privacy policy' })).toHaveAttribute('href', '/privacy-policy.show');
    expect(within(legal).getByRole('link', { name: 'Data processing agreement' })).toHaveAttribute('href', '/dpa.show');
    expect(within(legal).getByRole('link', { name: 'Imprint' })).toHaveAttribute('href', '/imprint.show');
    expect(within(legal).getByRole('link', { name: 'Content policy' })).toHaveAttribute('href', '/content-policy.show');
    expect(within(legal).getByRole('link', { name: 'Security' })).toHaveAttribute('href', '/security.show');
    expect(screen.getByRole('link', { name: 'Contact us' })).toHaveAttribute('href', '/contact');
    expect(screen.getByRole('link', { name: 'Source First' })).toHaveAttribute('href', 'https://sourcefirst.com/');
  });

  it('gives "Report content" to a reader of a community who is not a member, and to no other reader (#1394)', () => {
    const { rerender } = render(<Footer />);
    expect(screen.queryByRole('link', { name: 'Report content' })).toBeNull();

    pageProps.community = { is_member: true };
    rerender(<Footer variant="full" />);
    expect(screen.queryByRole('link', { name: 'Report content' })).toBeNull();

    pageProps.community = { is_member: false };
    rerender(<Footer variant="full" />);
    expect(screen.getByRole('link', { name: 'Report content' })).toHaveAttribute('href', '/content-policy.show#how-to-report-content');
  });

  it('hides the newsletter form while the instance configures no list', () => {
    pageProps.newsletter = { enabled: false, turnstileSiteKey: null };
    render(<Footer />);

    expect(screen.queryByRole('form', { name: 'Newsletter' })).toBeNull();
  });

  it('shows the newsletter form with the address of the signed-in member', () => {
    pageProps.newsletter = { enabled: true, turnstileSiteKey: 'site-key' };
    pageProps.auth.user = { email: 'ada@example.com' };
    render(<Footer />);

    expect(screen.getByRole('form', { name: 'Newsletter' })).toHaveAttribute('data-email', 'ada@example.com');
  });

  it('shows one row of links and the bottom line in the compact variant (#1580)', () => {
    pageProps.newsletter = { enabled: true, turnstileSiteKey: 'site-key' };
    pageProps.instance = instanceValues({
      publisher: 'Example Ltd',
      footerNote: 'Made in Ireland.',
      footerLinks: [{ label: 'Blog', href: 'https://blog.example.com' }],
    });
    pageProps.legalPages = ['terms-of-service', 'security'];
    render(<Footer variant="compact" />);

    const links = within(screen.getByRole('navigation', { name: 'About this site' })).getAllByRole('link');
    expect(links.map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
      ['Help', '/help.show'],
      ['Blog', 'https://blog.example.com'],
      ['Contact us', '/contact'],
      ['Terms of service', '/terms-of-service.show'],
      ['Security', '/security.show'],
      ['Source code', 'https://github.com/knowii-oss/knowii'],
    ]);
    expect(screen.getAllByRole('navigation')).toHaveLength(1);
    // One row that wraps, with targets of 44 px on a phone
    expect(screen.getByRole('list')).toHaveClass('flex-wrap');
    links.forEach((link) => expect(link).toHaveClass('touch-target'));
    // The line of the publisher comes last
    expect(screen.getByRole('contentinfo')).toHaveTextContent(/Source code© .* Made in Ireland\.$/);
    expect(screen.queryByRole('form', { name: 'Newsletter' })).toBeNull();
    expect(screen.getByText(`© ${new Date().getFullYear()} Example Ltd. Made in Ireland.`)).toBeInTheDocument();
  });

  it('gives "Report content" in the compact variant to a reader who is not a member', () => {
    pageProps.community = { is_member: false };
    render(<Footer variant="compact" />);

    expect(screen.getByRole('link', { name: 'Report content' })).toHaveAttribute('href', '/content-policy.show#how-to-report-content');
  });

  it.each([
    ['a visitor', null],
    ['a signed-in person', { email: 'ada@example.com' }],
  ])('always has Help and the source code in the compact variant for %s, also when the instance sets nothing', (_reader, user) => {
    pageProps.auth.user = user;
    delete pageProps.instance;
    delete pageProps.legalPages;
    render(<Footer variant="compact" />);

    expect(screen.getAllByRole('link').map((link) => link.textContent)).toEqual(['Help', 'Source code']);
    expect(screen.queryByText(/©/)).toBeNull();
  });

  it('shows each link of the instance, also with the words of a legal page', () => {
    const complaints = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    pageProps.instance = instanceValues({ footerLinks: [{ label: 'Imprint', href: 'https://example.com/imprint' }] });
    pageProps.legalPages = ['imprint'];
    render(<Footer variant="compact" />);

    expect(screen.getAllByRole('link', { name: 'Imprint' })).toHaveLength(2);
    expect(complaints).not.toHaveBeenCalled();
    complaints.mockRestore();
  });

  it('is full on the home page of the site, and compact on every other page (#1580)', () => {
    const sources = import.meta.glob<string>(['../**/*.tsx', '!../**/*.{spec,stories}.tsx'], {
      query: '?raw',
      import: 'default',
      eager: true,
    });
    const full = Object.entries(sources)
      .filter(([, source]) => (source.match(/<Footer\b[^>]*>/g) ?? []).some((tag) => tag !== '<Footer variant="compact" />'))
      .map(([file]) => file);

    expect(full).toEqual(['../Pages/Welcome.tsx']);
  });

  it('is on every page: in its layout, or after each card of a page without a layout (#1580)', () => {
    const pages = import.meta.glob<string>(['../Pages/**/*.tsx', '!../Pages/**/Partials/*.tsx', '!../Pages/**/*.spec.tsx'], {
      query: '?raw',
      import: 'default',
      eager: true,
    });
    const without = Object.entries(pages)
      .filter(([, source]) => {
        const cards = source.match(/<\/AuthenticationCard>/g)?.length ?? 0;
        const footers = source.match(/<Footer\b/g)?.length ?? 0;
        return footers < Math.max(cards, /<(App|Site)Layout\b/.test(source) ? 0 : 1);
      })
      .map(([file]) => file);

    expect(without).toEqual([]);
    expect(Object.keys(pages).length).toBeGreaterThan(40);
  });

  describe('the legal pages of the instance (#1653)', () => {
    const legalLinks = () => within(screen.getByRole('navigation', { name: 'Legal' })).getAllByRole('link');

    it('links every legal page of an instance that has every text', () => {
      render(<Footer />);

      expect(legalLinks().map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
        ['Terms of service', '/terms-of-service.show'],
        ['Privacy policy', '/privacy-policy.show'],
        ['Data processing agreement', '/dpa.show'],
        ['Content policy', '/content-policy.show'],
        ['Imprint', '/imprint.show'],
        ['Security', '/security.show'],
      ]);
    });

    it('links only the legal pages that exist', () => {
      pageProps.legalPages = ['privacy-policy', 'imprint'];
      render(<Footer />);

      expect(legalLinks().map((link) => link.textContent)).toEqual(['Privacy policy', 'Imprint']);
      expect(screen.queryByRole('link', { name: 'Terms of service' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Data processing agreement' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Content policy' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Security' })).toBeNull();
    });

    it('has no "Legal" column when the instance has no legal text, and keeps the other columns', () => {
      pageProps.legalPages = [];
      render(<Footer />);

      expect(screen.queryByRole('navigation', { name: 'Legal' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Privacy policy' })).toBeNull();
      for (const name of ['Product', 'Community', 'Open source']) {
        expect(screen.getByRole('navigation', { name })).toBeInTheDocument();
      }
    });

    it('has no "Legal" column without the prop', () => {
      delete pageProps.legalPages;
      render(<Footer />);

      expect(screen.queryByRole('navigation', { name: 'Legal' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Imprint' })).toBeNull();
    });
  });

  describe('the values of the instance (#1653)', () => {
    it('shows the publisher and the note of the instance in the bottom line', () => {
      pageProps.instance = instanceValues({ publisher: 'Example Ltd', footerNote: 'Made in Ireland.' });
      render(<Footer />);

      expect(screen.getByText(`© ${new Date().getFullYear()} Example Ltd. Made in Ireland.`)).toBeInTheDocument();
    });

    it('shows the publisher alone, or the note alone', () => {
      pageProps.instance = instanceValues({ publisher: 'Example Ltd' });
      const { unmount } = render(<Footer />);
      expect(screen.getByText(`© ${new Date().getFullYear()} Example Ltd.`)).toBeInTheDocument();
      unmount();

      pageProps.instance = instanceValues({ footerNote: 'Made in Ireland.' });
      render(<Footer />);
      expect(screen.getByText('Made in Ireland.')).toBeInTheDocument();
      expect(screen.queryByText(/©/)).toBeNull();
    });

    it('shows no bottom line when the instance names no publisher and gives no note', () => {
      const { container } = render(<Footer />);

      expect(screen.queryByText(/©/)).toBeNull();
      expect(container.querySelector('p.text-xs')).toBeNull();
    });

    it('shows "Help" and the configured links in the "Community" column, then "Contact us"', () => {
      pageProps.instance = instanceValues({
        footerLinks: [
          { label: 'Example Community', href: 'https://community.example.com' },
          { label: 'Blog', href: 'https://blog.example.com' },
        ],
      });
      render(<Footer />);

      const links = within(screen.getByRole('navigation', { name: 'Community' })).getAllByRole('link');
      expect(links.map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
        ['Help', '/help.show'],
        ['Example Community', 'https://community.example.com'],
        ['Blog', 'https://blog.example.com'],
        ['Contact us', '/contact'],
      ]);
    });

    it('hides "Contact us" and the mail icon when the instance gives no contact address', () => {
      pageProps.instance = instanceValues({ contactEmail: '', footerLinks: [{ label: 'Blog', href: 'https://blog.example.com' }] });
      render(<Footer />);

      expect(screen.queryByRole('link', { name: 'Contact us' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Email Knowii' })).toBeNull();
      expect(within(screen.getByRole('navigation', { name: 'Community' })).getByRole('link', { name: 'Blog' })).toBeInTheDocument();
    });

    it('shows the mail icon with the contact address and the repository icon of the project', () => {
      render(<Footer />);

      expect(screen.getByRole('link', { name: 'Email Knowii' })).toHaveAttribute('href', 'mailto:contact@example.com');
      expect(screen.getByRole('link', { name: 'Knowii on GitHub' })).toHaveAttribute('href', 'https://github.com/knowii-oss/knowii');
      // A mail to the team is not the main action of the page (#1602)
      expect(screen.getByRole('link', { name: 'Email Knowii' }).className).toBe(
        screen.getByRole('link', { name: 'Knowii on GitHub' }).className,
      );
    });

    it('shows one icon link per social link, named after its service', () => {
      pageProps.instance = instanceValues({
        socialLinks: [
          { property: 'social_link_linkedin', href: 'https://social.example.com/example' },
          { property: 'social_link_youtube', href: 'https://video.example.com/example' },
        ],
      });
      render(<Footer />);

      expect(screen.getByRole('link', { name: 'LinkedIn' })).toHaveAttribute('href', 'https://social.example.com/example');
      expect(screen.getByRole('link', { name: 'YouTube' })).toHaveAttribute('href', 'https://video.example.com/example');
      expect(screen.queryByRole('link', { name: 'X (Twitter)' })).toBeNull();
    });

    it('shows nothing of an instance without the prop: no bottom line, no mail icon, no social icon, and "Help" alone in the "Community" column', () => {
      delete pageProps.instance;
      render(<Footer />);

      expect(screen.queryByText(/©/)).toBeNull();
      expect(screen.queryByRole('link', { name: 'Email Knowii' })).toBeNull();
      expect(screen.queryByRole('link', { name: 'Contact us' })).toBeNull();
      expect(
        within(screen.getByRole('navigation', { name: 'Community' }))
          .getAllByRole('link')
          .map((link) => link.textContent),
      ).toEqual(['Help']);
      // The project stays: its repository icon and its columns
      expect(screen.getByRole('link', { name: 'Knowii on GitHub' })).toBeInTheDocument();
      for (const name of ['Product', 'Open source', 'Legal']) {
        expect(screen.getByRole('navigation', { name })).toBeInTheDocument();
      }
      const brandIcons = screen.getAllByRole('link').filter((link) => link.getAttribute('aria-label') !== null);
      expect(brandIcons.map((link) => link.getAttribute('aria-label'))).toEqual(['Knowii on GitHub']);
    });
  });
});
