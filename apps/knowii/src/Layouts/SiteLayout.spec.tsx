import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import SiteLayout from './SiteLayout';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
const layout = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', () => ({
  Head: ({ title }: { title: string }) => <title>{title}</title>,
  usePage: () => ({ props: page.props }),
}));
vi.mock('./AppLayout', () => ({
  default: ({ children, ...props }: { children: React.ReactNode }) => {
    layout.props = props;
    return <main data-testid="app-layout">{children}</main>;
  },
}));
const header = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@/Components/PageHeader', () => ({
  default: (props: Record<string, unknown>) => {
    header.props = props;
    return <header data-testid="site-header" />;
  },
}));
vi.mock('@/Components/Footer', () => ({ default: ({ variant }: { variant?: string }) => <footer data-variant={variant} /> }));

const show = () =>
  render(
    <SiteLayout title="Imprint" contentWidth="form">
      <h1>Imprint</h1>
    </SiteLayout>,
  );

describe('The layout of the pages of the site (#1580)', () => {
  beforeEach(() => {
    layout.props = {};
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
  });

  it('gives a member the header of a member, with the way home in the path and the title in the content', () => {
    page.props = { auth: { user: { cuid: 'u1', email_verified_at: '2026-01-01' } }, jetstream: { hasEmailVerification: true } };
    show();

    expect(screen.getByTestId('app-layout')).toContainElement(screen.getByRole('heading', { name: 'Imprint' }));
    expect(screen.queryByTestId('site-header')).toBeNull();
    expect(layout.props).toMatchObject({
      browserPageTitle: 'Imprint',
      breadcrumbItems: [{ label: 'Imprint' }],
      breadcrumbHome: { label: 'Home', href: '/dashboard' },
      titleInContent: true,
      contentWidth: 'form',
    });
  });

  it('gives a member of an instance without the check of the address the same header', () => {
    page.props = { auth: { user: { cuid: 'u1', email_verified_at: null } }, jetstream: { hasEmailVerification: false } };
    show();

    expect(screen.getByTestId('app-layout')).toBeInTheDocument();
  });

  it.each([
    ['a visitor', { auth: { user: null }, jetstream: { hasEmailVerification: true } }],
    ['a person whose address is not verified', { auth: { user: { email_verified_at: null } }, jetstream: { hasEmailVerification: true } }],
    ['an answer without the shared props', {}],
  ])('gives %s the header of the site, the tab title and the compact footer under the content', (_, props) => {
    page.props = props;
    show();

    expect(screen.queryByTestId('app-layout')).toBeNull();
    expect(screen.getByTestId('site-header')).toBeInTheDocument();
    // The logo is the link to the home page of the site, and nothing else is in the bar but the theme
    expect(header.props).toEqual({
      compact: true,
      addLinkOnLogo: true,
      showLogoutButton: false,
      showLoginButton: false,
      showRegisterButton: false,
    });
    expect(document.title).toBe('Imprint');
    expect(screen.getByRole('main')).toContainElement(screen.getByRole('heading', { name: 'Imprint' }));
    // A footer in the main part is no landmark
    const footer = screen.getByRole('contentinfo');
    expect(footer).toHaveAttribute('data-variant', 'compact');
    expect(screen.getByRole('main')).not.toContainElement(footer);
  });
});
