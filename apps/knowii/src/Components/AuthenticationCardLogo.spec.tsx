import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import AuthenticationCard from './AuthenticationCard';
import AuthenticationCardLogo from './AuthenticationCardLogo';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, ...props }: React.ComponentProps<'a'>) => <a {...props}>{children}</a>,
  usePage: () => ({ props: page.props, url: '/user/confirm-password' }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));

const jetstream = { hasEmailVerification: true };

describe('the logo above a card (#1580)', () => {
  it.each([
    ['a visitor', { auth: { user: null }, jetstream }, 'Knowii home page', '/'],
    ['a member, on "Confirm password"', { auth: { user: { email_verified_at: '2026-01-01' } }, jetstream }, 'Knowii home', '/dashboard'],
    [
      'a person who did not verify their address: the start page does not open for them',
      { auth: { user: { email_verified_at: null } }, jetstream },
      'Knowii home page',
      '/',
    ],
  ])('leads %s where the logo of the header leads', (_who, props, name, href) => {
    page.props = props;
    render(<AuthenticationCardLogo />);

    expect(screen.getByRole('link', { name })).toHaveAttribute('href', href);
  });

  it('stays in the width of a phone with large text (WCAG 1.4.4)', () => {
    page.props = { auth: { user: null }, jetstream };
    render(<AuthenticationCard title="Log in">The form</AuthenticationCard>);

    expect(screen.getByRole('link', { name: 'Knowii home page' }).closest('.w-48')).toHaveClass('max-w-full');
  });
});
