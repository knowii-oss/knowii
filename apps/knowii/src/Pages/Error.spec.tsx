import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import ErrorPage from './Error';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
const layout = vi.hoisted(() => ({ title: '' }));

vi.mock('@inertiajs/react', () => ({
  Head: ({ title }: { title: string }) => <title>{title}</title>,
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: page.props }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, browserPageTitle }: { children: React.ReactNode; browserPageTitle: string }) => {
    layout.title = browserPageTitle;
    return <div data-testid="app-layout">{children}</div>;
  },
}));
vi.mock('@/Components/PageHeader', () => ({ default: () => <header data-testid="guest-header" /> }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => ['', name, ...Object.values(params ?? {})].join('/'),
    writable: true,
  });
});

const props = { instanceName: 'Knowii', tryAgain: null, communityOfReader: null };

const CASES = [
  { status: 403, title: 'No access', reason: 'You do not have access to this page.' },
  { status: 404, title: 'Page not found', reason: 'This page does not exist, or it moved.' },
  { status: 419, title: 'Page expired', reason: 'This page was open for too long. Open it again, then try again.' },
  {
    status: 429,
    title: 'Too many requests',
    reason: 'That was too many requests in a short time. Wait a little, then try again.',
  },
  { status: 500, title: 'Server error', reason: 'Something went wrong on our side. Try again in a minute.' },
  { status: 503, title: 'Under maintenance', reason: 'Knowii is under maintenance. Come back in a few minutes.' },
];

describe('The error page (#1574)', () => {
  beforeEach(() => {
    layout.title = '';
  });

  describe.each(CASES)('$status', ({ status, title, reason }) => {
    it('a signed-in person: the normal layout, the case in words, one line, and "Go to your communities"', () => {
      page.props = { auth: { user: { cuid: 'u1' } } };
      const { container } = render(<ErrorPage {...props} status={status} />);

      expect(screen.getByTestId('app-layout')).toBeInTheDocument();
      expect(screen.queryByTestId('guest-header')).not.toBeInTheDocument();
      expect(layout.title).toBe(title);
      expect(screen.getByRole('heading', { level: 1, name: title })).toBeInTheDocument();
      expect(screen.getByText(reason)).toBeInTheDocument();
      expect(screen.getAllByRole('link')).toHaveLength(1);
      expect(screen.getByRole('link', { name: 'Go to your communities' })).toHaveAttribute('href', '/dashboard');
      expect(container.textContent).not.toContain(String(status));
      expect(container.textContent).not.toMatch(/\p{Extended_Pictographic}/u);
    });

    it('a person who did not verify their address: the home page, because the page of their communities does not open (#1580)', () => {
      page.props = { auth: { user: { cuid: 'u1', email_verified_at: null } }, jetstream: { hasEmailVerification: true } };
      render(<ErrorPage {...props} status={status} />);

      expect(screen.getAllByRole('link').map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
        ['Go to the home page', '/'],
      ]);
    });

    it('a visitor: the layout of the public pages, the document title, and "Go to the home page"', () => {
      page.props = { auth: { user: null } };
      const { container } = render(<ErrorPage {...props} status={status} />);

      expect(screen.queryByTestId('app-layout')).not.toBeInTheDocument();
      expect(screen.getByTestId('guest-header')).toBeInTheDocument();
      expect(document.title).toBe(title);
      expect(screen.getByRole('heading', { level: 1, name: title })).toBeInTheDocument();
      expect(screen.getByText(reason)).toBeInTheDocument();
      expect(within(screen.getByRole('main')).getAllByRole('link')).toHaveLength(1);
      expect(screen.getByRole('link', { name: 'Go to the home page' })).toHaveAttribute('href', '/');
      expect(container.textContent).not.toContain(String(status));
    });
  });

  it('without the shared props (the request never reached the web middleware): the visitor version', () => {
    page.props = {};
    render(<ErrorPage {...props} status={503} />);

    expect(screen.getByTestId('guest-header')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Go to the home page' })).toHaveAttribute('href', '/');
  });

  it('an error that can go away: "Try again" comes first, as a load of the same address by the browser', () => {
    page.props = { auth: { user: null } };
    const { rerender } = render(<ErrorPage {...props} status={503} tryAgain="" />);

    const links = () => [...screen.getByRole('main').querySelectorAll('a')];
    expect(links().map((link) => link.textContent)).toEqual(['Try again', 'Go to the home page']);
    // Empty: the address of the page. The attribute is there, so it is a link for the browser
    expect(links()[0]).toHaveAttribute('href', '');
    expect(links()[0]?.href).toBe(window.location.href);
    // One main button
    expect(links()[0]).toHaveClass('shadow-glow');
    expect(links()[1]).not.toHaveClass('shadow-glow');

    rerender(<ErrorPage {...props} status={500} tryAgain="https://knowii.example/contact" />);
    expect(links()[0]).toHaveAttribute('href', 'https://knowii.example/contact');
  });

  it('a member of the community of the address: the way back to it comes first', () => {
    page.props = { auth: { user: { cuid: 'u1' } } };
    render(<ErrorPage {...props} status={404} communityOfReader={{ name: 'Harbour', slug: 'harbour' }} />);

    const links = screen.getAllByRole('link');
    expect(links.map((link) => link.textContent)).toEqual(['Go to Harbour', 'Go to your communities']);
    expect(links[0]).toHaveAttribute('href', '/communities.show/harbour');
    // A long name takes more lines on a phone
    expect(links[0]).toHaveClass('max-w-full', 'whitespace-normal', 'wrap-anywhere', 'min-h-11');
  });

  it('has the name of the instance in its words, as it is', () => {
    page.props = { auth: { user: null } };
    render(<ErrorPage {...props} status={503} instanceName="Cash $& Co" />);

    expect(screen.getByText('Cash $& Co is under maintenance. Come back in a few minutes.')).toBeInTheDocument();
  });

  it('another status gets the texts of a server error', () => {
    page.props = { auth: { user: null } };
    render(<ErrorPage {...props} status={502} />);

    expect(screen.getByRole('heading', { level: 1, name: 'Server error' })).toBeInTheDocument();
  });
});
