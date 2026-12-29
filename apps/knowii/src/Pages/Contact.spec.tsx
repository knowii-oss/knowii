import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import type { InstancePageProp } from '@knowii/common';
import ContactPage from './Contact';

const pageProps: { instance?: InstancePageProp; auth: { user: { cuid: string } | null } } = { auth: { user: null } };

vi.mock('@inertiajs/react', () => ({
  Head: ({ title }: { title: string }) => <title>{title}</title>,
  usePage: () => ({ props: pageProps }),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children }: { children: React.ReactNode }) => <main data-testid="app-layout">{children}</main>,
}));
vi.mock('@/Components/PageHeader', () => ({ default: () => <header /> }));
vi.mock('@/Components/Footer', () => ({ default: () => <footer /> }));

describe('ContactPage (#1653)', () => {
  beforeEach(() => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
    pageProps.auth.user = null;
    pageProps.instance = {
      operator: 'Example Ltd',
      contactEmail: 'hello@example.com',
      publisher: null,
      footerNote: null,
      footerLinks: [],
      socialLinks: [],
    };
  });

  it('shows the contact address of the instance as a mail link', () => {
    render(<ContactPage />);

    expect(screen.getByRole('heading', { level: 1, name: 'Contact us' })).toBeInTheDocument();
    expect(screen.getByText(/You can contact us at the following address:/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'hello@example.com' })).toHaveAttribute('href', 'mailto:hello@example.com');
  });

  it('has one name, in the tab and as its title', () => {
    render(<ContactPage />);

    expect(document.title).toBe('Contact us');
  });

  it('keeps the header of a member (#1580)', () => {
    pageProps.auth.user = { cuid: 'u1' };
    render(<ContactPage />);

    expect(screen.getByTestId('app-layout')).toContainElement(screen.getByRole('link', { name: 'hello@example.com' }));
  });

  it('shows no address and no mail link without the values of the instance', () => {
    delete pageProps.instance;
    render(<ContactPage />);

    expect(screen.getByRole('heading', { level: 1, name: 'Contact us' })).toBeInTheDocument();
    expect(screen.queryByText(/You can contact us/)).toBeNull();
    expect(within(screen.getByRole('main')).queryByRole('link')).toBeNull();
  });
});
