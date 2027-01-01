import type { ReactElement } from 'react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type * as Common from '@knowii/common';
import type { CurrentUser } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import ApiTokensPage from './API/Index';
import ConfirmPasswordPage from './Auth/ConfirmPassword';
import FinishSignUpPage from './Auth/FinishSignUp';
import ForgotPasswordPage from './Auth/ForgotPassword';
import LoginPage from './Auth/Login';
import RegisterPage from './Auth/Register';
import ResetPasswordPage from './Auth/ResetPassword';
import TwoFactorChallengePage from './Auth/TwoFactorChallenge';
import DeleteUserForm from './Profile/Partials/DeleteUserForm';
import LogoutOtherBrowserSessionsForm from './Profile/Partials/LogoutOtherBrowserSessionsForm';
import UpdatePasswordForm from './Profile/Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Profile/Partials/UpdateProfileInformationForm';
import { ownRecordingFixture } from '@/test-utils/events';

/*
 * Each field of the sign-in pages and of the account settings says that it is invalid and why (#1573): the server refuses
 * every field here, and each error is in the description of one invalid field.
 */

const refused = vi.hoisted(() => ({ fields: true }));

vi.mock('@inertiajs/react', async () => {
  const React = await import('react');
  return {
    Head: () => null,
    Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
    router: { on: () => () => undefined, delete: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: { auth: { user: { cuid: 'user-cuid' } } } }),
    useForm: (initial: Record<string, unknown>) => {
      const [data, setState] = React.useState(initial);
      return {
        data,
        setData: (key: string, value: unknown) => setState((current) => ({ ...current, [key]: value })),
        post: vi.fn(),
        put: vi.fn(),
        reset: vi.fn(),
        transform: vi.fn(),
        clearErrors: vi.fn(),
        setError: vi.fn(),
        processing: false,
        hasErrors: refused.fields,
        errors: refused.fields ? Object.fromEntries(Object.keys(initial).map((field) => [field, `Error of ${field}`])) : {},
      };
    },
  };
});
vi.mock('axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: {} })), post: vi.fn() } }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/route/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({
    props: {
      oidc: null,
      auth: { user: { cuid: 'user-cuid', email: 'ada@example.com' } },
      jetstream: { hasTermsAndPrivacyPolicyFeature: true, hasEmailVerification: true },
      userProfile: {
        name: 'Ada Lovelace',
        username: 'ada',
        headline: null,
        bio: null,
        location: null,
        phone: null,
        social_link_x: null,
        social_link_website: null,
        field_visibility: null,
      },
    },
  }),
}));

const user: CurrentUser = {
  cuid: 'user-cuid',
  name: 'Ada Lovelace',
  email: 'ada@example.com',
  username: 'ada',
  avatar_url: null,
  two_factor_enabled: false,
  two_factor_confirmed_at: null,
  email_verified_at: new Date('2026-11-01T10:00:00Z'),
  created_at: new Date('2026-11-01T10:00:00Z'),
};

beforeAll(() => {
  // breadcrumbHome() uses the global route() of Ziggy
  vi.stubGlobal('route', (name: string) => `/${name}`);
});
afterEach(() => {
  refused.fields = true;
});

// `button` opens the dialog of the form
const FORMS: [name: string, form: ReactElement, fields: string[], button?: string][] = [
  ['sign in', <LoginPage canResetPassword status="" />, ['email', 'password']],
  ['sign up', <RegisterPage />, ['name', 'email']],
  [
    'finish the sign-up',
    <FinishSignUpPage token="a-token" valid email="grace@example.com" name="" />,
    ['name', 'password', 'password_confirmation', 'terms'],
  ],
  ['a forgotten password', <ForgotPasswordPage status="" />, ['email']],
  ['a new password', <ResetPasswordPage token="a-token" email="" />, ['email', 'password', 'password_confirmation']],
  ['confirm the password', <ConfirmPasswordPage />, ['password']],
  ['the second factor', <TwoFactorChallengePage />, ['code']],
  ['the password of the account', <UpdatePasswordForm />, ['current_password', 'password', 'password_confirmation']],
  [
    'the profile',
    <UpdateProfileInformationForm user={user} />,
    ['name', 'email', 'username', 'headline', 'bio', 'location', 'phone', 'social_link_x'],
  ],
  [
    'sign out of the other browsers',
    <LogoutOtherBrowserSessionsForm
      sessions={[]}
      proof={{ kind: 'password', label: null, proved_until: null, error: null, status: null }}
    />,
    ['password'],
    'Sign out of other browsers',
  ],
  [
    'delete the account',
    <DeleteUserForm
      replays={[ownRecordingFixture()]}
      deletion={{
        proof: 'password',
        label: null,
        confirmed_until: null,
        two_factor: true,
        status: null,
        error: null,
        delete_content: null,
        replays: null,
      }}
    />,
    ['password', 'code', 'delete_content', 'replays'],
    'Delete my account',
  ],
];

it('the fields of the profile name what they hold, for a browser that fills them in', async () => {
  await show(<UpdateProfileInformationForm user={user} />);

  // A member signs in with the email address. The username is the public name: no password manager writes the address in it
  const tokenOf = (id: string) => document.getElementById(id)?.getAttribute('autocomplete');
  expect(['name', 'email', 'username', 'phone', 'social_link_website'].map(tokenOf)).toEqual(['name', 'email', 'nickname', 'tel', 'url']);
  // The address of the website goes in its own field only
  expect(tokenOf('social_link_x')).toBeNull();
});

it.each<[string, ReactElement, Record<string, string>]>([
  ['sign in', <LoginPage canResetPassword status="" />, { email: 'username', password: 'current-password' }],
  // A new account: the address of the person, not the name of an account that the browser knows
  ['sign up', <RegisterPage />, { name: 'name', email: 'email' }],
  ['a forgotten password', <ForgotPasswordPage status="" />, { email: 'username' }],
  [
    'a new password',
    <ResetPasswordPage token="a-token" email="" />,
    { email: 'username', password: 'new-password', password_confirmation: 'new-password' },
  ],
  ['confirm the password', <ConfirmPasswordPage />, { password: 'current-password' }],
  ['the second factor', <TwoFactorChallengePage />, { code: 'one-time-code' }],
])('the fields of "%s" name what they hold', async (_name, form, tokens) => {
  await show(form);

  const found = Object.keys(tokens).map((id) => [id, document.getElementById(id)?.getAttribute('autocomplete')]);
  expect(Object.fromEntries(found)).toEqual(tokens);
});

it('the name of an API token says that it is invalid, and why', async () => {
  await show(<ApiTokensPage tokens={[]} availablePermissions={[]} defaultPermissions={[]} />);

  expect(screen.getByLabelText('Name')).toHaveAttribute('aria-invalid', 'true');
  expect(screen.getByLabelText('Name')).toHaveAccessibleDescription('Error of name');
});

it('the form of the password names the account, for a password manager', async () => {
  await show(<UpdatePasswordForm />);

  const account = document.querySelector('input[autocomplete="username"]');
  expect(account).toHaveValue('ada@example.com');
  // Out of the way of a person: not on the screen, not a stop of the keyboard, not for a screen reader
  expect(account).not.toBeVisible();
});

it('a recovery code is no code of the app: a password manager does not write that one in it', async () => {
  await show(<TwoFactorChallengePage />, 'Use a recovery code');

  expect(screen.getByLabelText('Recovery code')).toHaveAttribute('autocomplete', 'off');
});

it.each<[string, ReactElement]>([
  ['Log in', <LoginPage canResetPassword status="" />],
  ['Register', <RegisterPage />],
  ['Register', <RegisterPage status="Look in your mailbox." />],
  ['Finish your sign-up', <FinishSignUpPage token="a-token" valid email="grace@example.com" name="" />],
  ['Finish your sign-up', <FinishSignUpPage token="a-token" valid={false} email={null} name={null} />],
  ['Forgot password', <ForgotPasswordPage status="" />],
  ['Reset password', <ResetPasswordPage token="a-token" email="" />],
  ['Confirm password', <ConfirmPasswordPage />],
  ['Two-factor authentication', <TwoFactorChallengePage />],
])('the page has one title, "%s", above its form (#1598)', async (title, form) => {
  await show(form);

  expect(screen.getAllByRole('heading').map((heading) => [heading.tagName, heading.textContent])).toEqual([['H1', title]]);
});

async function show(form: ReactElement, button?: string) {
  render(<AppDataProvider>{form}</AppDataProvider>);
  if (button !== undefined) {
    await userEvent.click(screen.getByRole('button', { name: button }));
  }
}

describe.each(FORMS)('the fields of "%s"', (_name, form, fields, button) => {
  it('say that they are invalid, and why', async () => {
    await show(form, button);

    const errors = screen.getAllByText(/^Error of /);
    expect(errors.map((error) => error.textContent)).toEqual(expect.arrayContaining(fields.map((field) => `Error of ${field}`)));
    for (const error of errors) {
      expect(error.id, `${error.textContent} has an id`).not.toBe('');
      const described = document.querySelectorAll(`[aria-describedby~="${error.id}"]`);
      expect(described, `${error.textContent} describes one field`).toHaveLength(1);
      expect(described[0]).toHaveAttribute('aria-invalid', 'true');
    }
  });

  it('keep their hint in the description, before the error', async () => {
    refused.fields = false;
    await show(form, button);
    const hints = new Map(
      [...document.querySelectorAll('input[aria-describedby], textarea[aria-describedby]')].map((field) => [
        field.id || field.getAttribute('name'),
        field.getAttribute('aria-describedby') ?? '',
      ]),
    );
    cleanup();

    refused.fields = true;
    await show(form, button);
    for (const field of document.querySelectorAll('[aria-invalid="true"]')) {
      const hint = hints.get(field.id || field.getAttribute('name')) ?? '';
      expect(field.getAttribute('aria-describedby')?.startsWith(hint), `${field.id} keeps "${hint}"`).toBe(true);
    }
  });

  it('say nothing of it without an error', async () => {
    refused.fields = false;
    await show(form, button);

    expect(document.querySelector('[aria-invalid="true"], [aria-describedby$="-error"]')).toBeNull();
  });
});
