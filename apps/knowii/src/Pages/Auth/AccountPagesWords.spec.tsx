import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import type * as Common from '@knowii/common';
import { DASHBOARD_URL, EMAIL_VERIFICATION_STATUS_LINK_SENT } from '@knowii/common';
import ConfirmPasswordPage from './ConfirmPassword';
import ForgotPasswordPage from './ForgotPassword';
import VerifyEmailPage from './VerifyEmail';

/*
 * The words of the short account pages (#1572): one or two sentences that say what to do.
 */

vi.mock('@inertiajs/react', () => ({
  Head: () => null,
  Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
  useForm: (initial: Record<string, unknown>) => ({ data: initial, setData: vi.fn(), post: vi.fn(), processing: false, errors: {} }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
const account = vi.hoisted(() => ({ user: null as object | null }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { auth: { user: account.user } } }),
}));

describe('the words of the account pages', () => {
  it('"Forgot password" says what the link does', () => {
    render(<ForgotPasswordPage />);

    expect(screen.getByText('Enter the email address of your account. We send you a link to choose a new password.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Email me a link' })).toBeInTheDocument();
  });

  it('"Confirm password" has the words of the dialog', () => {
    render(<ConfirmPasswordPage />);

    expect(screen.getByText('For your security, confirm your password to continue.')).toBeInTheDocument();
  });

  it('"Confirm password" leads a signed-in person to the start page, not to the page of the visitors (#1580)', () => {
    account.user = { cuid: 'u1' };
    render(<ConfirmPasswordPage />);
    account.user = null;

    expect(screen.getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['#main-content', `/${DASHBOARD_URL}`]);
  });

  it('"Email verification" says what to open, and what to do without the email', () => {
    const { rerender } = render(<VerifyEmailPage status="" />);

    expect(screen.getByText(/open the link in the email that we sent you/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Send the verification email again' })).toBeInTheDocument();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();

    rerender(<VerifyEmailPage status={EMAIL_VERIFICATION_STATUS_LINK_SENT} />);
    expect(screen.getByRole('status')).toHaveTextContent('We sent you a new email. Open its link to verify your email address.');
  });
});
