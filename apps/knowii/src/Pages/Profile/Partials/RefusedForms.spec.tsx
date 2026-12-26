import type { ReactElement } from 'react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, router } from '@inertiajs/react';
import type * as Inertia from '@inertiajs/react';
import type * as Common from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import ConfirmPasswordPage from '@/Pages/Auth/ConfirmPassword';
import FinishSignUpPage from '@/Pages/Auth/FinishSignUp';
import ForgotPasswordPage from '@/Pages/Auth/ForgotPassword';
import LoginPage from '@/Pages/Auth/Login';
import RegisterPage from '@/Pages/Auth/Register';
import ResetPasswordPage from '@/Pages/Auth/ResetPassword';
import TwoFactorChallengePage from '@/Pages/Auth/TwoFactorChallenge';
import DeleteUserForm from './DeleteUserForm';
import LogoutOtherBrowserSessionsForm from './LogoutOtherBrowserSessionsForm';

/*
 * A form that the server refuses gives the focus to its first field with an error, once the field is no longer disabled by the
 * send. With the real form of Inertia: only the network is replaced
 */
vi.mock('@inertiajs/react', async (importOriginal) => ({ ...(await importOriginal<typeof Inertia>()), Head: () => null }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { oidc: null, auth: { user: { cuid: 'u1' } }, jetstream: { hasTermsAndPrivacyPolicyFeature: false } } }),
}));

const PAGE = { component: 'Page', url: '/', version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };
const request = vi.fn();
const refuses = (field: string, bag: string | null) => {
  const errors = { [field]: 'Refused' };
  request.mockResolvedValue({
    status: 200,
    headers: { 'x-inertia': 'true' },
    data: JSON.stringify({ ...PAGE, props: { errors: bag === null ? errors : { [bag]: errors, ...errors } } }),
  });
};

beforeAll(() => {
  router.init({
    initialPage: PAGE as never,
    resolveComponent: () => Promise.resolve(() => null) as never,
    swapComponent: () => Promise.resolve(),
  });
  http.setClient({ request });
});
afterEach(() => request.mockReset());

const deletion = { proof: 'password', two_factor: true, label: null, confirmed_until: null, error: null, status: null } as never;

describe('the focus after a refusal', () => {
  it.each<[string, () => ReactElement, () => Promise<void>, string, string]>([
    [
      'the sign-in',
      () => <LoginPage canResetPassword status="" />,
      async () => {
        await userEvent.type(screen.getByLabelText('Email'), 'g@example.com');
        await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret');
        await userEvent.click(screen.getByRole('button', { name: 'Log in' }));
      },
      'email',
      'Email',
    ],
    [
      'the sign-in link',
      () => <LoginPage canResetPassword status="" />,
      async () => {
        await userEvent.click(screen.getByRole('button', { name: 'Email me a sign-in link instead' }));
        await userEvent.type(screen.getByLabelText('Email'), 'g@example.com');
        await userEvent.click(screen.getByRole('button', { name: 'Email me a link' }));
      },
      'email',
      'Email',
    ],
    [
      'a forgotten password',
      () => <ForgotPasswordPage />,
      async () => {
        await userEvent.type(screen.getByLabelText('Email'), 'g@example.com');
        await userEvent.click(screen.getByRole('button', { name: 'Email me a link' }));
      },
      'email',
      'Email',
    ],
    [
      'a new password',
      () => <ResetPasswordPage token="t" email="g@example.com" />,
      async () => {
        await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret-secret');
        await userEvent.type(screen.getByLabelText('Confirm password'), 'secret-secret');
        await userEvent.click(screen.getByRole('button', { name: 'Reset password' }));
      },
      'password',
      'Password',
    ],
    [
      'the check of the password',
      () => <ConfirmPasswordPage />,
      async () => {
        await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret');
        await userEvent.click(screen.getByRole('button', { name: 'Confirm' }));
      },
      'password',
      'Password',
    ],
    [
      'the code of the second factor',
      () => <TwoFactorChallengePage />,
      async () => {
        await userEvent.type(screen.getByLabelText('Code'), '123456');
        await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));
      },
      'code',
      'Code',
    ],
    [
      'a recovery code',
      () => <TwoFactorChallengePage />,
      async () => {
        await userEvent.click(screen.getByRole('button', { name: 'Use a recovery code' }));
        await userEvent.type(screen.getByLabelText('Recovery code'), 'abc');
        await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));
      },
      'recovery_code',
      'Recovery code',
    ],
    [
      // The server gives the error of an empty form to "code"
      'an empty recovery code',
      () => <TwoFactorChallengePage />,
      async () => {
        await userEvent.click(screen.getByRole('button', { name: 'Use a recovery code' }));
        await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));
      },
      'code',
      'Recovery code',
    ],
    [
      'the sign-up',
      () => <RegisterPage turnstileSiteKey={null} />,
      async () => {
        await userEvent.type(screen.getByLabelText('Name'), 'Grace');
        await userEvent.type(screen.getByLabelText('Email'), 'g@example.com');
        await userEvent.click(screen.getByRole('button', { name: 'Register' }));
      },
      'name',
      'Name',
    ],
    [
      'the end of a sign-up',
      () => <FinishSignUpPage token="t" valid email="g@example.com" name="Grace" />,
      async () => {
        await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret-secret');
        await userEvent.type(screen.getByLabelText('Confirm password'), 'secret-secret');
        await userEvent.click(screen.getByRole('button', { name: 'Create my account' }));
      },
      'password',
      'Password',
    ],
    [
      'the delete of the account',
      () => <DeleteUserForm deletion={deletion} />,
      async () => {
        await userEvent.click(screen.getByRole('button', { name: /Delete/ }));
        const code = await screen.findByLabelText('Enter the code of your authenticator app or a recovery code.');
        await userEvent.type(screen.getByLabelText('Enter your password to confirm.'), 'secret');
        await userEvent.type(code, '123456');
        await userEvent.click(screen.getAllByRole('button', { name: 'Delete my account' }).at(-1)!);
      },
      'code',
      'Enter the code of your authenticator app or a recovery code.',
    ],
    [
      'the sign-out of the other browsers',
      () => <LogoutOtherBrowserSessionsForm sessions={[]} />,
      async () => {
        await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));
        await userEvent.type(await screen.findByLabelText('Enter your password to confirm.'), 'secret');
        await userEvent.click(screen.getAllByRole('button', { name: 'Sign out of other browsers' }).at(-1)!);
      },
      'password',
      'Enter your password to confirm.',
    ],
  ])('%s', async (_name, form, send, field, label) => {
    refuses(field, null);
    render(<AppDataProvider>{form()}</AppDataProvider>);

    await send();

    expect(await screen.findByText('Refused')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByLabelText(label, { exact: true })).toHaveFocus());
  });
});
