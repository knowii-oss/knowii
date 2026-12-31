import { readdirSync, readFileSync } from 'node:fs';
import type { ReactElement } from 'react';
import ts from 'typescript';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpNetworkError, HttpResponseError } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import type * as Inertia from '@inertiajs/react';
import type * as Common from '@knowii/common';
import type { ActionProofState, ApiToken, CurrentUser, InviteLinkCommunity, Permission } from '@knowii/common';
import { AppDataProvider, couldNot, REFUSAL_WORDS } from '@knowii/common';
import ConfirmsPassword from '@/Components/ConfirmsPassword';
import { EXPIRED_FORM_ERROR, LOST_CONNECTION, LostConnection } from '@/Components/LostConnection';
import PageHeader from '@/Components/PageHeader';
import { Toaster } from '@/Components/ui';
import ApiTokensPage from '@/Pages/API/Index';
import ConfirmPasswordPage from '@/Pages/Auth/ConfirmPassword';
import FinishSignUpPage from '@/Pages/Auth/FinishSignUp';
import ForgotPasswordPage from '@/Pages/Auth/ForgotPassword';
import LoginPage from '@/Pages/Auth/Login';
import MagicLinkPage from '@/Pages/Auth/MagicLink';
import RegisterPage from '@/Pages/Auth/Register';
import ResetPasswordPage from '@/Pages/Auth/ResetPassword';
import TwoFactorChallengePage from '@/Pages/Auth/TwoFactorChallenge';
import VerifyEmailPage from '@/Pages/Auth/VerifyEmail';
import InviteLinkPage from '@/Pages/InviteLinks/Show';
import ConnectedAccountsForm from '@/Pages/Profile/Partials/ConnectedAccountsForm';
import DeleteUserForm from '@/Pages/Profile/Partials/DeleteUserForm';
import LogoutOtherBrowserSessionsForm from '@/Pages/Profile/Partials/LogoutOtherBrowserSessionsForm';
import TwoFactorAuthenticationForm from '@/Pages/Profile/Partials/TwoFactorAuthenticationForm';
import UpdatePasswordForm from '@/Pages/Profile/Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from '@/Pages/Profile/Partials/UpdateProfileInformationForm';
import { ApplicationToolkitProvider } from '@/Components/ApplicationToolkit';

/*
 * The forms that go to a page of the application (the form and the router of Inertia), with the real router: only the network is
 * replaced. Each one says that it is saved only when the server saved it, and keeps what the person wrote. The forms of the API client
 * are in `refusal-on-screen.spec.tsx`.
 *
 * A new form of this kind gets a row in FORMS: the last part of this file reads the source, and fails without it.
 */

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', async (importOriginal) => ({ ...(await importOriginal<typeof Inertia>()), Head: () => null }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('axios', () => ({
  default: {
    // The person confirmed the password and the code a moment ago
    get: (url: string) =>
      Promise.resolve({ data: url === '/two-factor.qr-code' ? { svg: '<svg></svg>' } : { confirmed: true, secretKey: 'KEY' } }),
    post: () => Promise.resolve({ data: {} }),
  },
}));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@knowii/common', async (importOriginal) => ({ ...(await importOriginal<typeof Common>()), useTypedPage: () => page }));

const day = new Date('2026-11-01T10:00:00Z');
const ada: CurrentUser = {
  cuid: 'u1',
  name: 'Ada Lovelace',
  email: 'ada@example.com',
  username: 'ada',
  avatar_url: null,
  two_factor_enabled: false,
  two_factor_confirmed_at: null,
  email_verified_at: day,
  created_at: day,
};
const later = new Date(Date.now() + 3_600_000).toISOString();
const proofOf = (kind: string, proved_until: string | null = null) =>
  ({ kind, label: 'Example account', proved_until, error: null, status: null }) as ActionProofState;
const deletionOf = (proof: string) =>
  ({ proof, two_factor: false, label: 'Example account', confirmed_until: null, error: null, status: null }) as never;
const TOKEN = { id: 7, name: 'Backup', abilities: ['communities:read'], last_used_ago: null, expires_at: null } as ApiToken;
const READ = ['communities:read'] as Permission[];
const COMMUNITY: InviteLinkCommunity = {
  cuid: 'c1',
  name: 'Harbour',
  slug: 'harbour',
  description: '',
  visibility: 'private',
  join_policy: 'invitation',
  is_member: false,
};

const write = async (label: string, words: string) => userEvent.type(await screen.findByLabelText(label, { exact: true }), words);
// The last one: the button of an open dialog comes after the one of the page
const press = async (name: string) => userEvent.click((await screen.findAllByRole('button', { name })).at(-1) as HTMLElement);
const tokens = <ApiTokensPage tokens={[TOKEN]} availablePermissions={READ} defaultPermissions={READ} />;
const confirms = (kind: string) => (
  <ConfirmsPassword proof={proofOf(kind)} onConfirm={() => undefined}>
    {(start) => <button onClick={start}>Start</button>}
  </ConfirmsPassword>
);

interface Form {
  file: string;
  /** What it does, in the words of its failure */
  action: string;
  account?: Partial<CurrentUser>;
  view: () => ReactElement;
  /** What the person does before the last press */
  fill?: () => Promise<void>;
  button: string;
  /** The fields that keep their value after a failure */
  keeps?: Record<string, string>;
  /** The fields with a secret that the form empties after each try */
  empties?: string[];
  /** What the screen says or shows only after a success */
  success?: string;
  /** What the screen still says after a failure */
  still?: string;
  /** The dialog of the form stays open after a failure */
  staysOpen?: true;
  /** The password goes when the page was open for too long, as after each refusal */
  forgetsWhenLate?: true;
  /** The failure shows in the question of the form, with these words for each answer */
  ownWords?: string;
}

const PARTIALS = 'Pages/Profile/Partials/';
const PROFILE = `${PARTIALS}UpdateProfileInformationForm.tsx`;
const SECOND_FACTOR = `${PARTIALS}TwoFactorAuthenticationForm.tsx`;
const OTHER_BROWSERS = `${PARTIALS}LogoutOtherBrowserSessionsForm.tsx`;
const waiting = { ...ada, pending_email: 'countess@example.com', pending_email_requested_at: day } as CurrentUser;

const FORMS: Form[] = [
  {
    file: PROFILE,
    action: 'save your profile',
    view: () => <UpdateProfileInformationForm user={ada} />,
    fill: () => write('Headline', 'Notes on engines'),
    button: 'Save',
    keeps: { Headline: 'Notes on engines' },
    success: 'Profile saved',
  },
  {
    file: PROFILE,
    action: 'send the link again',
    view: () => <UpdateProfileInformationForm user={waiting} />,
    fill: () => write('Headline', 'Notes on engines'),
    button: 'Send the link again',
    keeps: { Headline: 'Notes on engines' },
  },
  {
    file: PROFILE,
    action: 'cancel the change of your email address',
    view: () => <UpdateProfileInformationForm user={waiting} />,
    button: 'Cancel the change',
    still: 'countess@example.com',
  },
  {
    file: PROFILE,
    action: 'send the verification email',
    view: () => <UpdateProfileInformationForm user={{ ...ada, email_verified_at: null }} />,
    button: 'Send the verification email again',
    success: 'We sent you a new email. Open its link to verify your email address.',
  },
  {
    file: `${PARTIALS}UpdatePasswordForm.tsx`,
    action: 'change your password',
    view: () => <UpdatePasswordForm />,
    fill: async () => {
      await write('Current Password', 'old-old-old-old');
      await write('New Password', 'new-new-new-new');
      await write('Confirm Password', 'new-new-new-new');
    },
    button: 'Save',
    keeps: { 'Current Password': 'old-old-old-old', 'New Password': 'new-new-new-new' },
    success: 'Password changed',
  },
  {
    file: OTHER_BROWSERS,
    action: 'sign out your other browsers',
    view: () => <LogoutOtherBrowserSessionsForm sessions={[]} />,
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Sign out of other browsers');
      }
      await write('Enter your password to confirm.', 'secret');
    },
    button: 'Sign out of other browsers',
    empties: ['Enter your password to confirm.'],
    success: 'Your other browsers are signed out',
    still: 'Sign out of other browsers?',
  },
  {
    file: OTHER_BROWSERS,
    action: 'sign out your other browsers',
    view: () => <LogoutOtherBrowserSessionsForm sessions={[]} proof={proofOf('sign_in', later)} />,
    button: 'Sign out of other browsers',
    success: 'Your other browsers are signed out',
  },
  {
    file: `${PARTIALS}DeleteUserForm.tsx`,
    action: 'delete your account',
    view: () => <DeleteUserForm deletion={deletionOf('password')} />,
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Delete my account');
      }
      await write('Enter your password to confirm.', 'secret');
    },
    button: 'Delete my account',
    empties: ['Enter your password to confirm.'],
    still: 'Delete your account?',
  },
  {
    file: `${PARTIALS}DeleteUserForm.tsx`,
    action: 'start the new sign-in',
    view: () => <DeleteUserForm deletion={deletionOf('sign_in')} />,
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Delete my account');
      }
    },
    button: 'Confirm with Example account',
    still: 'Delete your account?',
  },
  {
    file: SECOND_FACTOR,
    action: 'turn on two-factor authentication',
    view: () => <TwoFactorAuthenticationForm requiresConfirmation />,
    button: 'Turn on',
    still: 'Two-factor authentication is off.',
  },
  {
    file: SECOND_FACTOR,
    action: 'check the code',
    account: { two_factor_enabled: true },
    view: () => <TwoFactorAuthenticationForm requiresConfirmation />,
    fill: async () => {
      if (screen.queryByLabelText('Code') === null) {
        await press('Show the QR code');
        await write('Code', '123456');
      }
    },
    button: 'Confirm',
    keeps: { Code: '123456' },
    success: 'Two-factor authentication is on',
    still: 'Finish turning on two-factor authentication.',
  },
  {
    file: SECOND_FACTOR,
    action: 'turn off two-factor authentication',
    account: { two_factor_enabled: true, two_factor_confirmed_at: day },
    view: () => <TwoFactorAuthenticationForm requiresConfirmation />,
    button: 'Turn off',
    success: 'Two-factor authentication is off',
    still: 'Two-factor authentication is on.',
  },
  {
    file: `${PARTIALS}ConnectedAccountsForm.tsx`,
    action: 'connect the account',
    view: () => <ConnectedAccountsForm accounts={[]} hasPassword proof={proofOf('password')} />,
    button: 'Connect Example account',
  },
  {
    file: 'Components/ConfirmsPassword.tsx',
    action: 'start the new sign-in',
    view: () => confirms('sign_in'),
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Start');
      }
    },
    button: 'Confirm with Example account',
    still: 'Confirm it is you',
  },
  {
    file: 'Components/ConfirmsPassword.tsx',
    action: 'send the link',
    view: () => confirms('email_link'),
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Start');
      }
    },
    button: 'Send me a link',
    still: 'Confirm it is you',
  },
  {
    file: 'Pages/API/Index.tsx',
    action: 'create the token',
    view: () => tokens,
    fill: async () => {
      if (screen.queryByDisplayValue('Script') === null) {
        await write('Name', 'Script');
      }
    },
    button: 'Create',
    keeps: { Name: 'Script' },
    success: 'Your new API token',
  },
  {
    file: 'Pages/API/Index.tsx',
    action: 'save the permissions',
    view: () => tokens,
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Permissions of Backup');
      }
    },
    button: 'Save',
    success: 'Permissions saved',
    staysOpen: true,
  },
  {
    file: 'Pages/API/Index.tsx',
    action: 'delete the token',
    view: () => tokens,
    fill: async () => {
      if (screen.queryByRole('dialog') === null) {
        await press('Delete Backup');
      }
    },
    button: 'Delete',
    success: 'Token deleted',
    staysOpen: true,
    ownWords: couldNot('delete the token'),
  },
  {
    file: 'Pages/Auth/Login.tsx',
    action: 'sign you in',
    view: () => <LoginPage canResetPassword status="" />,
    fill: async () => {
      if (screen.queryByDisplayValue('ada@example.com') === null) {
        await write('Email', 'ada@example.com');
        await write('Password', 'secret');
      }
    },
    button: 'Log in',
    keeps: { Email: 'ada@example.com', Password: 'secret' },
  },
  {
    file: 'Pages/Auth/Login.tsx',
    action: 'send the link',
    view: () => <LoginPage canResetPassword status="" />,
    fill: async () => {
      if (screen.queryByDisplayValue('ada@example.com') === null) {
        await press('Email me a sign-in link instead');
        await write('Email', 'ada@example.com');
      }
    },
    button: 'Email me a link',
    keeps: { Email: 'ada@example.com' },
  },
  {
    file: 'Pages/Auth/ForgotPassword.tsx',
    action: 'send the link',
    view: () => <ForgotPasswordPage />,
    fill: async () => {
      if (screen.queryByDisplayValue('ada@example.com') === null) {
        await write('Email', 'ada@example.com');
      }
    },
    button: 'Email me a link',
    keeps: { Email: 'ada@example.com' },
  },
  {
    file: 'Pages/Auth/ResetPassword.tsx',
    action: 'save your new password',
    view: () => <ResetPasswordPage token="t" email="ada@example.com" />,
    fill: async () => {
      if (screen.queryByDisplayValue('new-new-new-new') === null) {
        await write('Password', 'new-new-new-new');
        await write('Confirm password', 'new-new-new-new');
      }
    },
    button: 'Reset password',
    keeps: { Password: 'new-new-new-new' },
    forgetsWhenLate: true,
  },
  {
    file: 'Pages/Auth/ConfirmPassword.tsx',
    action: 'check the password',
    view: () => <ConfirmPasswordPage />,
    fill: async () => {
      if (screen.queryByDisplayValue('secret') === null) {
        await write('Password', 'secret');
      }
    },
    button: 'Confirm',
    keeps: { Password: 'secret' },
    forgetsWhenLate: true,
  },
  {
    file: 'Pages/Auth/TwoFactorChallenge.tsx',
    action: 'check the code',
    view: () => <TwoFactorChallengePage />,
    fill: async () => {
      if (screen.queryByDisplayValue('123456') === null) {
        await write('Code', '123456');
      }
    },
    button: 'Sign in',
    keeps: { Code: '123456' },
  },
  {
    file: 'Pages/Auth/Register.tsx',
    action: 'create your account',
    view: () => <RegisterPage turnstileSiteKey={null} />,
    fill: async () => {
      if (screen.queryByDisplayValue('Grace') === null) {
        await write('Name', 'Grace');
        await write('Email', 'grace@example.com');
      }
    },
    button: 'Register',
    keeps: { Name: 'Grace', Email: 'grace@example.com' },
  },
  {
    file: 'Pages/Auth/FinishSignUp.tsx',
    action: 'create your account',
    view: () => <FinishSignUpPage token="t" valid email="grace@example.com" name="Grace" />,
    fill: async () => {
      if (screen.queryByDisplayValue('new-new-new-new') === null) {
        await write('Password', 'new-new-new-new');
        await write('Confirm password', 'new-new-new-new');
      }
    },
    button: 'Create my account',
    keeps: { Password: 'new-new-new-new' },
    forgetsWhenLate: true,
  },
  {
    file: 'Pages/Auth/MagicLink.tsx',
    action: 'sign you in',
    view: () => <MagicLinkPage token="t" valid email="ada@example.com" />,
    button: 'Sign in',
  },
  {
    file: 'Pages/Auth/MagicLink.tsx',
    action: 'confirm that it is you',
    view: () => <MagicLinkPage token="t" valid email="ada@example.com" purpose="proof" signedIn />,
    button: 'Confirm it is you',
  },
  {
    file: 'Pages/Auth/VerifyEmail.tsx',
    action: 'send the verification email',
    view: () => <VerifyEmailPage status="" />,
    button: 'Send the verification email again',
  },
  {
    file: 'Pages/Auth/VerifyEmail.tsx',
    action: 'sign you out',
    view: () => <VerifyEmailPage status="" />,
    button: 'Log out',
  },
  {
    file: 'Components/PageHeader.tsx',
    action: 'sign you out',
    view: () => <PageHeader compact addLinkOnLogo showLogoutButton />,
    button: 'Log out',
  },
  {
    file: 'Pages/InviteLinks/Show.tsx',
    action: 'add you to the community',
    view: () => <InviteLinkPage community={COMMUNITY} state="join" />,
    button: 'Join',
  },
];

// A form without a row of its own, with the reason
const WITHOUT_A_ROW: Record<string, string> = {
  'Layouts/AppLayout.tsx: sign you out': 'the same link as in PageHeader.tsx, in the menu of the account',
};

const HOME = { component: 'Page', url: '/', version: 'spec', flash: {}, rescuedProps: [], rememberedState: {} };
const good = (props: Record<string, unknown> = {}) => ({
  status: 200,
  headers: { 'x-inertia': 'true' },
  data: JSON.stringify({ ...HOME, props: { errors: {}, tokens: [], jetstream: { flash: { token: 'secret-token' } }, ...props } }),
});
const refusalOf = (status: number, data: string, headers: Record<string, string> = {}) =>
  new HttpResponseError(`Request failed with status ${status}`, { status, data, headers }, '/');
const errorPage = (status: number) => () =>
  Promise.reject(
    refusalOf(status, JSON.stringify({ ...HOME, component: 'Error', props: { errors: {}, status } }), { 'x-inertia': 'true' }),
  );

interface Sent {
  headers: Record<string, string>;
}

const LATE = 'This page was open for too long. Nothing is saved yet: try again.';
// The server puts the error under the name that the form asks for (`errorBag`)
const late = ({ headers }: Sent) => {
  const errors = { [EXPIRED_FORM_ERROR]: LATE };
  const bag = headers['X-Inertia-Error-Bag'];
  return Promise.resolve(good({ errors: bag ? { [bag]: errors } : errors }));
};
const ANSWERS: [string, (sent: Sent) => Promise<unknown>, (action: string) => string][] = [
  ['the page of a 500', errorPage(500), couldNot],
  ['the page of a 503', errorPage(503), couldNot],
  ['the page of a 429', errorPage(429), () => REFUSAL_WORDS.tooManyTries],
  ['the page of a 403', errorPage(403), () => REFUSAL_WORDS.notAllowed],
  ['a 500 of a proxy', () => Promise.reject(refusalOf(500, '<p>Error</p>')), couldNot],
  ['a page that was open for too long', late, () => LATE],
  ['no answer', () => Promise.reject(new HttpNetworkError('Network error', '/')), () => LOST_CONNECTION.summary],
];

const request = vi.fn();
// A read beside the form always fails, and says nothing: the form has the only message
const readOrSend = (sent: Sent): Promise<unknown> =>
  sent.headers['X-Inertia-Partial-Data'] === undefined ? request(sent) : errorPage(500)();
let shown: string[] = [];
const stops: (() => void)[] = [];

beforeAll(() => {
  // jsdom has no dialog of the browser: Inertia shows an answer that is no page in one
  HTMLDialogElement.prototype.showModal = vi.fn();
  router.init({
    initialPage: { ...HOME, props: { errors: {} } } as never,
    resolveComponent: () => Promise.resolve(() => null) as never,
    swapComponent: () => Promise.resolve(),
  });
  http.setClient({ request: readOrSend } as never);
  stops.push(router.on('beforeUpdate', (event) => void shown.push(event.detail.page.component)));
});
afterAll(() => stops.forEach((stop) => stop()));
beforeEach(() => {
  shown = [];
  request.mockReset();
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
});
afterEach(() => {
  window.localStorage.clear();
  document.querySelectorAll('dialog').forEach((dialog) => dialog.remove());
});

function show({ view, account }: Form) {
  page.props = {
    auth: { user: { ...ada, ...account } },
    errors: {},
    features: [],
    legalPages: [],
    jetstream: { hasEmailVerification: true, hasTermsAndPrivacyPolicyFeature: false },
    oidc: { label: 'Example account', error: null, status: null },
    userProfile: { name: ada.name, username: ada.username, headline: null, bio: null, location: null, phone: null, field_visibility: null },
  };
  render(
    <ApplicationToolkitProvider>
      <AppDataProvider>
        <Toaster />
        <LostConnection />
        {view()}
      </AppDataProvider>
    </ApplicationToolkitProvider>,
  );
}
const messages = () =>
  within(screen.getByRole('region', { name: 'Status messages', hidden: true })).queryAllByRole('listitem', { hidden: true });
// The end of a visit takes several steps
const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));
const send = async ({ fill, button }: Form, times: number) => {
  await fill?.();
  await press(button);
  await waitFor(() => expect(request).toHaveBeenCalledTimes(times));
  await settle();
};
const kept = ({ keeps = {}, empties = [] }: Form) => {
  for (const [label, words] of Object.entries(keeps)) {
    expect(screen.getByLabelText(label, { exact: true })).toHaveValue(words);
  }
  for (const label of empties) {
    expect(screen.getByLabelText(label, { exact: true })).toHaveValue('');
  }
};

// Whole pages with the real router: the first ones are slow on a busy computer
vi.setConfig({ testTimeout: 20_000 });

describe.each(FORMS.map((form, index) => ({ number: index + 1, form })))('form $number of the list', ({ form }) => {
  it.each(ANSWERS)('says once that the server did not do it, and stays: %s', async (name, answer, words) => {
    request.mockImplementation(answer);
    show(form);

    await send(form, 1);

    const isLate = name === 'a page that was open for too long';
    const isOwn = form.ownWords !== undefined && !isLate;
    if (isOwn) {
      expect(screen.getAllByText(form.ownWords as string)).toHaveLength(1);
    }
    expect(messages().map((item) => item.textContent)).toEqual(isOwn ? [] : [expect.stringContaining(words(form.action))]);
    if (form.success !== undefined) {
      expect(screen.queryByText(form.success)).toBeNull();
    }
    if (form.still !== undefined) {
      expect(screen.getByText(form.still)).toBeInTheDocument();
    }
    expect(shown).not.toContain('Error');
    expect(document.querySelector('dialog')).toBeNull();
    if (form.staysOpen) {
      expect(screen.getByRole('dialog')).toBeInTheDocument();
    }
    if (!isLate || !form.forgetsWhenLate) {
      kept(form);
    }
  });

  it('sends it again at the next press, and the message of the failure goes when it works', async () => {
    request.mockImplementationOnce(errorPage(500)).mockImplementation(() => Promise.resolve(good()));
    show(form);
    await send(form, 1);

    if (form.keeps === undefined) {
      await send(form, 2);
    } else {
      await press(form.button);
      await waitFor(() => expect(request).toHaveBeenCalledTimes(2));
      await settle();
    }

    await waitFor(() => expect(screen.queryByText(couldNot(form.action))).toBeNull());
    if (form.success !== undefined) {
      expect(await screen.findByText(form.success)).toBeInTheDocument();
    }
  });
});

/*
 * The guard: what the source holds. A form that goes to a page of the application gives its words, and has a row above
 */
const SENDS = ['post', 'put', 'patch', 'delete'];
// The other ways of Inertia to send a form: the guard does not read them, so nobody uses them
const NOT_READ = ['Form', 'useHttp', 'useFormContext', 'InertiaFormProps'];

interface Found {
  actions: string[];
  problems: string[];
}

/** The texts that a call of `name` gets below a node: `inWords(isProof ? 'confirm it' : 'sign you in')` gives two */
function wordsGivenTo(name: string, node: ts.Node): string[] {
  const words: string[] = [];
  const texts = (inner: ts.Node): void => {
    if (ts.isStringLiteral(inner)) {
      words.push(inner.text);
    }
    ts.forEachChild(inner, texts);
  };
  const visit = (inner: ts.Node): void => {
    if (ts.isCallExpression(inner) && ts.isIdentifier(inner.expression) && inner.expression.text === name) {
      inner.arguments.forEach(texts);
      return;
    }
    ts.forEachChild(inner, visit);
  };
  visit(node);
  return words;
}

/** The options of a page that opens: they are written there, and hold no method */
const isPageVisit = (options: ts.Expression | undefined): boolean =>
  options !== undefined && ts.isObjectLiteralExpression(options) && !/\bmethod\b/.test(options.getText());

function read(source: string): Found {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const actions: string[] = [];
  const problems: string[] = [];
  const at = (node: ts.Node, text: string) =>
    problems.push(`line ${file.getLineAndCharacterOfPosition(node.getStart()).line + 1}: ${text}`);
  const imported = file.statements
    .filter(ts.isImportDeclaration)
    .filter(({ moduleSpecifier }) => ts.isStringLiteral(moduleSpecifier) && moduleSpecifier.text === '@inertiajs/react')
    .flatMap(({ importClause }) => {
      const names = importClause?.namedBindings;
      return names && ts.isNamedImports(names) ? names.elements : [];
    })
    .map(({ name, propertyName }) => {
      if (propertyName && ['router', 'useForm', ...NOT_READ].includes(propertyName.text)) {
        at(name, `${propertyName.text} of Inertia keeps its name`);
      }
      return name.text;
    });
  NOT_READ.filter((name) => imported.includes(name)).forEach((name) => problems.push(`${name} of Inertia: use useForm or router`));

  const senders = new Set(imported.includes('router') ? ['router'] : []);
  const take = (node: ts.Node, words: string[], how: string) => {
    if (words.length === 0) {
      at(node, `a form without its words: ${how}`);
    }
    actions.push(...words);
  };
  const visit = (node: ts.Node): void => {
    if (ts.isVariableDeclaration(node) && node.initializer && ts.isCallExpression(node.initializer)) {
      const called = node.initializer.expression;
      if (ts.isIdentifier(called) && called.text === 'useForm' && imported.includes('useForm')) {
        if (ts.isIdentifier(node.name)) {
          senders.add(node.name.text);
        } else {
          at(node, 'give the form a name: const form = useForm(...)');
        }
      }
    }
    if (ts.isCallExpression(node) && ts.isPropertyAccessExpression(node.expression)) {
      const { expression: sender, name } = node.expression;
      if (ts.isIdentifier(sender) && senders.has(sender.text)) {
        if (SENDS.includes(name.text)) {
          take(
            node,
            node.arguments.flatMap((argument) => wordsGivenTo('inWords', argument)),
            "...inWords('save your profile')",
          );
        } else if (name.text === 'submit' || (name.text === 'visit' && node.arguments.length > 1 && !isPageVisit(node.arguments[1]))) {
          at(node, 'use post, put, patch or delete');
        }
      }
    }
    if (ts.isJsxOpeningLikeElement(node) && node.tagName.getText() !== 'form') {
      const attributes = node.attributes.properties.filter(ts.isJsxAttribute);
      const valueOf = (name: string) => attributes.find((attribute) => attribute.name.getText() === name)?.initializer;
      const method = valueOf('method');
      if (method && !(ts.isStringLiteral(method) && method.text === 'get')) {
        const start = valueOf('onStart');
        take(node, start ? wordsGivenTo('visitInWords', start) : [], "onStart={visitInWords('sign you out')}");
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return { actions, problems };
}

describe('the guard of the forms that go to a page', () => {
  const ROOT = `${import.meta.dirname}/`;
  const files = readdirSync(ROOT, { recursive: true, encoding: 'utf8' })
    .map((file) => file.replaceAll('\\', '/'))
    .filter((file) => /\.tsx?$/.test(file) && !/\.(spec|stories)\.tsx?$/.test(file) && !file.startsWith('test-utils/'));
  const found = files.map((file) => ({ file, ...read(readFileSync(ROOT + file, 'utf8')) }));

  it('each form gives its words', () => {
    expect(found.flatMap(({ file, problems }) => problems.map((problem) => `${file}, ${problem}`))).toEqual([]);
  });

  it('each form has a row in this file, and each row has its form', () => {
    const inTheSource = new Set(found.flatMap(({ file, actions }) => actions.map((action) => `${file}: ${action}`)));
    const inTheList = new Set([...FORMS.map(({ file, action }) => `${file}: ${action}`), ...Object.keys(WITHOUT_A_ROW)]);
    expect([...inTheSource].sort()).toEqual([...inTheList].sort());
  });

  it.each([
    ["import { router } from '@inertiajs/react'; router.post('/a', {}, { onSuccess: saved });", 1],
    ["import { router } from '@inertiajs/react'; router.post('/a', {}, { ...inWords('save it'), onSuccess: saved });", 0],
    ["import { useForm } from '@inertiajs/react'; const details = useForm({}); details.put('/a');", 1],
    ["import { useForm } from '@inertiajs/react'; const { put } = useForm({}); put('/a');", 1],
    ["import { useForm } from '@inertiajs/react'; const form = useForm({}); form.submit('put', '/a');", 1],
    ["import { router } from '@inertiajs/react'; router.visit('/a', { method: 'post' });", 1],
    ["import { Form } from '@inertiajs/react';", 1],
    // Another name: the rest of the guard would not see the form
    ["import { useForm as usePageForm } from '@inertiajs/react'; const form = usePageForm({}); form.put('/a');", 1],
    ["import { router as visits } from '@inertiajs/react'; visits.post('/a');", 1],
    ['const a = <NavItem href="/a" method="post">Go</NavItem>;', 1],
    ['const a = <NavItem href="/a" method="post" onStart={visitInWords("go")}>Go</NavItem>;', 0],
    // The guard cannot read the method there
    ["import { router } from '@inertiajs/react'; const options = { method: 'post' }; router.visit('/a', options);", 1],
    ["import type { InertiaFormProps } from '@inertiajs/react'; const send = (form: InertiaFormProps<object>) => form.post('/a');", 1],
    // Another library, and a page that opens
    ["import { useForm } from 'react-hook-form'; const form = useForm({}); form.put('/a');", 0],
    ["import { router } from '@inertiajs/react'; router.visit('/a');", 0],
  ])('reads %s', (source, problems) => {
    expect(read(source).problems).toHaveLength(problems);
  });
});
