import type { ReactElement } from 'react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, router } from '@inertiajs/react';
import type * as Inertia from '@inertiajs/react';
import type * as Common from '@knowii/common';
import ConfirmPasswordPage from './ConfirmPassword';
import FinishSignUpPage from './FinishSignUp';
import LoginPage from './Login';
import ResetPasswordPage from './ResetPassword';

/*
 * What a form with a password keeps after a send, with the real form of Inertia: only the network is replaced. The server
 * answered: the password goes. No answer: the person tries again with the same password
 */
vi.mock('@inertiajs/react', async (importOriginal) => ({ ...(await importOriginal<typeof Inertia>()), Head: () => null }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { oidc: null, jetstream: { hasTermsAndPrivacyPolicyFeature: false } } }),
}));

const PAGE = { component: 'Auth', url: '/', version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };
const refusal = (errors: Record<string, string>) => () =>
  Promise.resolve({ status: 200, headers: { 'x-inertia': 'true' }, data: JSON.stringify({ ...PAGE, props: { errors } }) });
const noNetwork = () => Promise.reject(new Error('No network'));

const request = vi.fn();
let ignore: () => void = () => undefined;

beforeAll(() => {
  router.init({
    initialPage: PAGE as never,
    resolveComponent: () => Promise.resolve(() => null) as never,
    swapComponent: () => Promise.resolve(),
  });
  http.setClient({ request });
  // The message of a lost connection is the work of LostConnection
  ignore = router.on('networkError', (event) => event.preventDefault());
  return () => ignore();
});
afterEach(() => request.mockReset());

const PASSWORD = 'A-strong-password-2026!';

describe.each<[string, () => ReactElement, string, string[]]>([
  ['the sign-in', () => <LoginPage canResetPassword status="" />, 'Log in', ['password']],
  [
    'the end of a sign-up',
    () => <FinishSignUpPage token="t" valid email="g@example.com" name="Grace" />,
    'Create my account',
    ['password', 'password_confirmation'],
  ],
  ['a new password', () => <ResetPasswordPage token="t" email="g@example.com" />, 'Reset password', ['password', 'password_confirmation']],
  ['the check of the password', () => <ConfirmPasswordPage />, 'Confirm', ['password']],
])('the password of %s', (_name, page, button, names) => {
  const fields = () => names.map((name) => document.querySelector<HTMLInputElement>(`input[name="${name}"], #${name}`)!);
  const send = async () => {
    const email = document.querySelector<HTMLInputElement>('input#email');
    if (email?.value === '') {
      await userEvent.type(email, 'g@example.com');
    }
    for (const field of fields()) {
      await userEvent.clear(field);
      await userEvent.type(field, PASSWORD);
    }
    await userEvent.click(screen.getByRole('button', { name: button }));
    await waitFor(() => expect(request).toHaveBeenCalledOnce());
    await waitFor(() => expect(screen.getByRole('button', { name: button })).toBeEnabled());
  };

  it('stays when the server does not answer', async () => {
    request.mockImplementation(noNetwork);
    render(page());

    await send();

    fields().forEach((field) => expect(field).toHaveValue(PASSWORD));
  });

  it('goes when the server refuses it', async () => {
    request.mockImplementation(refusal({ password: 'Refused' }));
    render(page());

    await send();

    await waitFor(() => fields().forEach((field) => expect(field).toHaveValue('')));
    expect(await screen.findByText('Refused')).toBeInTheDocument();
  });
});
